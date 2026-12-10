<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Framework\File\Formatter\YamlFormatter;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;

/**
 * A real Flex account whose groups are handed in, so authorize() runs against real group objects.
 */
class FlexDirectoryConfigStubUserObject extends \Grav\Common\Flex\Types\Users\UserObject
{
    public ?\Grav\Common\Flex\Types\UserGroups\UserGroupCollection $stubGroups = null;

    protected function getGroups()
    {
        return $this->stubGroups;
    }
}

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
            TestFolder::delete($this->root);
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

        // `year` has `index: true`, so the string shorthand is expanded to carry the index fields.
        self::assertSame(['options' => ['folder' => 'user-data://flex-objects/books.json', 'index_fields' => ['year']]], $config['data']['storage']);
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

    public function testDefaultColumnsLeaveOutSecretAndGuardedFields(): void
    {
        $config = FlexDirectoryConfig::normalize('vault', [
            'form' => ['fields' => [
                'pin' => ['type' => 'password'],
                'otp' => ['type' => '2fa_secret'],
                'tax_id' => ['type' => 'text', 'security@' => 'admin.super'],
                'name' => ['type' => 'text'],
                'email' => ['type' => 'email'],
            ]],
        ]);

        self::assertSame(['name', 'email'], array_keys($config['admin']['list']['fields']));
        self::assertContains('2fa_secret', FlexDirectoryConfig::NON_LIST_TYPES);

        // A column the blueprint asks for by name is the author's choice and stays.
        $config = FlexDirectoryConfig::normalize('vault', [
            'form' => ['fields' => ['tax_id' => ['type' => 'text', 'security@' => 'admin.super', 'list' => true], 'name' => ['type' => 'text']]],
        ]);
        self::assertSame(['tax_id'], array_keys($config['admin']['list']['fields']));
    }

    public function testDefaultColumnsLeaveOutFieldsInsideAGuardedSectionAndThePrefixSpelling(): void
    {
        $fields = [
            'restricted' => ['type' => 'section', 'security@' => 'admin.super', 'fields' => [
                'cost_center' => ['type' => 'text'],
                'inner' => ['type' => 'fieldset', 'fields' => ['budget' => ['type' => 'number']]],
            ]],
            'tabs' => ['type' => 'tabs', '@security' => 'admin.super', 'fields' => [
                'main' => ['type' => 'tab', 'fields' => ['region' => ['type' => 'text']]],
            ]],
            'pin_hint' => ['type' => 'text', '@security' => 'admin.super'],
            'name' => ['type' => 'text'],
            'email' => ['type' => 'email'],
        ];

        $flat = FlexDirectoryConfig::flattenFields($fields);
        self::assertSame('admin.super', $flat['cost_center']['security@']);
        self::assertSame('admin.super', $flat['budget']['security@']);
        self::assertSame('admin.super', $flat['region']['security@']);
        self::assertArrayNotHasKey('security@', $flat['name']);

        $config = FlexDirectoryConfig::normalize('vault', ['form' => ['fields' => $fields]]);
        self::assertSame(['name', 'email'], array_keys($config['admin']['list']['fields']));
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

    public function testDerivedSearchFieldsSkipSecretAndGuardedFields(): void
    {
        $config = FlexDirectoryConfig::normalize('vault', ['form' => ['fields' => [
            'title' => ['type' => 'text', 'search' => true],
            'pin' => ['type' => 'password', 'search' => true],
            'otp' => ['type' => '2fa_secret', 'search' => true],
            'tax_id' => ['type' => 'text', 'search' => true, 'security@' => 'admin.super'],
            'note' => ['type' => 'text', 'search' => true, '@security' => 'admin.super'],
            'billing' => ['type' => 'section', 'security@' => 'admin.super', 'fields' => [
                'iban' => ['type' => 'text', 'search' => true],
                '.card' => ['type' => 'text', 'search' => true],
            ]],
        ]]]);
        self::assertSame(['title'], $config['data']['search']['fields']);

        // The list column fallbacks skip them too, a column the author links included.
        $config = FlexDirectoryConfig::normalize('vault', [
            'config' => ['admin' => ['list' => ['fields' => ['tax_id' => ['link' => 'edit'], 'name' => ['link' => 'edit'], 'pin' => ['link' => 'edit']]]]],
            'form' => ['fields' => [
                'name' => ['type' => 'text'],
                'tax_id' => ['type' => 'text', 'security@' => 'admin.super'],
                'pin' => ['type' => 'password'],
            ]],
        ]);
        self::assertSame(['name'], $config['data']['search']['fields']);

        $config = FlexDirectoryConfig::normalize('vault', [
            'config' => ['admin' => ['list' => ['fields' => ['secret' => null, 'email' => null]]]],
            'form' => ['fields' => [
                'private' => ['type' => 'tab', 'security@' => 'admin.super', 'fields' => ['secret' => ['type' => 'text']]],
                'email' => ['type' => 'email'],
            ]],
        ]);
        self::assertSame(['email'], $config['data']['search']['fields']);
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
        // A full blueprint that spells out its storage keeps the generic rules, as Flex Objects 1.4 expects.
        self::assertFalse(FlexDirectoryConfig::derivesPermissions(['config' => ['data' => ['storage' => 'user-data://flex-objects/x.json']]]));
        self::assertArrayNotHasKey('permissions', FlexDirectoryConfig::normalize('x', ['config' => ['data' => ['storage' => 'user-data://flex-objects/x.json']]])['admin']);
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

        // A full blueprint without `config.admin` that spells out its storage (any 1.4 blueprint without an admin
        // block): no generated group, the generic rule as before.
        $legacyFile = GRAV_ROOT . "/{$this->root}/notes.yaml";
        file_put_contents($legacyFile, "title: Notes\ntype: flex-objects\nconfig:\n  data:\n    storage: 'user-data://flex-objects/notes.json'\nform:\n  fields:\n    title: { type: text }\n");
        $notes = new FlexDirectory('notes', $legacyFile, ['enabled' => true]);
        self::assertFalse($notes->hasDerivedPermissions());
        self::assertNull($notes->getConfig('admin.permissions'));
        self::assertSame('admin.flex-object.list', $notes->getAuthorizeRule('admin', 'list'));
        self::assertNull($notes->getLegacyAuthorizeRule('admin', 'list'));
        self::assertTrue($notes->isAuthorized('list', 'admin', $this->userWith(['admin.flex-object.list'])));

        // A storage from the plugin or site config (`migrate-storage --switch` writes one) keeps the generated group.
        $switched = new FlexDirectory('books', $short, ['enabled' => true, 'data' => ['storage' => 'user-data://flex-objects/books.json']]);
        self::assertTrue($switched->hasDerivedPermissions());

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

        // Real accounts: authorize() answers false for a denied and for an unset rule alike.
        $legacy = ['admin' => ['flex-object' => ['delete' => true]]];
        self::assertTrue($books->isAuthorized('delete', 'admin', $this->flexUser($legacy)));
        self::assertFalse($books->isAuthorized('delete', 'admin', $this->flexUser($legacy + ['flex' => ['books' => ['delete' => false]]])));
        self::assertTrue($books->isAuthorized('delete', 'admin', $this->flexUser($legacy + ['flex' => ['books' => ['delete' => true]]])));

        // The legacy grant needs the rule to be unset in the groups too: a group that denies it wins.
        $grouped = $this->flexUser($legacy, ['denied' => ['flex' => ['books' => ['delete' => false]]], 'plain' => ['site' => ['login' => true]]]);
        self::assertFalse($books->isAuthorized('delete', 'admin', $grouped));
        $grouped = $this->flexUser($legacy, ['plain' => ['site' => ['login' => true]]]);
        self::assertTrue($books->isAuthorized('delete', 'admin', $grouped));
        // The legacy grant itself can come from a group.
        $grouped = $this->flexUser([], ['legacy' => $legacy]);
        self::assertTrue($books->isAuthorized('delete', 'admin', $grouped));
    }

    public function testExplicitDenyBeatsTheLegacyFallbackForDataAccounts(): void
    {
        $grav = Fixtures::get('grav');
        /** @var Grav $grav */
        $grav = $grav();

        $this->root = 'tests/_output/flex-deny-data-' . bin2hex(random_bytes(4));
        mkdir(GRAV_ROOT . "/{$this->root}", 0777, true);
        $short = GRAV_ROOT . "/{$this->root}/books.yaml";
        file_put_contents($short, "title: Books\ntype: flex-objects\nform:\n  fields:\n    title: { type: text, list: link }\n");
        $books = new FlexDirectory('books', $short, ['enabled' => true]);

        $config = $grav['config'];
        $config->set('groups.denier', ['access' => ['flex' => ['books' => ['delete' => false]]]]);
        try {
            $make = static function (array $access, array $groups = []) use ($grav): \Grav\Common\User\Interfaces\UserInterface {
                $user = new \Grav\Common\User\DataUser\User(['username' => 'data', 'state' => 'enabled', 'access' => $access, 'groups' => $groups]);
                $user->set('authenticated', true);
                $user->set('authorized', true);
                $grav['user'] = $user;

                return $user;
            };
            $legacy = ['admin' => ['flex-object' => ['delete' => true]]];

            // Data accounts are asked in their own scope, so the active user's record is what gets checked.
            $make($legacy);
            self::assertTrue($books->isAuthorized('delete', 'admin'));
            $make($legacy + ['flex' => ['books' => ['delete' => false]]]);
            self::assertFalse($books->isAuthorized('delete', 'admin'));
            $make($legacy, ['denier']);
            self::assertFalse($books->isAuthorized('delete', 'admin'));
            $make($legacy + ['flex' => ['books' => ['delete' => true]]], ['denier']);
            self::assertTrue($books->isAuthorized('delete', 'admin'));

            // A disabled group grants and denies nothing, as in UserTrait::authorize().
            $config->set('groups.retired', ['enabled' => false, 'access' => ['flex' => ['books' => ['delete' => false]]]]);
            $make($legacy, ['retired']);
            self::assertTrue($books->isAuthorized('delete', 'admin'));
        } finally {
            $config->set('groups.denier', null);
            $config->set('groups.retired', null);
        }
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
     * A real Flex account with real group objects, no mocked authorize().
     *
     * @param array $access
     * @param array<string,array> $groupAccess Group name => access map.
     */
    private function flexUser(array $access, array $groupAccess = []): \Grav\Common\Flex\Types\Users\UserObject
    {
        $grav = Fixtures::get('grav');
        /** @var Grav $grav */
        $grav = $grav();

        $flex = new \Grav\Framework\Flex\Flex([], ['object' => $grav['config']->get('system.flex', [])]);
        $flex->addDirectoryType('user-accounts', 'blueprints://flex/user-accounts.yaml', ['enabled' => true]);
        $flex->addDirectoryType('user-groups', 'blueprints://flex/user-groups.yaml', ['enabled' => true]);
        $groups = $flex->getDirectory('user-groups');
        $objects = [];
        foreach ($groupAccess as $name => $map) {
            $objects[$name] = $groups->createObject(['groupname' => $name, 'access' => $map], $name);
        }

        $user = new FlexDirectoryConfigStubUserObject(
            ['username' => 'flexer', 'state' => 'enabled', 'access' => $access],
            'flexer',
            $flex->getDirectory('user-accounts')
        );
        $user->stubGroups = $groups->createCollection($objects);

        return $user;
    }

    /**
     * A real Flex account who holds exactly the given permissions.
     *
     * @param string[] $granted
     */
    private function userWith(array $granted): \Grav\Common\User\Interfaces\UserInterface
    {
        $access = [];
        foreach ($granted as $rule) {
            \Grav\Common\Utils::setDotNotation($access, $rule, true);
        }

        return $this->flexUser($access);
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

    public function testRelationFieldsDeriveRelationshipsAndIndexFields(): void
    {
        $config = FlexDirectoryConfig::normalize('books', ['form' => ['fields' => [
            'title' => ['type' => 'text'],
            'author' => ['type' => 'relation', 'to' => 'authors'],
            'genres' => ['type' => 'relation', 'to' => 'genres', 'multiple' => true, 'on_delete' => 'nullify', 'inverse' => 'titles'],
            'year' => ['type' => 'number', 'index' => true],
            'notes' => ['type' => 'textarea', 'index' => false],
        ]]]);

        self::assertSame([
            'author' => ['type' => 'authors', 'cardinality' => 'to-one', 'field' => 'author', 'on_delete' => 'restrict', 'inverse' => 'books'],
            'genres' => ['type' => 'genres', 'cardinality' => 'to-many', 'field' => 'genres', 'on_delete' => 'nullify', 'inverse' => 'titles'],
        ], $config['relationships']);
        // SimpleStorage (the string shorthand) keeps the values with the cached index: no index file.
        self::assertSame(['options' => ['folder' => 'user-data://flex-objects/books.json', 'index_fields' => ['author', 'genres', 'year']]], $config['data']['storage']);
    }

    public function testRelationFieldsAtNestedPathsUseTheirDataNames(): void
    {
        $config = FlexDirectoryConfig::normalize('posts', ['form' => ['fields' => [
            'tabs' => ['type' => 'tabs', 'fields' => ['main' => ['type' => 'tab', 'fields' => [
                'header' => ['type' => 'section', 'fields' => [
                    '.author' => ['type' => 'relation', 'to' => 'authors', 'on_delete' => 'cascade'],
                ]],
            ]]]],
            // A relation inside a list is not supported: the list stores it in its own value and it is skipped.
            'items' => ['type' => 'list', 'fields' => ['.product' => ['type' => 'relation', 'to' => 'products']]],
        ]]]);

        self::assertSame(['header.author'], array_keys($config['relationships']));
        self::assertSame('header.author', $config['relationships']['header.author']['field']);
        self::assertSame('cascade', $config['relationships']['header.author']['on_delete']);
        self::assertSame(['header.author'], $config['data']['storage']['options']['index_fields']);
    }

    public function testFolderStorageGetsAnIndexFileAndExplicitKeysWin(): void
    {
        $folder = ['class' => \Grav\Framework\Flex\Storage\FolderStorage::class, 'options' => ['folder' => 'user-data://books']];
        $config = FlexDirectoryConfig::normalize('books', [
            'config' => ['data' => ['storage' => $folder]],
            'form' => ['fields' => ['author' => ['type' => 'relation', 'to' => 'authors'], 'year' => ['type' => 'number', 'index' => true]]],
        ]);
        self::assertSame([
            'folder' => 'user-data://books',
            'index_fields' => ['author', 'year'],
            'indexed' => true,
            'index_file' => 'user-data://flex/indexes/books.json',
        ], $config['data']['storage']['options']);

        // FileStorage extends FolderStorage. Explicit `indexed`, `index_file` and `index_fields` are kept;
        // relation fields are always added to an explicit list.
        $config = FlexDirectoryConfig::normalize('books', [
            'config' => [
                'data' => ['storage' => ['class' => \Grav\Framework\Flex\Storage\FileStorage::class, 'options' => [
                    'folder' => 'user-data://books', 'indexed' => false, 'index_file' => 'user-data://idx/books.yaml', 'index_fields' => ['isbn'],
                ]]],
                'relationships' => ['author' => ['type' => 'people', 'cardinality' => 'to-one']],
            ],
            'form' => ['fields' => ['isbn' => ['type' => 'text'], 'author' => ['type' => 'relation', 'to' => 'authors']]],
        ]);
        self::assertSame([
            'folder' => 'user-data://books', 'indexed' => false, 'index_file' => 'user-data://idx/books.yaml', 'index_fields' => ['isbn', 'author'],
        ], $config['data']['storage']['options']);
        // An explicit relationship entry with the same name wins as written.
        self::assertSame(['type' => 'people', 'cardinality' => 'to-one'], $config['relationships']['author']);

        // Existing entries without a field (accounts: media, avatar) are untouched.
        $config = FlexDirectoryConfig::normalize('people', [
            'config' => ['relationships' => ['media' => ['type' => 'media', 'cardinality' => 'to-many']]],
            'form' => ['fields' => ['boss' => ['type' => 'relation', 'to' => 'people']]],
        ]);
        self::assertSame(['media', 'boss'], array_keys($config['relationships']));
        self::assertSame(['type' => 'media', 'cardinality' => 'to-many'], $config['relationships']['media']);
        // A self relation is allowed.
        self::assertSame('people', $config['relationships']['boss']['type']);
    }

    public function testInverseNamesDefaultToTheSourceTypeAndClashesGetTheFieldName(): void
    {
        $config = FlexDirectoryConfig::normalize('books', ['form' => ['fields' => [
            'author' => ['type' => 'relation', 'to' => 'authors'],
            'editor' => ['type' => 'relation', 'to' => 'authors'],
            'translator' => ['type' => 'relation', 'to' => 'authors', 'inverse' => 'translations'],
            'series' => ['type' => 'relation', 'to' => 'series', 'inverse' => false],
            'publisher' => ['type' => 'relation', 'to' => 'publishers'],
        ]]]);

        $relationships = $config['relationships'];
        self::assertSame('books.author', $relationships['author']['inverse']);
        self::assertTrue($relationships['author']['inverse_clash']);
        self::assertSame('books.editor', $relationships['editor']['inverse']);
        self::assertTrue($relationships['editor']['inverse_clash']);
        self::assertSame('translations', $relationships['translator']['inverse']);
        self::assertArrayNotHasKey('inverse_clash', $relationships['translator']);
        self::assertFalse($relationships['series']['inverse']);
        self::assertSame('books', $relationships['publisher']['inverse']);
        self::assertArrayNotHasKey('inverse_clash', $relationships['publisher']);
    }

    public function testInvalidRelationFieldsThrow(): void
    {
        foreach ([
            ['field' => ['type' => 'relation'], 'message' => 'needs `to`'],
            ['field' => ['type' => 'relation', 'to' => ''], 'message' => 'needs `to`'],
            ['field' => ['type' => 'relation', 'to' => 'authors', 'on_delete' => 'set-null'], 'message' => "on_delete: 'set-null'"],
        ] as $case) {
            try {
                FlexDirectoryConfig::normalize('books', ['form' => ['fields' => ['author' => $case['field']]]]);
                self::fail('Expected an exception for ' . json_encode($case['field']));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('"author"', $e->getMessage());
                self::assertStringContainsString('"books"', $e->getMessage());
                self::assertStringContainsString($case['message'], $e->getMessage());
            }
        }
    }

    public function testDirectoryErrorForABadRelationNamesTheBlueprint(): void
    {
        $grav = Fixtures::get('grav');
        $grav();

        $this->root = 'tests/_output/flex-bad-relation-' . bin2hex(random_bytes(4));
        mkdir(GRAV_ROOT . "/{$this->root}", 0777, true);
        $file = GRAV_ROOT . "/{$this->root}/books.yaml";
        file_put_contents($file, "title: Books\ntype: flex-objects\nform:\n  fields:\n    author: { type: relation }\n");

        try {
            (new FlexDirectory('books', $file, ['enabled' => true]))->getConfig();
            self::fail('Expected an exception for a relation without `to`.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('"books"', $e->getMessage());
            self::assertStringContainsString($file, $e->getMessage());
            self::assertStringContainsString('"author"', $e->getMessage());
        }
    }

    public function testBlueprintsWithoutRelationOrIndexFieldsAreUnchanged(): void
    {
        // No relation and no `index: true`: no relationships, and the storage string stays a string.
        $config = FlexDirectoryConfig::normalize('notes', ['form' => ['fields' => ['subject' => ['type' => 'text', 'index' => false]]]]);
        self::assertArrayNotHasKey('relationships', $config);
        self::assertSame('user-data://flex-objects/notes.json', $config['data']['storage']);
    }
}
