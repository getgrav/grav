<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\User\DataUser\User as DataUser;
use Grav\Framework\Flex\FlexDirectory;

/**
 * The key of a new page only tells where the page was meant to go. The submitted
 * data names the parent and the folder the page is saved to, so it is that parent
 * which has to allow the page to be created, and the folder cannot belong to
 * another page.
 */
class PageCreateParentAclTest extends \PHPUnit\Framework\TestCase
{
    private const OPEN = "permissions:\n  groups:\n    defaults: crudl\n";
    private const DENY = "permissions:\n  groups:\n    defaults: rl-cud\n";

    /** @var string */
    protected $folder;
    /** @var mixed */
    protected $user;

    protected function setUp(): void
    {
        parent::setUp();

        $grav = Fixtures::get('grav');
        /** @var Grav $grav */
        $grav = $grav();

        $this->folder = 'tmp/page-create-parent-' . uniqid('', false);
        $this->user = $grav['user'] ?? null;

        $this->login(['site' => ['login' => true]]);
    }

    protected function tearDown(): void
    {
        $grav = Grav::instance();
        unset($grav['user']);
        $grav['user'] = $this->user;

        TestFolder::delete($this->folder);
        parent::tearDown();
    }

    private function login(array $access): void
    {
        $user = new DataUser(['username' => 'editor', 'state' => 'enabled', 'access' => $access]);
        $user->set('authenticated', true);
        $user->set('authorized', true);

        $grav = Grav::instance();
        unset($grav['user']);
        $grav['user'] = $user;
    }

    /**
     * @param array<string,string> $pages Frontmatter of every page, by its folder.
     */
    private function directory(array $pages): FlexDirectory
    {
        foreach ($pages as $folder => $frontmatter) {
            $path = GRAV_ROOT . "/{$this->folder}/{$folder}";
            mkdir($path, 0777, true);
            file_put_contents("{$path}/default.md", "---\ntitle: Page\n{$frontmatter}---\n");
        }

        return new FlexDirectory('pages', 'blueprints://flex/pages.yaml', [
            'enabled' => true,
            'data' => ['storage' => ['options' => ['folder' => $this->folder, 'indexed' => false]]],
            'object' => ['cache' => ['index' => ['enabled' => false], 'object' => ['enabled' => false], 'render' => ['enabled' => false]]],
        ]);
    }

    private function assertForbidden(callable $callable): void
    {
        try {
            $callable();
            self::fail('The page passed the check');
        } catch (\RuntimeException $e) {
            self::assertSame(403, $e->getCode());
        }
    }

    public function testNewPageIsAllowedByTheParentInTheData(): void
    {
        $directory = $this->directory(['handbook' => self::OPEN, '01.guide' => self::OPEN, 'board' => self::DENY]);

        foreach (['/handbook' => 'handbook', '/guide' => '01.guide'] as $route => $folder) {
            $page = $directory->createObject([], 'handbook/new-page');
            $page->update(['route' => $route, 'folder' => 'holidays', 'name' => 'default', 'content' => 'Text']);
            $page->check();
            $page->save();

            self::assertDirectoryExists(GRAV_ROOT . "/{$this->folder}/{$folder}/holidays");
        }
    }

    public function testNewPageIsRefusedByTheParentInTheData(): void
    {
        $directory = $this->directory(['handbook' => self::OPEN, 'board' => self::DENY]);

        // The route in the data names the parent.
        $page = $directory->createObject([], 'handbook/new-page');
        $page->update(['route' => '/board', 'folder' => 'planted', 'name' => 'default']);
        $this->assertForbidden(static function () use ($page) { $page->check(); });

        // So does a parent key given directly.
        $page = $directory->createObject([], 'handbook/new-page');
        $page->update(['parent_key' => 'board', 'folder' => 'planted']);
        $this->assertForbidden(static function () use ($page) { $page->check(); });

        // A parent which does not exist cannot allow anything.
        $page = $directory->createObject([], 'handbook/new-page');
        $page->update(['route' => '/missing', 'folder' => 'planted', 'name' => 'default']);
        $this->assertForbidden(static function () use ($page) { $page->check(); });
    }

