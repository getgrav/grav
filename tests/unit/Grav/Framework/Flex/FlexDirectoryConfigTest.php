<?php

use Codeception\Util\Fixtures;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Grav;
use Grav\Framework\File\Formatter\YamlFormatter;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;

/**
 * The short-form blueprint normaliser: derived defaults fill only what a blueprint leaves out.
 */
class FlexDirectoryConfigTest extends \PHPUnit\Framework\TestCase
{
    /** @var string|null */
    protected $root;

    protected function tearDown(): void
    {
        if ($this->root) {
            Folder::delete(GRAV_ROOT . '/' . $this->root);
        }

        parent::tearDown();
    }

    private function shortForm(): array
    {
        return [
            'title' => 'Books',
            'icon' => 'book',
            'label' => '{{ object.title }}',
            'form' => [
                'fields' => [
                    'published' => ['type' => 'toggle', 'list' => true],
                    'title' => ['type' => 'text', 'list' => 'link', 'search' => true],
                    'author' => ['type' => 'text', 'list' => ['width' => 20, 'label' => 'By'], 'search' => true],
                    'year' => ['type' => 'number', 'index' => true],
                    'notes' => ['type' => 'textarea', 'filter' => false],
                ],
            ],
        ];
    }

    public function testShortFormDerivesTheFullConfig(): void
    {
        $config = FlexDirectoryConfig::normalize('books', $this->shortForm());

        self::assertSame('user-data://flex-objects/books.json', $config['data']['storage']);
        self::assertSame(['title', 'author'], $config['data']['search']['fields']);
        self::assertSame([
            'published' => null,
            'title' => ['link' => 'edit'],
            'author' => ['width' => 20, 'field' => ['type' => 'text', 'label' => 'By']],
        ], $config['admin']['list']['fields']);
        self::assertSame('title', $config['admin']['list']['title']);
        self::assertSame('{{ object.title }}', $config['admin']['edit']['title']['template']);
        self::assertSame([
            'route' => '/books',
            'title' => 'Books',
            'icon' => 'fa-book',
            'authorize' => ['flex.books.list', 'admin.super'],
            'priority' => 0,
        ], $config['admin']['menu']['list']);
        self::assertSame('/books', $config['admin']['router']['path']);
        self::assertSame('default', $config['admin']['template']);
        self::assertSame(['flex.books' => ['type' => 'crudpl', 'label' => 'Books']], $config['admin']['permissions']);
        self::assertArrayNotHasKey('export', $config['admin']);
    }

    public function testFullFormIsLeftAsWritten(): void
    {
        $full = [
            'title' => 'Contacts',
            'config' => [
                'admin' => [
                    'router' => ['path' => '/contacts'],
                    'menu' => ['list' => ['route' => '/contacts', 'title' => 'Contacts', 'icon' => 'fa-address-card', 'authorize' => ['admin.contacts.list', 'admin.super'], 'priority' => 2]],
                    'template' => 'default',
                    'permissions' => ['admin.contacts' => ['type' => 'crudpl', 'label' => 'Contacts'], 'api.contacts' => ['type' => 'crudpl', 'label' => 'Contacts API']],
                    'list' => ['title' => 'name', 'fields' => ['last_name' => ['link' => 'edit'], 'email' => null]],
                    'edit' => ['title' => ['template' => '{{ object.last_name }}']],
                    'export' => ['enabled' => false],
                ],
                'data' => [
                    'storage' => ['class' => 'Grav\Framework\Flex\Storage\SimpleStorage', 'options' => ['folder' => 'user-data://flex-objects/contacts.json']],
                    'search' => ['options' => ['contains' => 1], 'fields' => ['last_name']],
                ],
            ],
            'form' => ['fields' => ['last_name' => ['type' => 'text', 'list' => true, 'search' => true], 'email' => ['type' => 'email']]],
        ];

        self::assertSame($full['config'], FlexDirectoryConfig::normalize('contacts', $full));
    }

