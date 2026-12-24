<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Framework\Flex\Flex;
use Grav\Framework\Flex\FlexDeletePlan;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\FlexRestrictException;
use Grav\Framework\Flex\Storage\FolderStorage;

/**
 * Folder storage that logs every write and can be told to fail on one key.
 */
class FlexDeletePlanLoggingStorage extends FolderStorage
{
    /** @var string[] */
    public static array $log = [];
    public static ?string $failOn = null;
    /** readRows() calls that read rows from the files. */
    public static int $reads = 0;
    /** getExistingKeys() calls: one per index rebuild. */
    public static int $scans = 0;

    public function readRows(array $rows, ?array &$fetched = null): array
    {
        if (array_filter($rows, static fn($row): bool => null === $row || is_scalar($row))) {
            static::$reads++;
        }

        return parent::readRows($rows, $fetched);
    }

    public function getExistingKeys(): array
    {
        static::$scans++;

        return parent::getExistingKeys();
    }

    /** replaceRows() calls. */
    public static int $replaceCalls = 0;

    public function replaceRows(array $rows): array
    {
        static::$replaceCalls++;
        foreach ($rows as $key => $row) {
            $this->write('update', (string)($row['__META']['storage_key'] ?? $key));
        }

        return parent::replaceRows($rows);
    }

    /** A row whose file write fails, after the rows before it in the same replaceRows() call were written. */
    public static ?string $failWriteOn = null;

    protected function saveRow(string $key, array $row): array
    {
        if (static::$failWriteOn === basename($this->dataFolder) . '/' . $key) {
            throw new RuntimeException("Disk full writing {$key}");
        }

        return parent::saveRow($key, $row);
    }

    public function deleteRows(array $rows): array
    {
        foreach (array_keys($rows) as $key) {
            $this->write('delete', (string)$key);
        }

        return parent::deleteRows($rows);
    }

    private function write(string $action, string $key): void
    {
        $id = basename($this->dataFolder) . '/' . $key;
        if (static::$failOn === $id) {
            throw new RuntimeException("Disk full writing {$id}");
        }
        static::$log[] = "{$action} {$id}";
    }
}

/**
 * Deleting an object applies the `on_delete` rule of every relation pointing at it: `restrict` blocks before anything
 * is written, `nullify` clears the references, `cascade` deletes the children (deepest first, cycles stopped).
 */
