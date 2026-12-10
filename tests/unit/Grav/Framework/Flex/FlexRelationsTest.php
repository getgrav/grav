<?php

use Codeception\Util\Fixtures;
use Grav\Common\Data\Validation;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Grav;
use Grav\Framework\Flex\Flex;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexIdentifier;
use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\Interfaces\FlexCollectionInterface;
use Grav\Framework\Flex\Interfaces\FlexIndexInterface;
use Grav\Framework\Flex\Storage\FolderStorage;

/**
 * Folder storage that counts, per folder, the readRows() calls that read rows from the files.
 */
class FlexRelationsCountingStorage extends FolderStorage
{
    /** @var array<string,int> */
    public static array $calls = [];

    public function readRows(array $rows, ?array &$fetched = null): array
    {
        $missing = count(array_filter($rows, static fn($row): bool => null === $row || is_scalar($row)));
        if ($missing) {
            $name = basename($this->dataFolder);
            static::$calls[$name] = (static::$calls[$name] ?? 0) + 1;
        }

        return parent::readRows($rows, $fetched);
    }
}

/**
 * Relations between directories: related() and preloadRelated() resolve keys in batches, referencedBy() reads the
 * source index, labels are plain substitution and relation values validate against the target index.
 */
class FlexRelationsTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;
    /** @var array */
    protected $schemes;
    /** @var string */
    protected $root;
    /** @var Flex */
    protected $flex;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $folder = 'tmp/flex-relations-' . bin2hex(random_bytes(4));
        $this->root = GRAV_ROOT . '/' . $folder;
        mkdir($this->root . '/data', 0775, true);

        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $this->schemes = $property->getValue($locator);
        $property->setValue($locator, ['user-data' => ['' => [$folder . '/data']]] + $this->schemes);
        $locator->clearCache();

        $this->rows('authors', [
            'tolkien' => ['first_name' => 'J.R.R.', 'last_name' => 'Tolkien'],
            'herbert' => ['first_name' => 'Frank', 'last_name' => 'Herbert'],
            'nobody' => [],
        ]);
        $this->rows('genres', [
            'fantasy' => ['title' => 'Fantasy'],
            'children' => ['title' => 'Children'],
            'scifi' => ['title' => 'Science Fiction'],
        ]);
        $this->rows('books', [
            'hobbit' => ['title' => 'The Hobbit', 'author' => 'tolkien', 'genres' => ['fantasy', 'gone', 'children']],
            'lotr' => ['title' => 'The Lord of the Rings', 'author' => 'tolkien', 'genres' => ['fantasy'], 'editor' => 'herbert'],
            'dune' => ['title' => 'Dune', 'author' => 'herbert', 'genres' => ['scifi']],
            'anon' => ['title' => 'Anonymous'],
        ]);

        $this->flex = $this->grav['flex'];
        $this->flex->addDirectory($this->directory('authors', "label: '{{ object.last_name }}, {{ object.first_name }}'\n", "    first_name: { type: text }\n    last_name: { type: text }\n"));
        $this->flex->addDirectory($this->directory('genres', "label: '{{ object.title }}'\n", "    title: { type: text }\n"));
        $this->flex->addDirectory($this->directory('books', "label: '{{ object.title }}'\n", "    title: { type: text }\n    author: { type: relation, to: authors }\n    genres: { type: relation, to: genres, multiple: true, on_delete: nullify }\n    editor: { type: relation, to: authors, inverse: false }\n"));

        FlexRelationsCountingStorage::$calls = [];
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

    private function rows(string $type, array $rows): void
    {
        foreach ($rows as $key => $row) {
            mkdir($this->root . "/data/{$type}/{$key}", 0775, true);
            file_put_contents($this->root . "/data/{$type}/{$key}/item.json", json_encode($row));
        }
    }

    private function directory(string $type, string $top, string $fields, string $config = ''): FlexDirectory
    {
        $file = $this->root . "/{$type}.yaml";
        file_put_contents($file, "title: " . ucfirst($type) . "\ntype: flex-objects\n{$top}config:\n{$config}  data:\n    storage:\n      class: FlexRelationsCountingStorage\n      options:\n        folder: 'user-data://{$type}'\nform:\n  fields:\n{$fields}");

        return new FlexDirectory($type, $file, [
            'enabled' => true,
            'object' => ['cache' => ['index' => ['enabled' => false], 'object' => ['enabled' => false]]],
        ]);
    }

    private function calls(string $type): int
    {
        return FlexRelationsCountingStorage::$calls[$type] ?? 0;
    }

    public function testRelationsAreBuiltFromTheConfig(): void
    {
        $relations = $this->flex->getRelations('books');
        self::assertSame(['author', 'genres', 'editor'], array_map(static fn(FlexRelation $r): string => $r->name, $relations));

        $author = $this->flex->getDirectory('books')->getRelation('author');
        self::assertSame(['books', 'author', 'authors', false, 'restrict', 'books'], [$author->sourceType, $author->field, $author->targetType, $author->multiple, $author->onDelete, $author->inverse]);
        self::assertTrue($this->flex->getDirectory('books')->getRelation('genres')->multiple);

        // The hidden relation is a relation to authors, but has no reverse name.
        self::assertSame(['author', 'editor'], array_map(static fn(FlexRelation $r): string => $r->name, $this->flex->getRelationsTo('authors')));
        self::assertSame(['books'], array_keys($this->flex->getInverseRelations('authors')));
        self::assertSame([], $this->flex->getInverseRelations('books'));
        self::assertSame([], $this->flex->getRelations('authors'));
    }

    public function testRelatedLoadsTheTargetsInOneBatchInStoredOrder(): void
    {
        $hobbit = $this->flex->getObject('hobbit', 'books');

        $tolkien = $hobbit->related('author');
        self::assertSame('tolkien', $tolkien->getKey());
        self::assertSame('Tolkien', $tolkien->getProperty('last_name'));
        self::assertSame(1, $this->calls('authors'));

        $genres = $hobbit->related('genres');
        self::assertInstanceOf(FlexCollectionInterface::class, $genres);
        // Stored order, the missing key skipped.
        self::assertSame(['fantasy', 'children'], $genres->getKeys());
        self::assertSame(1, $this->calls('genres'));

        self::assertSame(['fantasy', 'gone', 'children'], $hobbit->getRelationKeys('genres'));
        self::assertNull($this->flex->getObject('anon', 'books')->related('author'));
        self::assertCount(0, $this->flex->getObject('anon', 'books')->related('genres'));

        try {
            $hobbit->related('publisher');
            self::fail('Expected an exception for an unknown relation.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('author, genres, editor', $e->getMessage());
        }
    }

    public function testPreloadRelatedReadsEachTargetOnceAndRelatedReadsFromMemory(): void
    {
        $books = $this->flex->getDirectory('books')->getIndex();
        // Building the index file the first time reads the books once.
        FlexRelationsCountingStorage::$calls = [];

        $books->preloadRelated('author', 'genres', 'unknown');
        // The keys come from the index entries: no book was loaded, one batch per target.
        self::assertSame(0, $this->calls('books'));
        self::assertSame(1, $this->calls('authors'));
        self::assertSame(1, $this->calls('genres'));

        $names = [];
        foreach ($books as $book) {
            $author = $book->related('author');
            $names[$book->getKey()] = $author ? $author->getProperty('last_name') : null;
            $book->related('genres');
        }
        self::assertSame(['anon' => null, 'dune' => 'Herbert', 'hobbit' => 'Tolkien', 'lotr' => 'Tolkien'], $names);
        self::assertSame(1, $this->calls('authors'));
        self::assertSame(1, $this->calls('genres'));

        // The collection version reads the keys from the loaded members.
        $this->flex->getDirectory('authors')->clearCache();
        FlexRelationsCountingStorage::$calls = [];
        $collection = $this->flex->getDirectory('books')->getIndex()->getCollection();
        self::assertSame($collection, $collection->preloadRelated('author'));
        self::assertSame(1, $this->calls('authors'));
        foreach ($collection as $book) {
            $book->related('author');
        }
        self::assertSame(1, $this->calls('authors'));
    }

    public function testReferencedByReadsTheSourceIndex(): void
    {
        $tolkien = $this->flex->getObject('tolkien', 'authors');
        $this->flex->getDirectory('books')->getIndex();
        FlexRelationsCountingStorage::$calls = [];

        $books = $tolkien->referencedBy('books');
        self::assertInstanceOf(FlexIndexInterface::class, $books);
        self::assertSame(['hobbit', 'lotr'], $books->getKeys());
        self::assertCount(2, $books);
        self::assertSame(0, $this->calls('books'));

        self::assertSame(['hobbit', 'lotr'], $this->flex->getObject('fantasy', 'genres')->referencedBy('books')->getKeys());
        self::assertCount(0, $this->flex->getObject('nobody', 'authors')->referencedBy('books'));

        try {
            $tolkien->referencedBy('editors');
            self::fail('Expected an exception for an unknown inverse name.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('valid names: books', $e->getMessage());
        }
    }

    public function testRelationshipsGetGenericIdentifiers(): void
    {
        $lotr = $this->flex->getObject('lotr', 'books');

        $author = $lotr->getRelationship('author');
        self::assertSame('to-one', $author->getCardinality());
        self::assertSame('tolkien', $author->getIdentifier()->getId());
        self::assertSame('Tolkien', $author->fetch()->getProperty('last_name'));

        $genres = $lotr->getRelationship('genres');
        self::assertSame('to-many', $genres->getCardinality());
        self::assertCount(1, $genres);
        self::assertInstanceOf(FlexIdentifier::class, $lotr->initRelationship('genres')[0]);
        self::assertNull($this->flex->getObject('anon', 'books')->initRelationship('author'));
    }

    public function testObjectLabels(): void
    {
        $authors = $this->flex->getDirectory('authors');
        self::assertSame('Tolkien, J.R.R.', $authors->getObjectLabel($authors->getObject('tolkien')));
        // Separators alone are no label: the key is.
        self::assertSame('nobody', $authors->getObjectLabel($authors->getObject('nobody')));

        $books = $this->flex->getDirectory('books');
        self::assertSame('The Hobbit', $books->getObjectLabel($books->getObject('hobbit')));

        // No top-level label: the edit title template when it fits, dotted fields and fallbacks included.
        $this->rows('posts', ['a' => ['header' => ['title' => 'Nested']], 'b' => ['name' => 'B'], 'c' => []]);
        $posts = $this->directory('posts', '', "    header.title: { type: text }\n    name: { type: text, list: link }\n", "  admin:\n    edit:\n      title:\n        template: \"{{ object.header.title ?? 'Untitled' | e }}\"\n");
        self::assertSame('Nested', $posts->getObjectLabel($posts->getObject('a')));
        self::assertSame('Untitled', $posts->getObjectLabel($posts->getObject('b')));

        // A template outside the subset is not rendered: the list title field, then the key.
        $this->rows('notes', ['a' => ['name' => 'Note A'], 'b' => []]);
        $notes = $this->directory('notes', '', "    name: { type: text, list: link }\n", "  admin:\n    edit:\n      title:\n        template: \"{{ form.value('name') }}\"\n");
        self::assertSame('Note A', $notes->getObjectLabel($notes->getObject('a')));
        self::assertSame('b', $notes->getObjectLabel($notes->getObject('b')));

        // A value reader decides what the label may use: a field it answers null for is empty.
        $hidden = static fn (string $field): mixed => null;
        self::assertSame('tolkien', $authors->getObjectLabel($authors->getObject('tolkien'), $hidden));
        self::assertSame('Untitled', $posts->getObjectLabel($posts->getObject('a'), $hidden));
        self::assertSame('b', $notes->getObjectLabel($notes->getObject('b'), $hidden));
        $only = static fn (string $field): mixed => $field === 'header.title' ? 'Read' : null;
        self::assertSame('Read', $posts->getObjectLabel($posts->getObject('b'), $only));
        self::assertSame('Note A', $notes->getObjectLabel($notes->getObject('a'), static fn (string $field): mixed => $field === 'name' ? 'Note A' : null));

        self::assertTrue(FlexDirectory::isLabelTemplate("{{ object.a }} - {{ object.b.c ?? 'x' | upper }}"));
        self::assertFalse(FlexDirectory::isLabelTemplate("{{ object.a|default('x') }}"));
        self::assertFalse(FlexDirectory::isLabelTemplate("{% if object.a %}{{ object.a }}{% endif %}"));
        self::assertFalse(FlexDirectory::isLabelTemplate('plain'));
    }

    public function testRelationValuesValidateAndFilter(): void
    {
        $single = ['type' => 'relation', 'to' => 'authors', 'name' => 'author', 'label' => 'Author'];
        $multiple = ['type' => 'relation', 'to' => 'genres', 'multiple' => true, 'name' => 'genres', 'label' => 'Genres'];

        self::assertSame([], Validation::validate('tolkien', $single));
        self::assertSame([], Validation::validate(['fantasy', 'scifi'], $multiple));
        self::assertSame([], Validation::validate('fantasy, scifi', $multiple));
        // An unknown key fails with the generic message: it never says which keys exist.
        $messages = Validation::validate('nobody-here', $single);
        self::assertSame(['author' => ['Invalid input in "Author"']], $messages);
        $messages = Validation::validate(['fantasy', 'gone'], $multiple);
        self::assertSame(['genres' => ['Invalid input in "Genres"']], $messages);
        self::assertNotSame([], Validation::validate(['tolkien'], $single));
        self::assertNotSame([], Validation::validate([['nested']], $multiple));
        // A target that isn't registered is not checked.
        self::assertSame([], Validation::validate('anything', ['to' => 'unregistered'] + $single));

        self::assertSame('tolkien', Validation::filter(' tolkien ', $single));
        self::assertNull(Validation::filter('', $single));
        self::assertSame(['b', 'a'], Validation::filter('b, a, b,,', $multiple));
        self::assertSame(['1', 'a'], Validation::filter([1, ' a ', '', 'a'], $multiple));

        // A relation field with its own validate.type (groups: commalist) keeps that type's behaviour.
        $commalist = $multiple + ['validate' => ['type' => 'commalist']];
        self::assertSame(['fantasy', 'gone'], Validation::filter('fantasy, gone', $commalist));
        self::assertSame([], Validation::validate(['fantasy', 'gone'], $commalist));
    }

    public function testRelatedWithoutKeysLeavesTheTargetIndexAlone(): void
    {
        $anon = $this->flex->getDirectory('books')->getObject('anon', 'key');
        $indexes = new ReflectionProperty(FlexDirectory::class, 'indexes');
        $authors = $this->flex->getDirectory('authors');
        $genres = $this->flex->getDirectory('genres');

        self::assertNull($anon->related('author'));
        $list = $anon->related('genres');
        self::assertInstanceOf(FlexCollectionInterface::class, $list);
        self::assertCount(0, $list);
        self::assertSame([], $indexes->getValue($authors));
        self::assertSame([], $indexes->getValue($genres));
        self::assertSame(0, $this->calls('authors') + $this->calls('genres'));
    }

    public function testRequiredMultipleRelationsNeedAKeyAndDisabledTargetsArentChecked(): void
    {
        $required = ['type' => 'relation', 'to' => 'genres', 'multiple' => true, 'name' => 'genres', 'label' => 'Genres', 'validate' => ['required' => true]];
        foreach (['', ',', [''], [], ' , '] as $value) {
            self::assertNotSame([], Validation::validate($value, $required), json_encode($value));
        }
        self::assertSame([], Validation::validate(['fantasy'], $required));

        $optional = ['validate' => []] + $required;
        foreach ([',', ['']] as $value) {
            self::assertSame([], Validation::validate($value, $optional), json_encode($value));
        }

        $single = ['type' => 'relation', 'to' => 'authors', 'name' => 'author', 'label' => 'Author', 'validate' => ['required' => true]];
        self::assertNotSame([], Validation::validate('', $single));
        self::assertNotSame([], Validation::validate(' ', $single));

        // A disabled target directory is not looked into: its keys are never checked, so they can't be probed.
        $this->flex->addDirectory($this->directory('hidden', '', "    title: { type: text }\n"));
        $hidden = $this->flex->getDirectory('hidden');
        $enabled = new ReflectionProperty(FlexDirectory::class, 'enabled');
        $enabled->setValue($hidden, false);
        $indexes = new ReflectionProperty(FlexDirectory::class, 'indexes');
        self::assertSame([], Validation::validate('anything', ['type' => 'relation', 'to' => 'hidden', 'name' => 'h', 'label' => 'H']));
        self::assertSame([], $indexes->getValue($hidden));
    }
}