    public function testPartialBlueprintKeepsExplicitKeysAndFillsTheRest(): void
    {
        $blueprint = [
            'title' => 'Notes',
            'config' => [
                'admin' => ['list' => ['fields' => ['subject' => ['link' => 'edit']]]],
                'data' => ['storage' => 'user-data://notes.yaml'],
            ],
            'form' => ['fields' => ['subject' => ['type' => 'text'], 'body' => ['type' => 'textarea']]],
        ];

        $config = FlexDirectoryConfig::normalize('notes', $blueprint);

        self::assertSame('user-data://notes.yaml', $config['data']['storage']);
        self::assertSame(['subject' => ['link' => 'edit']], $config['admin']['list']['fields']);
        // The fallback getSearchProperties() always used: linked list columns.
        self::assertSame(['subject'], $config['data']['search']['fields']);
        self::assertSame('{{ object.subject }}', $config['admin']['edit']['title']['template']);
        // An admin block is present, so no permission group is generated.
        self::assertArrayNotHasKey('permissions', $config['admin']);
        self::assertSame(['admin.flex-object.list', 'admin.super'], $config['admin']['menu']['list']['authorize']);
        self::assertSame('fa-list', $config['admin']['menu']['list']['icon']);
    }

    public function testWithoutHintsTheFirstFourDataFieldsAreListed(): void
    {
        $config = FlexDirectoryConfig::normalize('items', [
            'form' => ['fields' => [
                'secret' => ['type' => 'hidden'],
                'body' => ['type' => 'markdown'],
                'enabled' => ['type' => 'toggle'],
                'name' => ['type' => 'text'],
                'email' => ['type' => 'email'],
                'size' => ['type' => 'number'],
                'color' => ['type' => 'text'],
            ]],
        ]);

        self::assertSame(['enabled' => null, 'name' => ['link' => 'edit'], 'email' => null, 'size' => null], $config['admin']['list']['fields']);
        self::assertSame(['name'], $config['data']['search']['fields']);
        self::assertSame('Items', $config['admin']['menu']['list']['title']);
    }

    public function testNestedFieldsInTabsAndSectionsUseTheirDataNames(): void
    {
        $fields = FlexDirectoryConfig::flattenFields([
            'tabs' => ['type' => 'tabs', 'fields' => [
                'main' => ['type' => 'tab', 'fields' => [
                    'header' => ['type' => 'section', 'fields' => [
                        '.title' => ['type' => 'text', 'list' => 'link'],
                        'spacer' => ['type' => 'spacer'],
                    ]],
                    'columns' => ['type' => 'columns', 'fields' => [
                        'left' => ['type' => 'column', 'fields' => ['price' => ['type' => 'number', 'list' => true]]],
                    ]],
                ]],
            ]],
            'links' => ['type' => 'list', 'fields' => ['.url' => ['type' => 'url']]],
            '_post_entries_save' => ['type' => 'save-redirect'],
            'computed' => ['type' => 'text', 'input@' => false],
        ]);

        self::assertSame(['header.title', 'price', 'links'], array_keys($fields));

        $config = FlexDirectoryConfig::normalize('shop', ['form' => ['fields' => [
            'tabs' => ['type' => 'tabs', 'fields' => ['main' => ['type' => 'tab', 'fields' => [
                'header' => ['type' => 'fieldset', 'fields' => ['.title' => ['type' => 'text', 'list' => 'link', 'search' => true]]],
            ]]]],
        ]]]);

        self::assertSame(['header.title' => ['link' => 'edit']], $config['admin']['list']['fields']);
        self::assertSame(['header.title'], $config['data']['search']['fields']);
        // A dotted name can't be rendered by Admin2's title template, so no heading is derived.
        self::assertArrayNotHasKey('edit', $config['admin']);
    }