class FlexDeletePlanTest extends \PHPUnit\Framework\TestCase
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

        $folder = 'tmp/flex-delete-plan-' . bin2hex(random_bytes(4));
        $this->root = GRAV_ROOT . '/' . $folder;
        mkdir($this->root . '/data', 0775, true);

        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $this->schemes = $property->getValue($locator);
        $property->setValue($locator, ['user-data' => ['' => [$folder . '/data']]] + $this->schemes);
        $locator->clearCache();

        $this->rows('authors', ['tolkien' => ['name' => 'Tolkien'], 'herbert' => ['name' => 'Herbert'], 'ed' => ['name' => 'Ed']]);
        $this->rows('genres', ['fantasy' => ['title' => 'Fantasy'], 'children' => ['title' => 'Children'], 'scifi' => ['title' => 'SF']]);
        $this->rows('books', [
            'hobbit' => ['title' => 'The Hobbit', 'author' => 'tolkien', 'genres' => ['fantasy', 'children']],
            'lotr' => ['title' => 'The Lord of the Rings', 'author' => 'tolkien', 'genres' => ['fantasy'], 'editor' => 'ed'],
            'dune' => ['title' => 'Dune', 'author' => 'herbert', 'genres' => ['scifi']],
        ]);
        $this->rows('reviews', ['h1' => ['title' => 'H1', 'book' => 'hobbit'], 'h2' => ['title' => 'H2', 'book' => 'hobbit'], 'd1' => ['title' => 'D1', 'book' => 'dune']]);
        $this->rows('comments', ['c1' => ['text' => 'C1', 'review' => 'h1'], 'c2' => ['text' => 'C2', 'review' => 'd1']]);
        $this->rows('categories', [
            'a' => ['title' => 'A'], 'b' => ['title' => 'B', 'parent' => 'a'], 'c' => ['title' => 'C', 'parent' => 'b'],
            'x' => ['title' => 'X', 'parent' => 'y'], 'y' => ['title' => 'Y', 'parent' => 'x'], 'z' => ['title' => 'Z', 'parent' => 'z'],
        ]);

        $this->flex = $this->grav['flex'];
        $this->add('authors', "    name: { type: text }\n");
        $this->add('genres', "    title: { type: text }\n");
        $this->add('books', "    title: { type: text }\n    author: { type: relation, to: authors }\n    genres: { type: relation, to: genres, multiple: true, on_delete: nullify }\n    editor: { type: relation, to: authors, on_delete: nullify, inverse: false }\n");
        $this->add('reviews', "    title: { type: text }\n    book: { type: relation, to: books, on_delete: cascade }\n");
        $this->add('comments', "    text: { type: text }\n    review: { type: relation, to: reviews, on_delete: cascade }\n");
        $this->add('categories', "    title: { type: text }\n    parent: { type: relation, to: categories, on_delete: cascade }\n");

        FlexDeletePlanLoggingStorage::$log = [];
        FlexDeletePlanLoggingStorage::$failOn = null;
        FlexDeletePlanLoggingStorage::$failWriteOn = null;
        FlexDeletePlanLoggingStorage::$reads = FlexDeletePlanLoggingStorage::$scans = 0;
    }

    protected function tearDown(): void
    {
        FlexDeletePlanLoggingStorage::$failOn = null;
        FlexDeletePlanLoggingStorage::$failWriteOn = null;
        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $property->setValue($locator, $this->schemes);
        $locator->clearCache();
        TestFolder::delete($this->root);
        parent::tearDown();
    }

    private function rows(string $type, array $rows): void
    {
        foreach ($rows as $key => $row) {
            if (!is_dir($this->root . "/data/{$type}/{$key}")) {
                mkdir($this->root . "/data/{$type}/{$key}", 0775, true);
            }
            file_put_contents($this->root . "/data/{$type}/{$key}/item.json", json_encode($row));
        }
    }

    private function add(string $type, string $fields): void
    {
        $file = $this->root . "/{$type}.yaml";
        file_put_contents($file, "title: " . ucfirst($type) . "\ntype: flex-objects\nlabel: '{{ object.title ?? object.name }}'\nconfig:\n  data:\n    storage:\n      class: FlexDeletePlanLoggingStorage\n      options:\n        folder: 'user-data://{$type}'\nform:\n  fields:\n{$fields}");

        $this->flex->addDirectory(new FlexDirectory($type, $file, [
            'enabled' => true,
            'object' => ['cache' => ['index' => ['enabled' => false], 'object' => ['enabled' => false]]],
        ]));
    }

    private function get(string $type, string $key)
    {
        return $this->flex->getDirectory($type)->getObject($key, 'key');
    }

    private function stored(string $type, string $key): ?array
    {
        $file = $this->root . "/data/{$type}/{$key}/item.json";

        return is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    }

    private function snapshot(): array
    {
        $list = [];
        foreach (glob($this->root . '/data/*/*/item.json') as $file) {
            $list[$file] = file_get_contents($file);
        }

        return $list;
    }

    public function testRestrictBlocksBeforeAnythingIsWritten(): void
    {
        $before = $this->snapshot();
        $tolkien = $this->get('authors', 'tolkien');

        $plan = FlexDeletePlan::create($tolkien);
        self::assertTrue($plan->isBlocked());
        $blockers = $plan->getBlockers();
        self::assertCount(1, $blockers);
        self::assertInstanceOf(FlexRelation::class, $blockers[0]['relation']);
        self::assertSame('author', $blockers[0]['relation']->name);
        self::assertSame(['hobbit', 'lotr'], $blockers[0]['keys']);
        self::assertSame(2, $blockers[0]['count']);

        try {
            $tolkien->delete();
            self::fail('Expected the delete to be blocked.');
        } catch (FlexRestrictException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame(FlexRestrictException::RESTRICTED, $e->getReason());
            self::assertSame(['hobbit', 'lotr'], $e->getBlockers()[0]['keys']);
            self::assertSame("Tolkien can't be deleted while other items point to it.", $e->getMessage());
        }

        self::assertSame([], FlexDeletePlanLoggingStorage::$log);
        self::assertSame($before, $this->snapshot());
    }

    public function testNullifyRemovesTheKeyOrClearsTheField(): void
    {
        $plan = FlexDeletePlan::create($this->get('genres', 'fantasy'));
        self::assertFalse($plan->isBlocked());
        self::assertSame(2, $plan->getWriteCount());
        self::assertSame(['hobbit', 'lotr'], $plan->getNullified()[0]['keys']);

        $this->get('genres', 'fantasy')->delete();

        self::assertNull($this->stored('genres', 'fantasy'));
        self::assertSame(['children'], $this->stored('books', 'hobbit')['genres']);
        // The last key removed: the field is cleared.
        self::assertArrayNotHasKey('genres', $this->stored('books', 'lotr'));
        self::assertSame('The Lord of the Rings', $this->stored('books', 'lotr')['title']);
        self::assertSame(['update books/hobbit', 'update books/lotr', 'delete genres/fantasy'], FlexDeletePlanLoggingStorage::$log);

        // A single relation is cleared; a hidden relation (`inverse: false`) still applies its rule.
        $this->get('authors', 'ed')->delete();
        self::assertNull($this->stored('authors', 'ed'));
        self::assertArrayNotHasKey('editor', $this->stored('books', 'lotr'));
        self::assertSame('tolkien', $this->stored('books', 'lotr')['author']);
    }

    public function testNullifiedObjectsAreSavedInOneWritePerDirectoryWithTheirSaveEvents(): void
    {
        $this->rows('lists', ['l1' => ['title' => 'L1', 'genres' => ['fantasy']], 'l2' => ['title' => 'L2', 'genres' => ['fantasy', 'scifi']]]);
        $this->add('lists', "    title: { type: text }\n    genres: { type: relation, to: genres, multiple: true, on_delete: nullify }\n");
        $events = [];
        $listener = static function ($event, string $name) use (&$events): void {
            $events[] = $name . ' ' . $event['object']->getFlexType() . '/' . $event['object']->getKey();
        };
        $dispatcher = $this->grav['events'];
        $dispatcher->addListener('onFlexObjectBeforeSave', $listener);
        $dispatcher->addListener('onFlexObjectAfterSave', $listener);
        FlexDeletePlanLoggingStorage::$replaceCalls = 0;
        FlexDeletePlanLoggingStorage::$scans = 0;

        try {
            $this->get('genres', 'fantasy')->delete();
        } finally {
            $dispatcher->removeListener('onFlexObjectBeforeSave', $listener);
            $dispatcher->removeListener('onFlexObjectAfterSave', $listener);
        }

        // Books and lists: one write each, every object still fires both save events.
        self::assertSame(2, FlexDeletePlanLoggingStorage::$replaceCalls);
        sort($events);
        self::assertSame([
            'onFlexObjectAfterSave books/hobbit', 'onFlexObjectAfterSave books/lotr', 'onFlexObjectAfterSave lists/l1', 'onFlexObjectAfterSave lists/l2',
            'onFlexObjectBeforeSave books/hobbit', 'onFlexObjectBeforeSave books/lotr', 'onFlexObjectBeforeSave lists/l1', 'onFlexObjectBeforeSave lists/l2',
        ], $events);
        self::assertSame(['children'], $this->stored('books', 'hobbit')['genres']);
        self::assertSame(['scifi'], $this->stored('lists', 'l2')['genres']);
        self::assertArrayNotHasKey('genres', $this->stored('lists', 'l1'));

        // The objects and the index know what was written.
        $hobbit = $this->get('books', 'hobbit');
        self::assertSame(['children'], $hobbit->getProperty('genres'));
        self::assertSame(['l2'], $this->flex->getDirectory('lists')->getIndex()->filterBy(['genres' => 'scifi'])->getKeys());
    }

    public function testSaveObjectsSavesNewObjectsAndOtherDirectoriesOneByOne(): void
    {
        $books = $this->flex->getDirectory('books');
        $hobbit = $this->get('books', 'hobbit');
        $hobbit->setNestedProperty('title', 'There and Back Again');
        $new = $books->createObject(['title' => 'Emma'], 'emma');
        $review = $this->get('reviews', 'h1');
        $review->setNestedProperty('title', 'Changed');
        FlexDeletePlanLoggingStorage::$replaceCalls = 0;

        $books->saveObjects([$hobbit, $new, $review]);

        // The stored book in one write, the new book and the review with their own save().
        self::assertSame(3, FlexDeletePlanLoggingStorage::$replaceCalls);
        self::assertSame('There and Back Again', $this->stored('books', 'hobbit')['title']);
        self::assertSame('Changed', $this->stored('reviews', 'h1')['title']);
        self::assertNotSame('', $new->getStorageKey());
        self::assertSame('Emma', $this->stored('books', $new->getStorageKey())['title']);
    }

    public function testSaveObjectsRebuildsTheIndexWhenAWriteFailsPartWay(): void
    {
        $books = $this->flex->getDirectory('books');
        self::assertSame(['dune'], $books->getIndex()->filterBy(['author' => 'herbert'])->getKeys());
        $hobbit = $this->get('books', 'hobbit');
        $hobbit->setNestedProperty('author', 'herbert');
        $lotr = $this->get('books', 'lotr');
        $lotr->setNestedProperty('author', 'herbert');
        $dune = $this->get('books', 'dune');
        $dune->setNestedProperty('author', 'tolkien');
        FlexDeletePlanLoggingStorage::$failWriteOn = 'books/lotr';

        try {
            $books->saveObjects([$hobbit, $lotr, $dune]);
            self::fail('The write of lotr fails');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Disk full', $e->getMessage());
        }

        // hobbit was written before the failure, and the index says so.
        self::assertSame('herbert', $this->stored('books', 'hobbit')['author']);
        self::assertSame('tolkien', $this->stored('books', 'lotr')['author']);
        self::assertEqualsCanonicalizing(['dune', 'hobbit'], $books->getIndex()->filterBy(['author' => 'herbert'])->getKeys());
        self::assertSame('herbert', $this->get('books', 'hobbit')->getProperty('author'));
    }

    public function testCascadeDeletesDeepestFirst(): void
    {
        $plan = FlexDeletePlan::create($this->get('books', 'hobbit'));
        self::assertSame(3, $plan->getWriteCount());
        $cascaded = [];
        foreach ($plan->getCascaded() as $group) {
            $cascaded[$group['relation']->sourceType] = $group['keys'];
        }
        self::assertSame(['reviews' => ['h1', 'h2'], 'comments' => ['c1']], $cascaded);

        $this->get('books', 'hobbit')->delete();

        self::assertSame('delete comments/c1', FlexDeletePlanLoggingStorage::$log[0]);
        self::assertSame('delete books/hobbit', end(FlexDeletePlanLoggingStorage::$log));
        self::assertEqualsCanonicalizing(['delete comments/c1', 'delete reviews/h1', 'delete reviews/h2', 'delete books/hobbit'], FlexDeletePlanLoggingStorage::$log);
        self::assertNull($this->stored('reviews', 'h1'));
        self::assertNotNull($this->stored('reviews', 'd1'));
        self::assertNotNull($this->stored('comments', 'c2'));
    }

    public function testARestrictAnywhereInTheCascadeBlocksTheWholeDelete(): void
    {
        $this->rows('quotes', ['q1' => ['text' => 'Q1', 'comment' => 'c1']]);
        $this->add('quotes', "    text: { type: text }\n    comment: { type: relation, to: comments }\n");
        $before = $this->snapshot();

        try {
            $this->get('books', 'hobbit')->delete();
            self::fail('Expected the delete to be blocked by the quote of a comment of a review.');
        } catch (FlexRestrictException $e) {
            self::assertSame('quotes', $e->getBlockers()[0]['relation']->sourceType);
            self::assertSame(['q1'], $e->getBlockers()[0]['keys']);
        }

        self::assertSame([], FlexDeletePlanLoggingStorage::$log);
        self::assertSame($before, $this->snapshot());
    }

    public function testCyclesAndSelfRelationsStop(): void
    {
        // A tree: deleting the root deletes its descendants.
        $this->get('categories', 'a')->delete();
        self::assertNull($this->stored('categories', 'a'));
        self::assertNull($this->stored('categories', 'b'));
        self::assertNull($this->stored('categories', 'c'));
        self::assertSame(['delete categories/c', 'delete categories/b', 'delete categories/a'], FlexDeletePlanLoggingStorage::$log);

        // Two objects pointing at each other, and an object pointing at itself.
        FlexDeletePlanLoggingStorage::$log = [];
        $this->get('categories', 'x')->delete();
        self::assertNull($this->stored('categories', 'x'));
        self::assertNull($this->stored('categories', 'y'));
        self::assertSame(['delete categories/y', 'delete categories/x'], FlexDeletePlanLoggingStorage::$log);

        $this->get('categories', 'z')->delete();
        self::assertNull($this->stored('categories', 'z'));
    }

    public function testMoreThanFiveHundredWritesIsRefused(): void
    {
        $rows = [];
        for ($i = 0; $i <= FlexDeletePlan::MAX_WRITES; $i++) {
            $rows["bulk{$i}"] = ['title' => "Bulk {$i}", 'book' => 'dune'];
        }
        $this->rows('reviews', $rows);
        $before = $this->snapshot();

        $plan = FlexDeletePlan::create($this->get('books', 'dune'));
        self::assertTrue($plan->isTooLarge());

        try {
            $this->get('books', 'dune')->delete();
            self::fail('Expected the delete to be refused as too large.');
        } catch (FlexRestrictException $e) {
            self::assertSame(FlexRestrictException::TOO_LARGE, $e->getReason());
            self::assertGreaterThan(FlexDeletePlan::MAX_WRITES, $e->getWrites());
            self::assertSame([], $e->getBlockers());
        }
        self::assertSame([], FlexDeletePlanLoggingStorage::$log);
        self::assertSame($before, $this->snapshot());

        // Exactly 500 other writes is fine: 498 bulk reviews, review d1 and its comment c2.
        foreach (['bulk0', 'bulk1', 'bulk2'] as $key) {
            unlink($this->root . "/data/reviews/{$key}/item.json");
            rmdir($this->root . "/data/reviews/{$key}");
        }
        $this->flex->getDirectory('reviews')->clearCache();
        $plan = FlexDeletePlan::create($this->get('books', 'dune'));
        self::assertSame(FlexDeletePlan::MAX_WRITES, $plan->getWriteCount());
        self::assertFalse($plan->isTooLarge());
    }

    public function testAFailingStepStopsAndLeavesTheTargetInPlace(): void
    {
        FlexDeletePlanLoggingStorage::$failOn = 'books/lotr';

        try {
            $this->get('genres', 'fantasy')->delete();
            self::fail('Expected the failing update to stop the delete.');
        } catch (FlexRestrictException $e) {
            self::fail('A failing step is not a restriction.');
        } catch (RuntimeException $e) {
            // The books are saved in one write, which is the step that failed.
            self::assertStringContainsString('stopped at "update books/hobbit, books/lotr"', $e->getMessage());
            self::assertStringContainsString('Done before it: nothing', $e->getMessage());
            self::assertStringContainsString('Disk full writing books/lotr', $e->getMessage());
        }

        // The target is still there, and deleting it again finishes the job.
        self::assertSame(['fantasy'], $this->stored('books', 'lotr')['genres']);
        self::assertNotNull($this->stored('genres', 'fantasy'));

        FlexDeletePlanLoggingStorage::$failOn = null;
        FlexDeletePlanLoggingStorage::$log = [];
        $this->flex->getDirectory('books')->clearCache();
        $this->get('genres', 'fantasy')->delete();
        self::assertSame(['update books/hobbit', 'update books/lotr', 'delete genres/fantasy'], FlexDeletePlanLoggingStorage::$log);
        self::assertSame(['children'], $this->stored('books', 'hobbit')['genres']);
        self::assertNull($this->stored('genres', 'fantasy'));
    }

    public function testObjectsWithoutRelationsDeleteAsBefore(): void
    {
        $this->get('reviews', 'd1');
        $plan = FlexDeletePlan::create($this->get('comments', 'c2'));
        self::assertSame(0, $plan->getWriteCount());
        self::assertSame([], $plan->getBlockers());

        $this->get('comments', 'c2')->delete();
        self::assertSame(['delete comments/c2'], FlexDeletePlanLoggingStorage::$log);
    }

    public function testARestrictTargetHeldAsACommaListOrNumberCantBeDeleted(): void
    {
        $this->rows('authors', ['7' => ['name' => 'Seven']]);
        $this->rows('books', ['numbered' => ['title' => 'Numbered', 'author' => 7]]);
        $this->rows('lists', [
            'l1' => ['title' => 'L1', 'genres' => 'scifi, children'],
            'l2' => ['title' => 'L2', 'genres' => ['3' => 'fantasy']],
        ]);
        $this->add('lists', "    title: { type: text }\n    genres: { type: relation, to: genres, multiple: true }\n");
        $before = $this->snapshot();

        foreach ([['genres', 'children', 'lists', ['l1']], ['genres', 'fantasy', 'lists', ['l2']], ['authors', '7', 'books', ['numbered']]] as [$type, $key, $source, $keys]) {
            try {
                $this->get($type, $key)->delete();
                self::fail("Expected {$type}/{$key} to be blocked.");
            } catch (FlexRestrictException $e) {
                self::assertSame($source, $e->getBlockers()[0]['relation']->sourceType);
                self::assertSame($keys, $e->getBlockers()[0]['keys']);
            }
        }

        self::assertSame([], FlexDeletePlanLoggingStorage::$log);
        self::assertSame($before, $this->snapshot());
    }

    public function testNullifyLeavesAValueChangedSinceThePlanWasMade(): void
    {
        $plan = FlexDeletePlan::create($this->get('authors', 'ed'));
        self::assertSame(['lotr'], $plan->getNullified()[0]['keys']);

        // The editor changes before the plan runs.
        $lotr = $this->get('books', 'lotr');
        $lotr->setNestedProperty('editor', 'herbert');
        $lotr->save();
        FlexDeletePlanLoggingStorage::$log = [];

        $plan->execute();
        self::assertSame('herbert', $this->stored('books', 'lotr')['editor']);
        self::assertSame([], FlexDeletePlanLoggingStorage::$log);
    }

    public function testEveryObjectIsDeletedAfterTheObjectsPointingAtIt(): void
    {
        // A diamond: branches and leaves cascade from a tree, leaves cascade from (or are restricted by) a branch.
        $this->rows('trees', ['t1' => ['title' => 'T1']]);
        $this->rows('branches', ['b1' => ['title' => 'B1', 'tree' => 't1']]);
        $this->rows('leaves', ['l1' => ['title' => 'L1', 'tree' => 't1', 'branch' => 'b1']]);
        $this->rows('buds', ['u1' => ['title' => 'U1', 'tree' => 't1', 'branch' => 'b1']]);
        $this->add('trees', "    title: { type: text }\n");
        $this->add('branches', "    title: { type: text }\n    tree: { type: relation, to: trees, on_delete: cascade }\n");
        $this->add('leaves', "    title: { type: text }\n    tree: { type: relation, to: trees, on_delete: cascade }\n    branch: { type: relation, to: branches, on_delete: cascade, inverse: leaves_of }\n");
        $this->add('buds', "    title: { type: text }\n    tree: { type: relation, to: trees, on_delete: cascade }\n    branch: { type: relation, to: branches, inverse: buds_of }\n");

        $this->get('trees', 't1')->delete();

        $log = FlexDeletePlanLoggingStorage::$log;
        self::assertCount(4, $log);
        self::assertSame('delete trees/t1', end($log));
        self::assertLessThan(array_search('delete branches/b1', $log, true), array_search('delete leaves/l1', $log, true));
        self::assertLessThan(array_search('delete branches/b1', $log, true), array_search('delete buds/u1', $log, true));
    }

    public function testABlockIsReportedEvenWhenThePlanIsTooLarge(): void
    {
        $rows = [];
        for ($i = 0; $i <= FlexDeletePlan::MAX_WRITES; $i++) {
            $rows["bulk{$i}"] = ['title' => "Bulk {$i}", 'book' => 'dune'];
        }
        $this->rows('reviews', $rows);
        $this->rows('shelves', ['s1' => ['title' => 'S1', 'book' => 'dune']]);
        $this->add('shelves', "    title: { type: text }\n    book: { type: relation, to: books }\n");

        $plan = FlexDeletePlan::create($this->get('books', 'dune'));
        self::assertTrue($plan->isTooLarge());
        self::assertTrue($plan->isBlocked());
        try {
            $plan->check();
            self::fail('Expected the delete to be blocked.');
        } catch (FlexRestrictException $e) {
            self::assertSame(FlexRestrictException::RESTRICTED, $e->getReason());
            self::assertSame(['s1'], $e->getBlockers()[0]['keys']);
        }
    }

    public function testPlanningStopsCollectingPastTheLimit(): void
    {
        $rows = [];
        for ($i = 0; $i < FlexDeletePlan::MAX_WRITES + 100; $i++) {
            $rows["many{$i}"] = ['title' => "Many {$i}", 'genres' => ['scifi']];
        }
        $this->rows('books', $rows);

        $plan = FlexDeletePlan::create($this->get('genres', 'scifi'));
        self::assertTrue($plan->isTooLarge());
        self::assertFalse($plan->isBlocked());
        self::assertSame(FlexDeletePlan::MAX_WRITES + 1, $plan->getWriteCount());
        self::assertSame(FlexDeletePlan::MAX_WRITES + 1, $plan->getNullified()[0]['count']);
    }

    public function testAHundredWritesReadEachDirectoryOnceAndRebuildItsIndexOnce(): void
    {
        $books = $reviews = [];
        for ($i = 0; $i < 100; $i++) {
            $books["many{$i}"] = ['title' => "Many {$i}", 'author' => 'herbert', 'genres' => ['scifi', 'fantasy']];
            $reviews["r{$i}"] = ['title' => "R{$i}", 'book' => 'dune'];
        }
        $this->rows('books', $books);
        $this->rows('reviews', $reviews);

        // 101 updates (dune and the 100 books).
        $plan = FlexDeletePlan::create($this->get('genres', 'scifi'));
        self::assertSame(101, $plan->getWriteCount());
        FlexDeletePlanLoggingStorage::$reads = FlexDeletePlanLoggingStorage::$scans = 0;
        $this->get('genres', 'scifi')->delete();
        self::assertCount(102, FlexDeletePlanLoggingStorage::$log);
        self::assertSame(['fantasy'], $this->stored('books', 'many7')['genres']);
        // One batch of objects; one rebuild of the books index (reading the rows saved in this second again, in
        // chunks of 100) and one of the genres index after the genre itself is deleted.
        $counts = sprintf('%d reads, %d index rebuilds', FlexDeletePlanLoggingStorage::$reads, FlexDeletePlanLoggingStorage::$scans);
        self::assertLessThanOrEqual(4, FlexDeletePlanLoggingStorage::$reads, $counts);
        self::assertLessThanOrEqual(2, FlexDeletePlanLoggingStorage::$scans, $counts);

        // 102 deletes (100 reviews, d1 and its comment c2).
        FlexDeletePlanLoggingStorage::$log = [];
        $plan = FlexDeletePlan::create($this->get('books', 'dune'));
        self::assertSame(102, $plan->getWriteCount());
        FlexDeletePlanLoggingStorage::$reads = FlexDeletePlanLoggingStorage::$scans = 0;
        $this->get('books', 'dune')->delete();
        self::assertCount(103, FlexDeletePlanLoggingStorage::$log);
        self::assertNull($this->stored('reviews', 'r50'));
        // One batch per directory (reviews, comments); one rebuild of each of them and of the books index.
        $counts = sprintf('%d reads, %d index rebuilds', FlexDeletePlanLoggingStorage::$reads, FlexDeletePlanLoggingStorage::$scans);
        self::assertLessThanOrEqual(6, FlexDeletePlanLoggingStorage::$reads, $counts);
        self::assertLessThanOrEqual(3, FlexDeletePlanLoggingStorage::$scans, $counts);

        // The indexes are current afterwards.
        self::assertSame([], $this->flex->getDirectory('reviews')->getIndex()->filterBy(['book' => 'dune'])->getKeys());
        self::assertSame([], $this->flex->getDirectory('books')->getIndex()->filterBy(['genres' => 'scifi'])->getKeys());
    }

    public function testOnAFrontendRequestInAnotherLanguageThePlanWritesTheBaseObjects(): void
    {
        $config = $this->grav['config'];
        $language = $this->grav['language'];
        $state = [$config->get('system.languages'), $language->getLanguages(), $language->getActive()];
        $config->set('system.languages.supported', ['en', 'fr']);
        $config->set('system.languages.default_lang', 'en');
        $language->setLanguages(['en', 'fr']);
        try {
            // Books and reviews translate their titles; the request shows French.
            $this->rows('books', ['hobbit' => ['title' => 'The Hobbit', 'author' => 'tolkien', 'genres' => ['fantasy', 'children'], '_translations' => ['fr' => ['title' => 'Le Hobbit']]]]);
            $this->add('books', "    title: { type: text, translate: true }\n    author: { type: relation, to: authors }\n    genres: { type: relation, to: genres, multiple: true, on_delete: nullify }\n    editor: { type: relation, to: authors, on_delete: nullify, inverse: false }\n");
            $this->add('reviews', "    title: { type: text, translate: true }\n    book: { type: relation, to: books, on_delete: cascade }\n");
            $language->setActive('fr');
            self::assertTrue($this->get('books', 'hobbit')->isTranslation());

            // nullify: the relation change is written to the base, and the French title stays.
            $this->get('genres', 'fantasy')->delete();
            self::assertSame(['children'], $this->stored('books', 'hobbit')['genres']);
            self::assertArrayNotHasKey('genres', $this->stored('books', 'lotr'));
            self::assertSame(['fr' => ['title' => 'Le Hobbit']], $this->stored('books', 'hobbit')['_translations']);
            self::assertSame('The Hobbit', $this->stored('books', 'hobbit')['title']);

            // cascade: the reviews are deleted (their base objects).
            $this->get('books', 'hobbit')->getTranslationBase()->delete();
            self::assertNull($this->stored('books', 'hobbit'));
            self::assertNull($this->stored('reviews', 'h1'));
            self::assertNull($this->stored('comments', 'c1'));
        } finally {
            $config->set('system.languages', $state[0]);
            $language->setLanguages($state[1]);
            $property = new ReflectionProperty(get_class($language), 'active');
            $property->setValue($language, $state[2]);
        }
    }
}
