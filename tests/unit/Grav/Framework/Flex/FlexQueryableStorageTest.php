<?php

use Codeception\Util\Fixtures;
use Grav\Common\Flex\Types\Generic\GenericIndex;
use Grav\Common\Grav;
use Grav\Framework\Cache\Adapter\MemoryCache;
use Grav\Framework\Flex\Flex;
use Grav\Framework\Flex\FlexDeletePlan;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexIndex;
use Grav\Framework\Flex\FlexRestrictException;
use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Framework\Flex\FlexStorageResult;
use Grav\Framework\Flex\Interfaces\FlexQueryableStorageInterface;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Framework\Flex\Storage\SimpleStorage;
use RocketTheme\Toolbox\Event\Event;

/**
 * A queryable storage over an in-memory array, shared per flex type, that counts its calls. `$answer = false` makes
 * query() return null, as a storage does for a query it can't answer exactly.
 */
class ArrayQueryableStorage implements FlexQueryableStorageInterface
{
    /** @var array<string,array<string,array>> Rows per type: `[type => [key => row]]`. */
    public static array $rows = [];
    /** @var array<string,array<string,int>> Timestamps per type and key. */
    public static array $timestamps = [];
    /** @var array<string,int> Calls per method name. */
    public static array $calls = [];
    /** @var FlexStorageQuery[] */
    public static array $queries = [];
    /** @var array<string,array> Options each type's storage was created with. */
    public static array $options = [];
    public static bool $answer = true;

    private string $type;
    private array $indexFields;

    public static function reset(): void
    {
        static::$rows = static::$timestamps = static::$calls = static::$queries = static::$options = [];
        static::$answer = true;
    }

    public function __construct(array $options)
    {
        $this->type = (string)($options['type'] ?? '');
        if ($this->type === '') {
            throw new InvalidArgumentException('ArrayQueryableStorage needs the `type` option');
        }
        $this->indexFields = array_values((array)($options['index_fields'] ?? []));
        static::$options[$this->type] = $options;
    }

    private function count(string $method): void
    {
        static::$calls[$method] = (static::$calls[$method] ?? 0) + 1;
    }

    private function entry(string $key): array
    {
        $entry = ['storage_key' => $key, 'storage_timestamp' => static::$timestamps[$this->type][$key] ?? 1];
        foreach ($this->indexFields as $field) {
            $entry[$field] = static::$rows[$this->type][$key][$field] ?? null;
        }

        return $entry;
    }

    public function getIndexFields(): array
    {
        return $this->indexFields;
    }

    public function getKeyField(): string
    {
        return 'storage_key';
    }

    public function getMetaData(array $keys, bool $reload = false): array
    {
        $this->count('getMetaData');
        $list = [];
        foreach ($keys as $key) {
            $key = (string)$key;
            if (isset(static::$rows[$this->type][$key])) {
                $list[$key] = $this->entry($key);
            }
        }

        return $list;
    }

    public function getExistingKeys(): array
    {
        $this->count('getExistingKeys');
        $keys = array_map('strval', array_keys(static::$rows[$this->type] ?? []));
        sort($keys);
        $list = [];
        foreach ($keys as $key) {
            $list[$key] = $this->entry($key);
        }

        return $list;
    }

    public function hasKey(string $key): bool
    {
        return isset(static::$rows[$this->type][$key]);
    }

    public function hasKeys(array $keys): array
    {
        $list = [];
        foreach ($keys as $key) {
            $list[$key] = $this->hasKey((string)$key);
        }

        return $list;
    }

    public function createRows(array $rows): array
    {
        $list = [];
        foreach ($rows as $row) {
            $key = bin2hex(random_bytes(8));
            $list += $this->replaceRows([$key => $row]);
        }

        return $list;
    }

    public function readRows(array $rows, ?array &$fetched = null): array
    {
        $this->count('readRows');
        $list = [];
        foreach ($rows as $key => $row) {
            $key = (string)$key;
            if (null === $row || is_scalar($row)) {
                $stored = static::$rows[$this->type][$key] ?? null;
                $row = null === $stored ? null : $stored + ['__META' => ['storage_key' => $key, 'storage_timestamp' => static::$timestamps[$this->type][$key] ?? 1]];
                if (null !== $row && null !== $fetched) {
                    $fetched[$key] = $row;
                }
            }
            $list[$key] = $row;
        }

        return $list;
    }

    public function updateRows(array $rows): array
    {
        $list = [];
        foreach ($rows as $key => $row) {
            $list += $this->hasKey((string)$key) ? $this->replaceRows([$key => $row]) : [$key => null];
        }

        return $list;
    }