    public function testViewsSpellingIsCopiedAndKept(): void
    {
        $views = ['fields' => ['name' => ['link' => 'edit']]];
        $config = FlexDirectoryConfig::normalize('old', [
            'config' => ['admin' => ['views' => [
                'list' => $views,
                'configure' => ['form' => 'old'],
                'edit' => ['title' => ['template' => '{{ object.name }}']],
            ]]],
            'form' => ['fields' => ['name' => ['type' => 'text'], 'other' => ['type' => 'text']]],
        ]);

        self::assertSame($views['fields'], $config['admin']['list']['fields']);
        self::assertSame($views, $config['admin']['views']['list']);
        self::assertSame(['form' => 'old'], $config['admin']['configure']);
        self::assertSame('{{ object.name }}', $config['admin']['edit']['title']['template']);
    }

    public function testPartialViewKeepsTheLegacyViewsUnderneath(): void
    {
        $config = FlexDirectoryConfig::normalize('old', [
            'config' => ['admin' => [
                'views' => ['list' => ['fields' => ['name' => ['link' => 'edit']], 'options' => ['per_page' => 50, 'order' => ['by' => 'name']]]],
                'list' => ['options' => ['order' => ['by' => 'email', 'dir' => 'desc']], 'detail' => ['type' => 'notes']],
            ]],
            'form' => ['fields' => ['name' => ['type' => 'text'], 'email' => ['type' => 'email'], 'other' => ['type' => 'text']]],
        ]);

        // The legacy columns are kept instead of four derived ones, explicit keys win.
        self::assertSame(['name' => ['link' => 'edit']], $config['admin']['list']['fields']);
        self::assertSame(50, $config['admin']['list']['options']['per_page']);
        self::assertSame(['by' => 'email', 'dir' => 'desc'], $config['admin']['list']['options']['order']);
        self::assertSame(['type' => 'notes'], $config['admin']['list']['detail']);

        // `fields` declared in both spellings: the explicit one replaces the legacy one as a whole.
        $config = FlexDirectoryConfig::normalize('old', [
            'config' => ['admin' => [
                'views' => ['list' => ['fields' => ['name' => null, 'email' => null]]],
                'list' => ['fields' => ['other' => null]],
            ]],
        ]);
        self::assertSame(['other' => null], $config['admin']['list']['fields']);
    }

    public function testPartialMenuListIsFilledIn(): void
    {
        $config = FlexDirectoryConfig::normalize('books', [
            'title' => 'Books',
            'icon' => 'book',
            'config' => ['admin' => ['menu' => ['list' => ['priority' => 2]]]],
        ]);

        self::assertSame([
            'priority' => 2,
            'route' => '/books',
            'title' => 'Books',
            'icon' => 'fa-book',
            'authorize' => ['admin.flex-object.list', 'admin.super'],
        ], $config['admin']['menu']['list']);

        // An empty or missing menu list stays as written.
        $config = FlexDirectoryConfig::normalize('books', ['config' => ['admin' => ['menu' => []]]]);
        self::assertSame([], $config['admin']['menu']);
    }

    public function testPermissionsAreOnlyGeneratedWithoutAnAdminBlock(): void
    {
        self::assertTrue(FlexDirectoryConfig::derivesPermissions(['title' => 'X']));
        self::assertTrue(FlexDirectoryConfig::derivesPermissions(['config' => ['data' => []]]));
        self::assertFalse(FlexDirectoryConfig::derivesPermissions(['config' => ['admin' => []]]));
        self::assertFalse(FlexDirectoryConfig::derivesPermissions(['config' => ['admin' => ['list' => []]]]));

        $config = FlexDirectoryConfig::normalize('x', ['config' => ['admin' => ['template' => 'custom']]]);
        self::assertArrayNotHasKey('permissions', $config['admin']);
        self::assertSame('custom', $config['admin']['template']);
    }

    public function testExportIsOptIn(): void
    {
        $config = FlexDirectoryConfig::normalize('books', ['title' => 'Books']);
        self::assertArrayNotHasKey('export', $config['admin']);

        $config = FlexDirectoryConfig::normalize('books', ['title' => 'Books', 'export' => true]);
        self::assertSame([
            'enabled' => true,
            'method' => 'jsonSerialize',
            'formatter' => ['class' => YamlFormatter::class],
            'filename' => 'books',
        ], $config['admin']['export']);

        // An explicit admin.export always wins over the top-level switch.
        $config = FlexDirectoryConfig::normalize('books', ['export' => true, 'config' => ['admin' => ['export' => ['enabled' => false]]]]);
        self::assertSame(['enabled' => false], $config['admin']['export']);
    }