    /**
     * Languages of the test site are en (default), fr and vi: the parent can keep the default language in
     * `default.en.md` instead of `default.md`.
     *
     * @dataProvider providerParentFiles
     */
    public function testNewPageIsRefusedByTheParentWhicheverFileHasItsRules(string $file): void
    {
        $this->login(['site' => ['login' => true], 'admin' => ['pages' => ['create' => true]]]);
        $directory = $this->directory(['handbook' => '', 'board' => self::DENY]);
        rename(GRAV_ROOT . "/{$this->folder}/board/default.md", GRAV_ROOT . "/{$this->folder}/board/{$file}");

        // The parent implied by the key.
        self::assertTrue($directory->createObject([], 'handbook/new-page')->isAuthorized('create'));
        self::assertFalse($directory->createObject([], 'board/new-page')->isAuthorized('create'));

        // The parent in the data.
        $page = $directory->createObject([], 'handbook/new-page');
        $page->update(['route' => '/board', 'folder' => 'planted', 'name' => 'default']);
        $this->assertForbidden(static function () use ($page) { $page->check(); });
    }

    public static function providerParentFiles(): array
    {
        return [
            'without language' => ['default.md'],
            'with language' => ['default.en.md'],
        ];
    }

    public function testNewTopLevelPageIsLeftToUserPermissions(): void
    {
        $directory = $this->directory(['handbook' => self::OPEN]);

        $page = $directory->createObject([], 'handbook/new-page');
        $page->update(['route' => '/', 'folder' => 'planted', 'name' => 'default', 'content' => 'Text']);
        $this->assertForbidden(static function () use ($page) { $page->check(); });

        $this->login(['site' => ['login' => true], 'admin' => ['pages' => ['create' => true]]]);

        $page->check();
        $page->save();

        self::assertDirectoryExists(GRAV_ROOT . "/{$this->folder}/planted");
    }

    public function testRootFlagInTheDataDoesNotSkipTheParent(): void
    {
        $directory = $this->directory(['handbook' => self::OPEN]);

        // The pages root always exists and has no parent to ask. A new page cannot claim to be it.
        $page = $directory->createObject([], 'handbook/new-page');
        $page->update(['route' => '/', 'folder' => 'planted', 'name' => 'default', 'content' => 'Text', 'root' => true]);

        self::assertFalse($page->root());
        self::assertFalse($page->exists());
        $this->assertForbidden(static function () use ($page) { $page->check(); });
        self::assertDirectoryDoesNotExist(GRAV_ROOT . "/{$this->folder}/planted");

        // The root itself keeps the flag, whatever the data says.
        $root = $directory->getIndex()->getRoot();
        $root->update(['root' => false]);

        self::assertTrue($root->root());
        self::assertTrue($root->exists());
    }

    public function testMovedPageIsRefusedByTheNewParent(): void
    {
        $directory = $this->directory(['handbook' => self::OPEN, 'handbook/mine' => '', 'team' => self::OPEN, 'board' => self::DENY]);

        $page = $directory->getObject('handbook/mine');
        $page->update(['route' => '/board', 'folder' => 'mine', 'name' => 'default']);
        $this->assertForbidden(static function () use ($page) { $page->check(); });

        $page = $directory->getObject('handbook/mine');
        $page->update(['route' => '/team', 'folder' => 'mine', 'name' => 'default']);
        $page->check();
        $page->save();

        self::assertFileExists(GRAV_ROOT . "/{$this->folder}/team/mine/default.md");
    }

    public function testMovedPageStaysUnderAnInheritedDeleteDeny(): void
    {
        $keep = "permissions:\n  groups:\n    defaults: crul-d\n";
        $directory = $this->directory([
            'team' => $keep, 'team/contract' => '', 'team/archive' => '', 'team/own' => $keep,
            'open' => self::OPEN, 'open/pinned' => "permissions:\n  groups:\n    defaults: -d\n", 'board' => $keep,
        ]);
        self::assertFalse($directory->getObject('team/contract')->isAuthorized('delete'));

        // Outside of the section the page would no longer inherit the rule.
        $page = $directory->getObject('team/contract');
        $page->update(['route' => '/open', 'folder' => 'contract', 'name' => 'default']);
        $this->assertForbidden(static function () use ($page) { $page->check(); });

        // Inside of it, or under a parent with the same rule, nothing changes. A rule of the page itself moves along.
        foreach (['team/contract' => '/team/archive', 'team/own' => '/board', 'open/pinned' => '/'] as $key => $route) {
            $this->login(['site' => ['login' => true], 'admin' => ['pages' => ['create' => true]]]);
            $page = $directory->getObject($key);
            $page->update(['route' => $route, 'folder' => basename($key), 'name' => 'default']);
            $page->check();
            $page->save();

            self::assertFileExists(GRAV_ROOT . "/{$this->folder}/" . ltrim("{$route}/", '/') . basename($key) . '/default.md');
        }
    }

