<?php

use Codeception\Util\Fixtures;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Grav;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Framework\Flex\Storage\SimpleStorage;

/**
 * Folder storage that counts the rows it reads from the files.
 */
class FlexIndexFieldsCountingStorage extends FolderStorage
{
    public static int $calls = 0;
    public static int $rows = 0;

    public function readRows(array $rows, ?array &$fetched = null): array
    {
        $missing = count(array_filter($rows, static fn($row): bool => null === $row || is_scalar($row)));
        if ($missing) {
            static::$calls++;
            static::$rows += $missing;
        }

        return parent::readRows($rows, $fetched);
    }
}

/**
 * Declared index fields: relation fields and fields with `index: true` are copied into every index entry, so filters
 * and sorting on them never load objects. Directories without them keep their index exactly as before.
 */
class FlexIndexFieldsTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;
    /** @var array */
    protected $schemes;
    /** @var string */
    protected $root;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $folder = 'tmp/flex-index-fields-' . bin2hex(random_bytes(4));
        $this->root = GRAV_ROOT . '/' . $folder;
        mkdir($this->root . '/data', 0775, true);
        mkdir($this->root . '/accounts', 0775, true);

        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $this->schemes = $property->getValue($locator);
        $property->setValue($locator, [
                'account' => ['' => [$folder . '/accounts']],
                'user-data' => ['' => [$folder . '/data']],
            ] + $this->schemes);
        $locator->clearCache();

        FlexIndexFieldsCountingStorage::$calls = FlexIndexFieldsCountingStorage::$rows = 0;
    }

    protected function tearDown(): void
    {
        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $property->setValue($locator, $this->schemes);
        $locator->clearCache();
        Folder::delete($this->root);
        parent::tearDown();
    }

    private const BOOKS = [
        'hobbit' => ['title' => 'The Hobbit', 'author' => 'tolkien', 'genres' => ['fantasy', 'children'], 'year' => 1937],
        'lotr' => ['title' => 'The Lord of the Rings', 'author' => 'tolkien', 'genres' => ['fantasy'], 'year' => 1954],
        'dune' => ['title' => 'Dune', 'author' => 'herbert', 'genres' => ['scifi'], 'year' => 1965],
        'numbered' => ['title' => 'Numbered', 'author' => '123', 'year' => 2001],
        'plain' => ['title' => 'No author', 'meta' => ['a' => 1]],
    ];

    private function books(string $fields = "    author: { type: relation, to: authors }\n    genres: { type: relation, to: genres, multiple: true }\n    year: { type: number, index: true }\n", ?string $storage = null): FlexDirectory
    {
        if (!is_dir($this->root . '/data/books')) {
            foreach (self::BOOKS as $key => $row) {
                mkdir($this->root . "/data/books/{$key}", 0775, true);
                file_put_contents($this->root . "/data/books/{$key}/item.json", json_encode($row));
                // Older than the index: an object saved in the second the index was written is read again.
                touch($this->root . "/data/books/{$key}/item.json", time() - 10);
            }
        }

        $storage ??= "    storage:\n      class: FlexIndexFieldsCountingStorage\n      options:\n        folder: 'user-data://books'\n";
        $file = $this->root . '/books-' . md5($fields . $storage) . '.yaml';
        file_put_contents($file, "title: Books\ntype: flex-objects\nconfig:\n  data:\n{$storage}form:\n  fields:\n    title: { type: text }\n{$fields}");

        return new FlexDirectory('books', $file, [
            'enabled' => true,
            'object' => ['cache' => ['index' => ['enabled' => false], 'object' => ['enabled' => false]]],
        ]);
    }

    private function indexFile(string $name = 'books.json'): array
    {
        return json_decode((string)file_get_contents($this->root . '/data/flex/indexes/' . $name), true);
    }

    public function testEntriesCarryTheIndexFieldsAndTheFileListsThem(): void
    {
        $books = $this->books();
        self::assertSame(['author', 'genres', 'year'], $books->getIndexFields());
        self::assertSame(['author' => false, 'genres' => true], $books->getRelationFields());

        $index = $books->getIndex();
        $hobbit = $index->getMetaData('hobbit');
        self::assertSame('tolkien', $hobbit['author']);
        self::assertSame(['fantasy', 'children'], $hobbit['genres']);
        self::assertSame(1937, $hobbit['year']);

        // Every entry carries every field, null when the object has no value.
        $plain = $index->getMetaData('plain');
        self::assertArrayHasKey('author', $plain);
        self::assertNull($plain['author']);
        self::assertNull($plain['genres']);
        self::assertNull($plain['year']);

        $file = $this->indexFile();
        self::assertSame(['author', 'genres', 'year'], $file['fields']);
        self::assertSame(5, $file['count']);
        self::assertSame('tolkien', $file['index']['lotr']['author']);
    }

    public function testFiltersAndSortingOnIndexFieldsLoadNoObjects(): void
    {
        $this->books()->getIndex();

        // A new request: the index comes from the index file, nothing changed, so no rows are read.
        FlexIndexFieldsCountingStorage::$calls = FlexIndexFieldsCountingStorage::$rows = 0;
        $books = $this->books();
        $index = $books->getIndex();

        self::assertSame(['hobbit', 'lotr'], $index->filterBy(['author' => 'tolkien'])->getKeys());
        // A stored list matches when it holds the value.
        self::assertSame(['hobbit', 'lotr'], $index->filterBy(['genres' => 'fantasy'])->getKeys());
        self::assertSame(['hobbit'], $index->filterBy(['genres' => 'children', 'year' => 1937])->getKeys());
        // Relation fields compare as strings, other fields stay strict.
        self::assertSame(['numbered'], $index->filterBy(['author' => 123])->getKeys());
        self::assertSame([], $index->filterBy(['year' => '1937'])->getKeys());
        // Sorting on an index field.
        self::assertSame(['numbered', 'dune', 'lotr', 'hobbit', 'plain'], $index->orderBy(['year' => 'DESC'])->getKeys());

        self::assertSame(0, FlexIndexFieldsCountingStorage::$calls);
    }

    public function testIndexAndCollectionFiltersAgree(): void
    {
        $index = $this->books()->getIndex();
        $collection = $index->getCollection();

        foreach ([
            ['author' => 'tolkien'],
            ['author' => 123],
            ['genres' => 'fantasy'],
            ['genres' => 'scifi', 'author' => 'herbert'],
            ['year' => 1954],
            ['year' => '1954'],
            ['genres' => ['fantasy']],
            ['author' => null],
        ] as $filters) {
            self::assertSame($collection->filterBy($filters)->getKeys(), $index->filterBy($filters)->getKeys(), json_encode($filters));
        }
    }

    public function testSortingByAListFallsBackToTheObjects(): void
    {
        $index = $this->books()->getIndex();
        FlexIndexFieldsCountingStorage::$calls = 0;
        $index->orderBy(['genres' => 'ASC']);
        self::assertGreaterThan(0, FlexIndexFieldsCountingStorage::$calls);
    }

    public function testOnlyChangedObjectsAreReadAgain(): void
    {
        $this->books()->getIndex();

        $file = $this->root . '/data/books/dune/item.json';
        file_put_contents($file, json_encode(['title' => 'Dune', 'author' => 'frank', 'year' => 1965]));
        touch($file, time() + 10);
        clearstatcache();

        FlexIndexFieldsCountingStorage::$calls = FlexIndexFieldsCountingStorage::$rows = 0;
        $index = $this->books()->getIndex();
        self::assertSame(1, FlexIndexFieldsCountingStorage::$rows);
        self::assertSame(['dune'], $index->filterBy(['author' => 'frank'])->getKeys());
        self::assertNull($index->getMetaData('dune')['genres']);
    }

    public function testChangingTheFieldListRebuildsTheIndexOnce(): void
    {
        $this->books()->getIndex();

        FlexIndexFieldsCountingStorage::$rows = 0;
        $books = $this->books("    author: { type: relation, to: authors }\n    year: { type: number, index: true }\n    title2: { type: text, index: true }\n");
        $index = $books->getIndex();
        self::assertSame(5, FlexIndexFieldsCountingStorage::$rows);
        self::assertSame(['author', 'year', 'title2'], $this->indexFile()['fields']);
        self::assertArrayNotHasKey('genres', $index->getMetaData('hobbit'));
        self::assertArrayHasKey('title2', $index->getMetaData('hobbit'));

        // The next load reads nothing again.
        FlexIndexFieldsCountingStorage::$rows = 0;
        $this->books("    author: { type: relation, to: authors }\n    year: { type: number, index: true }\n    title2: { type: text, index: true }\n")->getIndex();
        self::assertSame(0, FlexIndexFieldsCountingStorage::$rows);
    }

    public function testBuiltInKeysAreNeverOverwritten(): void
    {
        $storage = "    storage:\n      class: FlexIndexFieldsCountingStorage\n      options:\n        folder: 'user-data://books'\n        index_fields: [key, storage_key, storage_timestamp, flex_key]\n";
        $index = $this->books("    author: { type: relation, to: authors }\n", $storage)->getIndex();
        $entry = $index->getMetaData('hobbit');

        self::assertSame('hobbit', $entry['key']);
        self::assertSame('hobbit', $entry['storage_key']);
        self::assertIsInt($entry['storage_timestamp']);
        self::assertArrayNotHasKey('flex_key', $entry);
        self::assertSame('tolkien', $entry['author']);
    }

    public function testDirectoriesWithoutIndexFieldsKeepTheirIndex(): void
    {
        $books = $this->books("    year: { type: number }\n");
        self::assertSame([], $books->getIndexFields());

        $entry = $books->getIndex()->getMetaData('hobbit');
        self::assertSame(['storage_key', 'storage_timestamp', 'key'], array_keys($entry));
        self::assertFileDoesNotExist($this->root . '/data/flex/indexes/books.json');

        // Filters go through the objects as before.
        FlexIndexFieldsCountingStorage::$calls = 0;
        self::assertSame(['lotr'], $books->getIndex()->filterBy(['year' => 1954])->getKeys());
        self::assertGreaterThan(0, FlexIndexFieldsCountingStorage::$calls);
    }

    public function testIndexedFalseKeepsNoIndexFile(): void
    {
        $storage = "    storage:\n      class: FlexIndexFieldsCountingStorage\n      options:\n        folder: 'user-data://books'\n        indexed: false\n";
        $books = $this->books("    author: { type: relation, to: authors }\n", $storage);

        self::assertSame(['author'], $books->getIndexFields());
        self::assertArrayNotHasKey('author', $books->getIndex()->getMetaData('hobbit'));
        self::assertFileDoesNotExist($this->root . '/data/flex/indexes/books.json');
        // Filters still work, from the objects.
        self::assertSame(['hobbit', 'lotr'], $books->getIndex()->filterBy(['author' => 'tolkien'])->getKeys());
    }

    public function testSimpleStorageCopiesTheFieldsFromTheRowsInMemory(): void
    {
        file_put_contents($this->root . '/data/notes.json', json_encode([
            'a' => ['title' => 'A', 'owner' => 'alice', 'tags' => ['x', 'y']],
            'b' => ['title' => 'B', 'owner' => 'bob'],
        ]));
        $file = $this->root . '/notes.yaml';
        file_put_contents($file, "title: Notes\ntype: flex-objects\nconfig:\n  data:\n    storage: 'user-data://notes.json'\nform:\n  fields:\n    title: { type: text }\n    owner: { type: relation, to: people }\n    tags: { type: text, index: true }\n");

        $notes = new FlexDirectory('notes', $file, ['enabled' => true, 'object' => ['cache' => ['index' => ['enabled' => false], 'object' => ['enabled' => false]]]]);
        self::assertInstanceOf(SimpleStorage::class, $notes->getStorage());
        $index = $notes->getIndex();

        self::assertSame('alice', $index->getMetaData('a')['owner']);
        self::assertSame(['x', 'y'], $index->getMetaData('a')['tags']);
        self::assertNull($index->getMetaData('b')['tags']);
        self::assertSame(['a'], $index->filterBy(['tags' => 'y'])->getKeys());
        self::assertDirectoryDoesNotExist($this->root . '/data/flex/indexes');
    }

    public function testAccountsIndexGetsTheFieldsAfterOneRebuildAndKeepsItsFormat(): void
    {
        file_put_contents($this->root . '/accounts/alice.yaml', "email: Alice@Example.com\nfullname: Alice\nstate: enabled\n");
        file_put_contents($this->root . '/accounts/bob.yaml', "email: bob@example.com\nfullname: Bob\nstate: enabled\n");
        $cache = ['object' => ['cache' => ['index' => ['enabled' => false], 'object' => ['enabled' => false]]]];

        // The account blueprint's `groups` relation is the only index field of the core accounts directory
        // (FlexUserGroupsRelationTest compares the index with and without it).
        $accounts = new FlexDirectory('user-accounts', 'blueprints://flex/user-accounts.yaml', ['enabled' => true] + $cache);
        $accounts->getIndex();
        $before = \Symfony\Component\Yaml\Yaml::parse((string)file_get_contents($this->root . '/data/flex/indexes/accounts.yaml'));
        self::assertSame(['groups'], $accounts->getIndexFields());
        self::assertSame(['groups'], $before['fields']);
        self::assertSame(['storage_key', 'storage_timestamp', 'key', 'email', 'groups'], array_keys($before['index']['alice']));
        self::assertSame('1.2', $before['version']);

        // With index fields (here added by the site config): one rebuild, the header lists them, the entries carry
        // them, and the accounts' own `email` (lowercased by UserIndex) is never replaced by the stored value.
        $extra = ['data' => ['storage' => ['options' => ['index_fields' => ['fullname', 'email']]]]];
        $accounts = new FlexDirectory('user-accounts', 'blueprints://flex/user-accounts.yaml', ['enabled' => true] + $cache + $extra);
        $index = $accounts->getIndex();
        $after = \Symfony\Component\Yaml\Yaml::parse((string)file_get_contents($this->root . '/data/flex/indexes/accounts.yaml'));

        self::assertSame('1.2', $after['version']);
        self::assertSame(['fullname', 'email', 'groups'], $after['fields']);
        self::assertSame('Alice', $after['index']['alice']['fullname']);
        self::assertSame('alice@example.com', $after['index']['alice']['email']);
        self::assertSame(['alice'], $index->filterBy(['fullname' => 'Alice'])->getKeys());
        self::assertSame('alice', $index->load('alice')->username);
        self::assertSame('bob', $index->find('bob@example.com')->username);
        self::assertSame('alice', $index->find('alice@example.com', ['email'])->username);
    }
}