    public function testIconNames(): void
    {
        self::assertSame('fa-book', FlexDirectoryConfig::normalizeIcon('book'));
        self::assertSame('fa-book', FlexDirectoryConfig::normalizeIcon('fa-book'));
        self::assertSame('fas fa-book', FlexDirectoryConfig::normalizeIcon('fas fa-book'));
        self::assertNull(FlexDirectoryConfig::normalizeIcon(''));
        self::assertNull(FlexDirectoryConfig::normalizeIcon(null));
    }

    public function testDirectoryUsesTheNormalisedConfigAndTheLegacyRule(): void
    {
        $grav = Fixtures::get('grav');
        $grav();

        $this->root = 'tests/_output/flex-short-form-' . bin2hex(random_bytes(4));
        mkdir(GRAV_ROOT . "/{$this->root}", 0777, true);
        $short = GRAV_ROOT . "/{$this->root}/books.yaml";
        file_put_contents($short, "title: Books\ntype: flex-objects\nform:\n  fields:\n    title: { type: text, list: link }\n");
        $full = GRAV_ROOT . "/{$this->root}/contacts.yaml";
        file_put_contents($full, "title: Contacts\ntype: flex-objects\nconfig:\n  admin:\n    permissions:\n      admin.contacts: { type: crudpl, label: Contacts }\n  data:\n    storage: 'user-data://flex-objects/contacts.json'\nform:\n  fields:\n    name: { type: text }\n");

        $books = new FlexDirectory('books', $short, ['enabled' => true]);
        self::assertSame('flex.books.list', $books->getAuthorizeRule('admin', 'list'));
        self::assertSame('admin.flex-object.list', $books->getLegacyAuthorizeRule('admin', 'list'));
        self::assertSame('site.flex-object.read', $books->getLegacyAuthorizeRule('site', 'read'));
        self::assertTrue($books->hasDerivedPermissions());
        self::assertSame(['title' => ['link' => 'edit']], $books->getConfig('admin.list.fields'));

        $contacts = new FlexDirectory('contacts', $full, ['enabled' => true]);
        self::assertSame('admin.contacts.list', $contacts->getAuthorizeRule('admin', 'list'));
        self::assertNull($contacts->getLegacyAuthorizeRule('admin', 'list'));
        self::assertFalse($contacts->hasDerivedPermissions());

        // A user holding only the old generic grant still reaches the generated group's directory, not the other.
        $legacyUser = $this->userWith(['admin.flex-object.list']);
        self::assertTrue($books->isAuthorized('list', 'admin', $legacyUser));
        self::assertFalse($books->isAuthorized('delete', 'admin', $legacyUser));
        self::assertFalse($contacts->isAuthorized('list', 'admin', $legacyUser));

        $newUser = $this->userWith(['flex.books.list']);
        self::assertTrue($books->isAuthorized('list', 'admin', $newUser));
        self::assertFalse($contacts->isAuthorized('list', 'admin', $newUser));
    }

    public function testExplicitDenyBeatsTheLegacyFallback(): void
    {
        $grav = Fixtures::get('grav');
        $grav();

        $this->root = 'tests/_output/flex-deny-' . bin2hex(random_bytes(4));
        mkdir(GRAV_ROOT . "/{$this->root}", 0777, true);
        $short = GRAV_ROOT . "/{$this->root}/books.yaml";
        file_put_contents($short, "title: Books\ntype: flex-objects\nform:\n  fields:\n    title: { type: text, list: link }\n");
        $books = new FlexDirectory('books', $short, ['enabled' => true]);

        // Flex accounts know unset (null) from denied (false).
        $make = function (array $rules) {
            $user = $this->createMock(\Grav\Common\Flex\Types\Users\UserObject::class);
            $user->method('authorize')->willReturnCallback(static fn (string $action, ?string $scope = null): ?bool => $rules[$action] ?? null);

            return $user;
        };

        self::assertTrue($books->isAuthorized('delete', 'admin', $make(['admin.flex-object.delete' => true])));
        self::assertFalse($books->isAuthorized('delete', 'admin', $make(['admin.flex-object.delete' => true, 'flex.books.delete' => false])));
        self::assertTrue($books->isAuthorized('delete', 'admin', $make(['admin.flex-object.delete' => true, 'flex.books.delete' => true])));
    }