    public function testDeleteDenyForAuthorsIsAboutThePageThatMoves(): void
    {
        $directory = $this->directory([
            'team' => "permissions:\n  groups:\n    defaults: crul\n    authors: -d\n",
            'team/contract' => "permissions:\n  authors: [editor]\n", 'open' => self::OPEN,
        ]);
        $page = $directory->getObject('team/contract');
        $page->update(['route' => '/open', 'folder' => 'contract', 'name' => 'default']);
        $this->assertForbidden(static function () use ($page) { $page->check(); });
    }

    public function testNewPageCannotReplaceAnotherPage(): void
    {
        $directory = $this->directory(['handbook' => self::OPEN, 'handbook/policy' => self::DENY]);
        $file = GRAV_ROOT . "/{$this->folder}/handbook/policy/default.md";
        $content = file_get_contents($file);

        $page = $directory->createObject([], 'handbook/new-page');
        $page->update(['route' => '/handbook', 'folder' => 'policy', 'name' => 'default', 'content' => 'Replaced']);

        try {
            $page->save();
            self::fail('The page was saved');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
        }

        // Another template would be another page file in the same folder.
        try {
            $directory->getStorage()->createRows([['parent_key' => 'handbook', 'folder' => 'policy', 'template' => 'other', 'markdown' => 'Replaced']]);
            self::fail('The page was saved');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
        }

        self::assertSame($content, file_get_contents($file));
        self::assertSame(['default.md'], array_values(array_diff(scandir(dirname($file)), ['.', '..'])));
    }

    /**
     * The order prefix of a folder is not a part of the route: a page in `rules` would be served and listed instead
     * of the one in `01.rules`.
     */
    public function testNewPageCannotTakeTheRouteOfAnotherPage(): void
    {
        $directory = $this->directory(['handbook' => self::OPEN, 'handbook/01.rules' => self::DENY]);

        foreach (['rules', 'Rules'] as $folder) {
            $page = $directory->createObject([], 'handbook/new-page');
            $page->update(['route' => '/handbook', 'folder' => $folder, 'name' => 'default', 'content' => 'Replaced']);
            $page->check();

            try {
                $page->save();
                self::fail('The page was saved');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('already taken', $e->getMessage());
            }
        }

        // Another order is another folder with the same route.
        try {
            $directory->getStorage()->createRows([['parent_key' => 'handbook', 'order' => 2, 'folder' => 'rules', 'template' => 'default', 'markdown' => 'Replaced']]);
            self::fail('The page was saved');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('already taken', $e->getMessage());
        }

        self::assertSame(['01.rules', 'default.md'], array_values(array_diff(scandir(GRAV_ROOT . "/{$this->folder}/handbook"), ['.', '..'])));
    }

    public function testNewPageCanBeCreatedInAFolderWithoutAPage(): void
    {
        $directory = $this->directory(['handbook' => self::OPEN, 'handbook/archive/2024' => self::OPEN]);
        $media = GRAV_ROOT . "/{$this->folder}/handbook/photos";
        mkdir($media);
        touch("{$media}/photo.jpg");

        foreach (['archive', 'photos'] as $folder) {
            $page = $directory->createObject([], 'handbook/new-page');
            $page->update(['route' => '/handbook', 'folder' => $folder, 'name' => 'default', 'content' => 'Text']);
            $page->check();
            $page->save();

            self::assertNotEmpty(glob(GRAV_ROOT . "/{$this->folder}/handbook/{$folder}/default*.md"));
        }

        self::assertFileExists("{$media}/photo.jpg");
        self::assertFileExists(GRAV_ROOT . "/{$this->folder}/handbook/archive/2024/default.md");
    }
}