    public function deleteRows(array $rows): array
    {
        $this->count('deleteRows');
        $list = [];
        foreach ($rows as $key => $row) {
            $key = (string)$key;
            $list[$key] = isset(static::$rows[$this->type][$key]) ? $row : null;
            unset(static::$rows[$this->type][$key], static::$timestamps[$this->type][$key]);
        }

        return $list;
    }

    public function replaceRows(array $rows): array
    {
        $this->count('replaceRows');
        $list = [];
        foreach ($rows as $key => $row) {
            $key = (string)($row['__META']['storage_key'] ?? $key);
            if (str_starts_with($key, '@@')) {
                $key = bin2hex(random_bytes(8));
            }
            unset($row['__META']);
            static::$rows[$this->type][$key] = $row;
            static::$timestamps[$this->type][$key] = (static::$timestamps[$this->type][$key] ?? 1) + 1;
            $list[$key] = $row + ['__META' => ['storage_key' => $key, 'storage_timestamp' => static::$timestamps[$this->type][$key]]];
        }

        return $list;
    }

    public function copyRow(string $src, string $dst): bool
    {
        if (!$this->hasKey($src) || $this->hasKey($dst)) {
            return false;
        }
        static::$rows[$this->type][$dst] = static::$rows[$this->type][$src];

        return true;
    }

    public function renameRow(string $src, string $dst): bool
    {
        if (!$this->copyRow($src, $dst)) {
            return false;
        }
        unset(static::$rows[$this->type][$src]);

        return true;
    }

    public function getStoragePath(?string $key = null): ?string
    {
        return null;
    }

    public function getMediaPath(?string $key = null): ?string
    {
        return null;
    }

    public function getStorageId(): string
    {
        return 'array:' . $this->type;
    }

    /**
     * Conditions `eq`/`in` (string equality on a value or any list item), `from`/`to` (numbers) and `contains`,
     * order by `key` or a field, offset, limit, keys and total. Search is not supported (null).
     */
    public function query(FlexStorageQuery $query): ?FlexStorageResult
    {
        $this->count('query');
        static::$queries[] = $query;
        if (!static::$answer || ($query->search !== null && $query->search !== '')) {
            return null;
        }

        $keys = array_map('strval', array_keys(static::$rows[$this->type] ?? []));
        sort($keys);
        if (null !== $query->keys) {
            $keys = array_values(array_intersect($keys, array_map('strval', $query->keys)));
        }

        $keys = array_values(array_filter($keys, function (string $key) use ($query): bool {
            $row = static::$rows[$this->type][$key];
            foreach ($query->conditions as $condition) {
                $value = $row[$condition['field']] ?? null;
                $values = is_array($value) ? $value : [$value];
                $wanted = (array)$condition['value'];
                $match = false;
                foreach ($values as $item) {
                    $match = match ($condition['op']) {
                        'eq', 'in' => is_scalar($item) && in_array((string)$item, $wanted, true),
                        'from' => is_numeric($item) && (float)$item >= (float)$condition['value'],
                        'to' => is_numeric($item) && (float)$item <= (float)$condition['value'],
                        'contains' => is_string($item) && mb_stripos($item, (string)$condition['value']) !== false,
                    };
                    if ($match) {
                        break;
                    }
                }
                if (!$match) {
                    return false;
                }
            }

            return true;
        }));

        foreach (array_reverse($query->orderBy, true) as $field => $direction) {
            $values = [];
            foreach ($keys as $key) {
                $values[$key] = in_array($field, ['key', 'storage_key'], true) ? $key : (static::$rows[$this->type][$key][$field] ?? null);
            }
            usort($keys, static fn(string $a, string $b): int => ($direction === 'desc' ? -1 : 1) * ($values[$a] <=> $values[$b]));
        }

        $total = count($keys);
        $keys = array_slice($keys, $query->offset, $query->limit);

        return new FlexStorageResult($keys, $query->withTotal ? $total : null);
    }
}

/**
 * A storage that answers queries itself: single loads and key lists read only their own entries, backlinks and delete
 * plans ask query() first and fall back when it can't answer, the caches stay in memory, and the normaliser resolves
 * registered storage type names.
 */
class FlexQueryableStorageTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;
    /** @var array */
    protected $schemes;
    /** @var string */
    protected $root;
    /** @var Flex */
    protected $flex;
    /** @var array<string,string> */
    protected $storageTypes;
    /** @var array<int,callable> */
    protected $listeners = [];

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $folder = 'tmp/flex-queryable-' . bin2hex(random_bytes(4));
        $this->root = GRAV_ROOT . '/' . $folder;
        mkdir($this->root . '/data', 0775, true);

        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $this->schemes = $property->getValue($locator);
        $property->setValue($locator, ['user-data' => ['' => [$folder . '/data']]] + $this->schemes);
        $locator->clearCache();

        $registry = new ReflectionProperty(FlexDirectoryConfig::class, 'storageTypes');
        $this->storageTypes = $registry->getValue();
        FlexDirectoryConfig::registerStorageType('database', ArrayQueryableStorage::class);

        ArrayQueryableStorage::reset();
        ArrayQueryableStorage::$rows = [
            'authors' => ['tolkien' => ['name' => 'Tolkien'], 'herbert' => ['name' => 'Herbert'], 'le-guin' => ['name' => 'Le Guin']],
            'books' => [
                'hobbit' => ['title' => 'The Hobbit', 'author' => 'tolkien', 'sequel' => 'lotr', 'year' => 1937],
                'lotr' => ['title' => 'The Lord of the Rings', 'author' => 'tolkien', 'year' => 1954],
                'dune' => ['title' => 'Dune', 'author' => 'herbert', 'year' => 1965],
            ],
            'reviews' => ['r1' => ['title' => 'R1', 'book' => 'lotr'], 'r2' => ['title' => 'R2', 'book' => 'lotr'], 'r3' => ['title' => 'R3', 'book' => 'dune']],
            'comments' => ['c1' => ['text' => 'C1', 'review' => 'r1'], 'c2' => ['text' => 'C2', 'review' => 'r3']],
        ];

        $this->flex = $this->grav['flex'];
        $this->add('authors', "    name: { type: text, list: link }\n");
        $this->add('books', "    title: { type: text, list: link, search: true }\n    author: { type: relation, to: authors }\n    sequel: { type: relation, to: books, on_delete: nullify, inverse: prequels }\n    year: { type: number, index: true, list: true }\n    tags: { type: selectize, multiple: true }\n");
        $this->add('reviews', "    title: { type: text }\n    book: { type: relation, to: books, on_delete: cascade }\n");
        $this->add('comments', "    text: { type: text }\n    review: { type: relation, to: reviews, on_delete: cascade }\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->listeners as $listener) {
            $this->grav['events']->removeListener('onFlexDeletePlan', $listener);
        }
        (new ReflectionProperty(FlexDirectoryConfig::class, 'storageTypes'))->setValue(null, $this->storageTypes);
        ArrayQueryableStorage::reset();

        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $property->setValue($locator, $this->schemes);
        $locator->clearCache();
        TestFolder::delete($this->root);
        parent::tearDown();
    }

    private function blueprint(string $type, string $fields, string $head = "storage: database\n"): string
    {
        $file = $this->root . "/{$type}.yaml";
        file_put_contents($file, "title: " . ucfirst($type) . "\ntype: flex-objects\nlabel: '{{ object.title ?? object.name }}'\n{$head}form:\n  fields:\n{$fields}");

        return $file;
    }

    private function add(string $type, string $fields, array $defaults = []): FlexDirectory
    {
        $directory = new FlexDirectory($type, $this->blueprint($type, $fields), $defaults + [
            'enabled' => true,
            'object' => ['cache' => ['index' => ['enabled' => true], 'object' => ['enabled' => true]]],
        ]);
        $this->flex->addDirectory($directory);

        return $directory;
    }

    private function directory(string $type): FlexDirectory
    {
        return $this->flex->getDirectory($type);
    }

    private function calls(string $method): int
    {
        return ArrayQueryableStorage::$calls[$method] ?? 0;
    }

    public function testTheShortFormPicksTheRegisteredStorageWithItsOptions(): void
    {
        $books = $this->directory('books');
        self::assertInstanceOf(ArrayQueryableStorage::class, $books->getStorage());

        $options = ArrayQueryableStorage::$options['books'];
        self::assertSame('books', $options['type']);
        self::assertSame(['author', 'sequel', 'year'], $options['index_fields']);
        self::assertSame(['title'], $options['search_fields']);
        self::assertSame(['title', 'year'], $options['list_fields']);
        self::assertSame(['type' => 'relation', 'multiple' => false], $options['fields']['author']);
        self::assertSame(['type' => 'selectize', 'multiple' => true], $options['fields']['tags']);
        self::assertSame(['title', 'author', 'sequel', 'year', 'tags'], array_keys($options['fields']));
        self::assertSame(['author', 'sequel', 'year'], $books->getIndexFields());
    }

    public function testSingleObjectsAndKeyListsNeverLoadTheFullIndex(): void
    {
        $books = $this->directory('books');

        self::assertSame('The Hobbit', $books->getObject('hobbit')->getProperty('title'));
        self::assertSame('Dune', $books->getObject('dune', 'key')->getProperty('title'));
        self::assertSame('Dune', $books->getObject('dune', 'storage_key')->getProperty('title'));
        self::assertNull($books->getObject('missing'));

        $index = $books->getIndex(['dune', 'missing', 'hobbit']);
        self::assertSame(['dune', 'hobbit'], $index->getKeys());
        self::assertSame(1965, $index->getIndexMap('year')['dune']);
        self::assertSame(['dune', 'hobbit'], $books->getIndex(['dune', 'hobbit'], 'storage_key')->getKeys());

        $collection = $books->getCollection(['lotr', 'hobbit']);
        self::assertSame(['lotr', 'hobbit'], $collection->getKeys());
        self::assertSame(['The Lord of the Rings', 'The Hobbit'], array_values($collection->getCollection()->getProperty('title')));

        // related() loads its targets as a key list too.
        self::assertSame('Tolkien', $books->getObject('hobbit')->related('author')->getProperty('name'));

        self::assertSame(0, $this->calls('getExistingKeys'));
        self::assertGreaterThan(0, $this->calls('getMetaData'));
    }

    public function testOtherKeyFieldsAndTheFullIndexUseTheStorageEntries(): void
    {
        $books = $this->directory('books');

        // A key field other than the key loads the full index, from the storage's own entries.
        $books->getObject('books.obj:hobbit', 'flex_key');
        self::assertSame(1, $this->calls('getExistingKeys'));

        $index = $books->getIndex();
        self::assertSame(['dune', 'hobbit', 'lotr'], $index->getKeys());
        self::assertSame(['dune' => 'herbert', 'hobbit' => 'tolkien', 'lotr' => 'tolkien'], $index->getIndexMap('author'));
        self::assertSame(1, $this->calls('getExistingKeys'), 'The index stays in memory for the request.');

        // With the full index in memory, key lists are selected from it.
        $metaCalls = $this->calls('getMetaData');
        self::assertSame(['lotr', 'dune'], $books->getIndex(['lotr', 'dune'])->getKeys());
        self::assertSame($metaCalls, $this->calls('getMetaData'));
    }

    public function testLoadEntriesFromStorageTakesTheStorageEntries(): void
    {
        // Even a queryable storage that looks indexed to the file code path gives its own entries, untouched.
        $storage = new IndexedArrayQueryableStorage(['type' => 'books', 'index_fields' => ['author', 'sequel', 'year']]);
        $entries = GenericIndex::loadEntriesFromStorage($storage);

        self::assertSame($storage->getExistingKeys(), $entries);
        self::assertSame(['storage_key' => 'hobbit', 'storage_timestamp' => 1, 'author' => 'tolkien', 'sequel' => 'lotr', 'year' => 1937], $entries['hobbit']);
        self::assertSame(2, $this->calls('getExistingKeys'));
        self::assertSame(0, $this->calls('readRows'));
        self::assertFileDoesNotExist($this->root . '/data/flex/indexes/books.json');
    }

    public function testSavesAndDeletesDontRebuildTheIndex(): void
    {
        $books = $this->directory('books');
        $dune = $books->getObject('dune');
        $dune->setProperty('year', 1966);
        $dune->save();
        self::assertSame(1966, $books->getObject('dune')->getProperty('year'));
        self::assertSame(1966, ArrayQueryableStorage::$rows['books']['dune']['year']);

        $this->directory('comments')->getObject('c2')->delete();
        self::assertArrayNotHasKey('c2', ArrayQueryableStorage::$rows['comments']);
        self::assertSame(0, $this->calls('getExistingKeys'));
    }

    public function testQueryIndexReturnsTheResultInOrderWithTheTotal(): void
    {
        $books = $this->directory('books');

        $index = $books->queryIndex(new FlexStorageQuery(
            conditions: [['field' => 'author', 'op' => 'eq', 'value' => 'tolkien']],
            orderBy: ['year' => 'desc'],
            limit: 1,
            withTotal: true,
        ));
        self::assertInstanceOf(FlexIndex::class, $index);
        self::assertSame(['lotr'], $index->getKeys());
        self::assertSame(2, $index->getQueryTotal());
        self::assertSame('The Lord of the Rings', $index->getCollection()->first()->getProperty('title'));

        $index = $books->queryIndex(new FlexStorageQuery(orderBy: ['year' => 'asc']));
        self::assertSame(['hobbit', 'lotr', 'dune'], $index->getKeys());
        self::assertNull($index->getQueryTotal(), 'No total unless the query asks for one.');
        self::assertNull($index->filterBy(['author' => 'tolkien'])->getQueryTotal(), 'Indexes made from it carry no total.');
        self::assertNull($books->getIndex(['dune'])->getQueryTotal());

        ArrayQueryableStorage::$answer = false;
        self::assertNull($books->queryIndex(new FlexStorageQuery([['field' => 'author', 'op' => 'eq', 'value' => 'tolkien']])));

        self::assertSame(0, $this->calls('getExistingKeys'));
    }

    public function testQueryIndexIsNullForOtherStorages(): void
    {
        $file = $this->blueprint('notes', "    title: { type: text }\n", '');
        $notes = new FlexDirectory('notes', $file, ['enabled' => true]);
        $this->flex->addDirectory($notes);

        self::assertInstanceOf(SimpleStorage::class, $notes->getStorage());
        self::assertNull($notes->queryIndex(new FlexStorageQuery()));
        self::assertNull($notes->getIndex()->getQueryTotal());
    }

    public function testReferencedByAsksTheStorageAndFallsBack(): void
    {
        $tolkien = $this->directory('authors')->getObject('tolkien');

        self::assertSame(['hobbit', 'lotr'], $tolkien->referencedBy('books')->getKeys());
        self::assertSame(1, $this->calls('query'));
        $query = ArrayQueryableStorage::$queries[0];
        self::assertSame([['field' => 'author', 'op' => 'eq', 'value' => 'tolkien']], $query->conditions);
        self::assertSame(0, $this->calls('getExistingKeys'));

        ArrayQueryableStorage::$answer = false;
        self::assertSame(['hobbit', 'lotr'], $tolkien->referencedBy('books')->getKeys());
        self::assertSame(1, $this->calls('getExistingKeys'), 'Without an answer the source index is read.');
    }

    public function testDeletePlansAskTheStorageAndFallBack(): void
    {
        $plan = FlexDeletePlan::create($this->directory('authors')->getObject('tolkien'));
        self::assertTrue($plan->isBlocked());
        self::assertSame(['hobbit', 'lotr'], $plan->getBlockers()[0]['keys']);
        self::assertGreaterThan(0, $this->calls('query'));
        self::assertSame(0, $this->calls('getExistingKeys'));

        $answered = FlexDeletePlan::create($this->directory('books')->getObject('lotr'));

        ArrayQueryableStorage::$answer = false;
        $fallback = FlexDeletePlan::create($this->directory('books')->getObject('lotr'));
        self::assertGreaterThan(0, $this->calls('getExistingKeys'));
        self::assertSame($answered->getDeletes(), $fallback->getDeletes());
        self::assertSame($answered->getNullifies(), $fallback->getNullifies());

        try {
            $this->directory('authors')->getObject('tolkien')->delete();
            self::fail('Expected the delete to be blocked.');
        } catch (FlexRestrictException $e) {
            self::assertSame(['hobbit', 'lotr'], $e->getBlockers()[0]['keys']);
        }
    }

    public function testDeletePlansReadNoMoreReferrersThanTheLimitAndStillCountTheBlockers(): void
    {
        for ($i = 0; $i < FlexDeletePlan::MAX_WRITES + 100; $i++) {
            ArrayQueryableStorage::$rows['books']["many{$i}"] = ['title' => "Many {$i}", 'author' => 'herbert'];
            ArrayQueryableStorage::$rows['reviews']["bulk{$i}"] = ['title' => "Bulk {$i}", 'book' => 'hobbit'];
        }

        $plan = FlexDeletePlan::create($this->directory('authors')->getObject('herbert'));
        self::assertTrue($plan->isBlocked());
        self::assertCount(FlexDeletePlan::MAX_WRITES + 1, $plan->getBlockers()[0]['keys']);
        self::assertSame(FlexDeletePlan::MAX_WRITES + 101, $plan->getBlockers()[0]['count'], 'Every blocker is counted, dune too');
        foreach (ArrayQueryableStorage::$queries as $query) {
            self::assertSame(FlexDeletePlan::MAX_WRITES + 1, $query->limit);
            self::assertTrue($query->withTotal);
        }

        ArrayQueryableStorage::$queries = [];
        $plan = FlexDeletePlan::create($this->directory('books')->getObject('hobbit'));
        self::assertTrue($plan->isTooLarge());
        self::assertFalse($plan->isBlocked());
        self::assertLessThanOrEqual(FlexDeletePlan::MAX_WRITES + 2, $plan->getWriteCount());
    }

    public function testRunningAPlanFiresOnFlexDeletePlanOnceWithTheGettersFilled(): void
    {
        $events = [];
        $listener = function (Event $event) use (&$events): void {
            $plan = $event['plan'];
            $events[] = [
                'object' => $event['object']->getFlexType() . '/' . $event['object']->getKey(),
                'deletes' => $plan->getDeletes(),
                'nullifies' => $plan->getNullifies(),
                'stored' => isset(ArrayQueryableStorage::$rows['reviews']['r1']),
            ];
        };
        $this->listeners[] = $listener;
        $this->grav['events']->addListener('onFlexDeletePlan', $listener);

        // Planning alone (the API's delete check) fires nothing.
        FlexDeletePlan::create($this->directory('books')->getObject('lotr'));
        self::assertSame([], $events);

        $this->directory('books')->getObject('lotr')->delete();

        self::assertCount(1, $events, 'Cascaded deletes do not fire it again.');
        self::assertSame('books/lotr', $events[0]['object']);
        self::assertTrue($events[0]['stored'], 'It fires before anything is written.');
        self::assertSame([
            ['type' => 'books', 'key' => 'lotr', 'depth' => 0],
            ['type' => 'reviews', 'key' => 'r1', 'depth' => 1],
            ['type' => 'reviews', 'key' => 'r2', 'depth' => 1],
            ['type' => 'comments', 'key' => 'c1', 'depth' => 2],
        ], $events[0]['deletes']);
        self::assertSame([['type' => 'books', 'key' => 'hobbit', 'changes' => ['sequel' => ['lotr']]]], $events[0]['nullifies']);

        self::assertArrayNotHasKey('lotr', ArrayQueryableStorage::$rows['books']);
        self::assertArrayNotHasKey('r1', ArrayQueryableStorage::$rows['reviews']);
        self::assertArrayNotHasKey('c1', ArrayQueryableStorage::$rows['comments']);
        self::assertArrayNotHasKey('sequel', ArrayQueryableStorage::$rows['books']['hobbit']);

        // A delete with nothing pointing at it is still one plan.
        $this->directory('comments')->getObject('c2')->delete();
        self::assertCount(2, $events);
        self::assertSame([['type' => 'comments', 'key' => 'c2', 'depth' => 0]], $events[1]['deletes']);
        self::assertSame([], $events[1]['nullifies']);

        // A blocked delete fires nothing.
        try {
            $this->directory('authors')->getObject('tolkien')->delete();
        } catch (FlexRestrictException $e) {
        }
        self::assertCount(2, $events);
    }

    public function testCachesAreMemoryOnlyAndKeyedByTheStorageId(): void
    {
        $books = $this->directory('books');
        self::assertInstanceOf(MemoryCache::class, $books->getCache('index'));
        self::assertInstanceOf(MemoryCache::class, $books->getCache('object'));

        $method = new ReflectionMethod($books, 'getStorageCacheKey');
        $cache = $this->grav['cache'];
        self::assertSame($cache->getSharedKey() . '-' . substr(md5('array:books'), 0, 8), $method->invoke($books, $cache));

        // The same cache settings on a file directory keep the persistent cache.
        $file = $this->blueprint('notes', "    title: { type: text }\n", '');
        $notes = new FlexDirectory('notes', $file, ['enabled' => true, 'object' => ['cache' => ['index' => ['enabled' => true]]]]);
        self::assertNotInstanceOf(MemoryCache::class, $notes->getCache('index'));
    }

    public function testShortFormAndSiteConfigPrecedence(): void
    {
        // Plugin defaults and the site config count as `config.data.storage`, which wins over the short form.
        $file = $this->blueprint('pinned', "    title: { type: text }\n");
        $pinned = new FlexDirectory('pinned', $file, ['enabled' => true, 'data' => ['storage' => 'user-data://pinned.json']]);
        self::assertInstanceOf(SimpleStorage::class, $pinned->getStorage());

        $file = $this->blueprint('moved', "    title: { type: text }\n", '');
        $moved = new FlexDirectory('moved', $file, ['enabled' => true, 'data' => ['storage' => 'database']]);
        self::assertInstanceOf(ArrayQueryableStorage::class, $moved->getStorage());
    }

    public function testAnUnregisteredTypeFallsBackToTheDefaultFileStorage(): void
    {
        (new ReflectionProperty(FlexDirectoryConfig::class, 'storageTypes'))->setValue(null, []);
        $file = $this->blueprint('orphans', "    title: { type: text }\n");
        $orphans = new FlexDirectory('orphans', $file, ['enabled' => true]);

        $handler = new \Monolog\Handler\TestHandler();
        $this->grav['log']->pushHandler($handler);
        try {
            self::assertSame('database', $orphans->getConfig('data.storage_unknown'));
            self::assertInstanceOf(SimpleStorage::class, $orphans->getStorage());
            self::assertTrue($handler->hasWarningThatContains('orphans asks for storage type `database`'), 'a live directory logs the fallback');
            self::assertCount(1, $handler->getRecords(), 'once per directory');
        } finally {
            $this->grav['log']->popHandler();
        }

        // Normalising a blueprint on its own (the doctor, the builder preview) logs nothing.
        $handler = new \Monolog\Handler\TestHandler();
        $this->grav['log']->pushHandler($handler);
        try {
            FlexDirectoryConfig::normalize('orphans', ['storage' => 'database']);
            self::assertFalse($handler->hasWarningRecords());
        } finally {
            $this->grav['log']->popHandler();
        }
    }

    public function testNormaliserResolvesTypeNamesInEveryForm(): void
    {
        $fields = ['form' => ['fields' => ['title' => ['type' => 'text']]]];

        $short = FlexDirectoryConfig::normalize('a', ['storage' => 'database'] + $fields)['data']['storage'];
        self::assertSame(ArrayQueryableStorage::class, $short['class']);

        $shortArray = FlexDirectoryConfig::normalize('a', ['storage' => ['type' => 'database', 'options' => ['x' => 1]]] + $fields)['data']['storage'];
        self::assertSame(ArrayQueryableStorage::class, $shortArray['class']);
        self::assertSame(1, $shortArray['options']['x']);
        self::assertArrayNotHasKey('type', $shortArray);

        $string = FlexDirectoryConfig::normalize('a', ['config' => ['data' => ['storage' => 'database']]] + $fields)['data']['storage'];
        self::assertSame(ArrayQueryableStorage::class, $string['class']);

        // A site config `{ type: database }` merged over a blueprint's storage class and options: the type wins.
        $merged = FlexDirectoryConfig::normalize('a', ['config' => ['data' => ['storage' => ['class' => FolderStorage::class, 'options' => ['folder' => 'user-data://a', 'key' => 'id'], 'type' => 'database']]]] + $fields)['data']['storage'];
        self::assertSame(ArrayQueryableStorage::class, $merged['class']);
        self::assertSame('id', $merged['options']['key']);

        $class = FlexDirectoryConfig::normalize('a', ['config' => ['data' => ['storage' => ['class' => ArrayQueryableStorage::class]]]] + $fields)['data']['storage'];
        self::assertSame('a', $class['options']['type']);

        // `config.data.storage` wins over the top-level key.
        $config = FlexDirectoryConfig::normalize('a', ['storage' => 'database', 'config' => ['data' => ['storage' => 'user-data://a.yaml']]] + $fields);
        self::assertSame('user-data://a.yaml', $config['data']['storage']);

        // Folder and file strings keep their meaning, at either place.
        self::assertSame('user-data://flex-objects/a', FlexDirectoryConfig::normalize('a', ['storage' => 'user-data://flex-objects/a'] + $fields)['data']['storage']);
        self::assertSame('user-data://flex-objects/a.json', FlexDirectoryConfig::normalize('a', $fields)['data']['storage']);
        self::assertSame('a.json', FlexDirectoryConfig::normalize('a', ['config' => ['data' => ['storage' => 'a.json']]] + $fields)['data']['storage']);
    }

    public function testExplicitOptionsWinAndIndexFieldsAreMerged(): void
    {
        $blueprint = [
            'storage' => ['type' => 'database', 'options' => ['type' => 'other', 'search_fields' => ['body'], 'index_fields' => ['extra']]],
            'form' => ['fields' => [
                'title' => ['type' => 'text', 'search' => true],
                'body' => ['type' => 'textarea'],
                'owner' => ['type' => 'relation', 'to' => 'authors'],
            ]],
        ];
        $options = FlexDirectoryConfig::normalize('posts', $blueprint)['data']['storage']['options'];

        self::assertSame('other', $options['type']);
        self::assertSame(['body'], $options['search_fields']);
        self::assertSame(['extra', 'owner'], $options['index_fields']);
        self::assertSame(['title', 'owner'], $options['list_fields']);
        self::assertArrayNotHasKey('indexed', $options);
        self::assertArrayNotHasKey('index_file', $options);

        // Without index fields the option is still there, empty.
        $options = FlexDirectoryConfig::normalize('plain', ['storage' => 'database', 'form' => ['fields' => ['title' => ['type' => 'text']]]])['data']['storage']['options'];
        self::assertSame([], $options['index_fields']);

        // File storages get none of these options.
        $storage = FlexDirectoryConfig::normalize('files', ['form' => ['fields' => ['owner' => ['type' => 'relation', 'to' => 'authors']]]])['data']['storage'];
        self::assertSame(['folder', 'index_fields'], array_keys($storage['options']));
    }

    public function testUnknownTypeNamesFallBackToTheDefaultFileStorage(): void
    {
        foreach ([['storage' => 'databse'], ['config' => ['data' => ['storage' => 'mongo']]], ['storage' => ['type' => 'mongo']], ['config' => ['data' => ['storage' => ['type' => 'mongo', 'options' => []]]]]] as $blueprint) {
            $data = FlexDirectoryConfig::normalize('things', $blueprint)['data'];
            self::assertSame('user-data://flex-objects/things.json', $data['storage'], json_encode($blueprint));
            self::assertContains($data['storage_unknown'], ['databse', 'mongo']);
        }

        // Paths and known types are not unknown.
        self::assertArrayNotHasKey('storage_unknown', FlexDirectoryConfig::normalize('things', ['storage' => 'user-data://things.yaml'])['data']);
        self::assertArrayNotHasKey('storage_unknown', FlexDirectoryConfig::normalize('things', ['storage' => 'database'])['data']);

        // Without the database type registered (flex-objects 2.0 missing), `database` falls back too.
        (new ReflectionProperty(FlexDirectoryConfig::class, 'storageTypes'))->setValue(null, []);
        foreach ([['storage' => 'database'], ['config' => ['data' => ['storage' => ['type' => 'database']]]]] as $blueprint) {
            $data = FlexDirectoryConfig::normalize('things', $blueprint)['data'];
            self::assertSame('user-data://flex-objects/things.json', $data['storage']);
            self::assertSame('database', $data['storage_unknown']);
        }

        // An empty, null or boolean type is unknown too, under a name the doctor can show.
        foreach (['""' => '', 'null' => null, 'false' => false] as $expected => $name) {
            $data = FlexDirectoryConfig::normalize('things', ['storage' => ['type' => $name]])['data'];
            self::assertSame('user-data://flex-objects/things.json', $data['storage']);
            self::assertSame($expected, $data['storage_unknown']);
        }

        // Accounts, groups and pages have no safe default, so they still refuse.
        foreach (FlexDirectoryConfig::OWN_STORAGE_TYPES as $type) {
            try {
                FlexDirectoryConfig::normalize($type, ['storage' => 'mongo']);
                self::fail('Expected an error for ' . $type);
            } catch (InvalidArgumentException $e) {
                self::assertMatchesRegularExpression('/^Unknown storage type `mongo` for flex type "' . $type . '"/', $e->getMessage());
            }
        }
    }

    public function testBuiltInTypesAndOwnIndexClassesAreRefused(): void
    {
        $forms = [
            ['storage' => 'database'],
            ['config' => ['data' => ['storage' => ['type' => 'database']]]],
            ['config' => ['data' => ['storage' => ['class' => ArrayQueryableStorage::class]]]],
        ];
        foreach (FlexDirectoryConfig::OWN_STORAGE_TYPES as $type) {
            foreach ($forms as $blueprint) {
                try {
                    FlexDirectoryConfig::normalize($type, $blueprint);
                    self::fail("Expected {$type} to be refused");
                } catch (InvalidArgumentException $e) {
                    self::assertStringContainsString("Flex type \"{$type}\" can't use", $e->getMessage());
                }
            }
        }

        try {
            FlexDirectoryConfig::normalize('members', ['storage' => 'database', 'config' => ['data' => ['index' => \Grav\Common\Flex\Types\Users\UserIndex::class]]]);
            self::fail('Expected an index class with its own loading to be refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('loads its entries its own way', $e->getMessage());
        }

        // An index class that doesn't load its own entries is fine.
        $config = FlexDirectoryConfig::normalize('members', ['storage' => 'database', 'config' => ['data' => ['index' => \Grav\Common\Flex\Types\Generic\GenericIndex::class]]]);
        self::assertSame(ArrayQueryableStorage::class, $config['data']['storage']['class']);

        // File storages on the built-in types are untouched.
        $config = FlexDirectoryConfig::normalize('user-accounts', ['config' => ['data' => ['storage' => ['class' => FolderStorage::class, 'options' => ['folder' => 'account://']]]]]);
        self::assertSame(FolderStorage::class, $config['data']['storage']['class']);
    }

    public function testRegistryChecksNamesAndClasses(): void
    {
        self::assertSame(ArrayQueryableStorage::class, FlexDirectoryConfig::getStorageType('database'));
        self::assertNull(FlexDirectoryConfig::getStorageType('mongo'));

        FlexDirectoryConfig::registerStorageType('folder-json', FolderStorage::class);
        self::assertSame(FolderStorage::class, FlexDirectoryConfig::getStorageType('folder-json'));

        foreach ([['Database', ArrayQueryableStorage::class], ['1db', ArrayQueryableStorage::class], ['db', stdClass::class]] as [$name, $class]) {
            try {
                FlexDirectoryConfig::registerStorageType($name, $class);
                self::fail("Expected {$name} to be refused");
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }
}

/**
 * A queryable storage that also looks like an indexed file storage to {@see FlexIndex::loadEntriesFromStorage()}.
 */
class IndexedArrayQueryableStorage extends ArrayQueryableStorage
{
    public function isIndexed(): bool
    {
        return true;
    }

    public function getIndexFilePath(): string
    {
        return 'user-data://flex/indexes/books.json';
    }
}