    public function testPluginDefaultsAndSiteOverridesCountAsExplicit(): void
    {
        $grav = Fixtures::get('grav');
        $grav();

        $this->root = 'tests/_output/flex-defaults-' . bin2hex(random_bytes(4));
        mkdir(GRAV_ROOT . "/{$this->root}", 0777, true);
        $short = GRAV_ROOT . "/{$this->root}/items.yaml";
        file_put_contents($short, "title: Items\ntype: flex-objects\nform:\n  fields:\n    a: { type: text }\n    b: { type: text }\n    c: { type: text }\n    d: { type: text }\n");

        // A plugin supplies the permissions: the generated group stays out.
        $defaults = ['admin' => ['permissions' => ['admin.items' => ['type' => 'crudl']]]];
        $items = new FlexDirectory('items', $short, ['enabled' => true] + $defaults);
        self::assertSame(['admin.items' => ['type' => 'crudl']], $items->getConfig('admin.permissions'));
        self::assertSame('admin.items.list', $items->getAuthorizeRule('admin', 'list'));
        self::assertFalse($items->hasDerivedPermissions());
        self::assertNull($items->getLegacyAuthorizeRule('admin', 'list'));

        // A site override of the list columns replaces the derived ones instead of merging into them, and the
        // blueprint still gets its generated permission group.
        $config = Grav::instance()['config'];
        $config->set('flex.items', ['admin' => ['list' => ['fields' => ['d' => null]]]]);
        try {
            $plain = new FlexDirectory('items', $short, ['enabled' => true]);
            self::assertSame(['d' => null], $plain->getConfig('admin.list.fields'));
            self::assertSame('flex.items.list', $plain->getAuthorizeRule('admin', 'list'));
            self::assertTrue($plain->hasDerivedPermissions());
        } finally {
            $config->set('flex.items', null);
        }
    }

    /**
     * A user who holds exactly the given permissions.
     *
     * @param string[] $granted
     */
    private function userWith(array $granted): \Grav\Common\User\Interfaces\UserInterface
    {
        $user = $this->createMock(\Grav\Common\User\Interfaces\UserInterface::class);
        $user->method('authorize')->willReturnCallback(
            static fn (string $action, ?string $scope = null): bool => in_array($action, $granted, true)
        );

        return $user;
    }

    public function testErrorsNameTheTypeAndBlueprint(): void
    {
        $grav = Fixtures::get('grav');
        $grav();

        $directory = new FlexDirectory('ghost', 'blueprints://flex-objects/ghost-missing.yaml', ['enabled' => true]);

        try {
            $directory->getConfig();
            self::fail('Expected an exception for a missing blueprint.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('"ghost"', $e->getMessage());
            self::assertStringContainsString('blueprints://flex-objects/ghost-missing.yaml', $e->getMessage());
        }

        $this->root = 'tests/_output/flex-bad-' . bin2hex(random_bytes(4));
        mkdir(GRAV_ROOT . "/{$this->root}", 0777, true);
        $bad = GRAV_ROOT . "/{$this->root}/broken.yaml";
        file_put_contents($bad, "title: Broken\nconfig:\n  data:\n    storage:\n      class: 'stdClass'\n");

        try {
            (new FlexDirectory('broken', $bad, ['enabled' => true]))->getStorage();
            self::fail('Expected an exception for a bad storage class.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('"broken"', $e->getMessage());
            self::assertStringContainsString($bad, $e->getMessage());
        }
    }
}
