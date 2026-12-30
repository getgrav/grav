<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Flex\Flex;
use Grav\Framework\Flex\FlexDirectory;
use Symfony\Component\Yaml\Yaml;

/**
 * In the Flex `user-accounts` blueprint the account's `groups` field is a relation to `user-groups` (multiple,
 * `on_delete: nullify`, inverse `members`) instead of a select. Existing code must not notice: the stored files, the
 * values readers get and the accounts index (apart from the new `groups` index field) stay what they were with the
 * select, and a site override that redefines `groups` as a select still wins. The account form itself
 * (`user/account.yaml`, which the API and Admin2 render) keeps the select of Grav 2.2.42.
 *
 * "Before" is the same blueprint with a site override of the Flex blueprint that turns `groups` back into that select.
 */
class FlexUserGroupsRelationTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;
    /** @var array */
    protected $schemes;
    /** @var string */
    protected $root;
    /** @var array */
    protected $types;
    /** @var UserInterface|null */
    protected $user;

    private const SELECT_OVERRIDE = <<<YAML
extends@: '@parent'
form:
  fields:
    security:
      fields:
        groups:
          type: select
          multiple: true
          size: large
          label: PLUGIN_ADMIN.GROUPS
          classes: fancy
          validate:
            type: commalist
YAML;

    private const GROUPS = <<<YAML
editors:
  readableName: Editors
  enabled: true
  access:
    admin:
      login: true
writers:
  readableName: Writers
  enabled: true
  access:
    site:
      login: true
retired:
  readableName: Retired
  enabled: false
  access:
    admin:
      super: true
YAML;

    private const ACCOUNTS = [
        'alice' => "state: enabled\nemail: Alice@Example.com\nfullname: Alice\ngroups:\n  - editors\n  - writers\n",
        'bob' => "state: enabled\nemail: bob@example.com\nfullname: Bob\n",
        'carol' => "state: enabled\nemail: carol@example.com\nfullname: Carol\ngroups:\n  - retired\n",
        'dave' => "state: enabled\nemail: dave@example.com\ngroups:\n  - ghost\n  - writers\n",
        'erin' => "state: enabled\nemail: erin@example.com\ngroups: 'editors, writers'\n",
        'frank' => "state: disabled\nemail: frank@example.com\ngroups:\n  - editors\n",
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $folder = 'tmp/flex-user-groups-' . bin2hex(random_bytes(4));
        $this->root = GRAV_ROOT . '/' . $folder;
        mkdir($this->root . '/data', 0775, true);
        mkdir($this->root . '/accounts', 0775, true);
        mkdir($this->root . '/blueprints/user', 0775, true);
        mkdir($this->root . '/blueprints/flex', 0775, true);

        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $this->schemes = $property->getValue($locator);
        $blueprints = $this->schemes['blueprints'];
        $blueprints[''] = array_merge([$folder . '/blueprints'], $blueprints[''] ?? []);
        $property->setValue($locator, [
                'account' => ['' => [$folder . '/accounts']],
                'user-data' => ['' => [$folder . '/data']],
                'blueprints' => $blueprints,
            ] + $this->schemes);
        $locator->clearCache();

        $types = new ReflectionProperty(Flex::class, 'types');
        $this->types = $types->getValue($this->grav['flex']);
        $this->user = $this->grav['user'] ?? null;

        file_put_contents($this->root . '/data/groups.yaml', self::GROUPS);
        $this->resetAccounts();
    }

    protected function tearDown(): void
    {
        $flex = $this->grav['flex'];
        (new ReflectionProperty(Flex::class, 'types'))->setValue($flex, $this->types);
        (new ReflectionProperty(Flex::class, 'relations'))->setValue($flex, null);
        unset($this->grav['user']);
        if ($this->user) {
            $this->grav['user'] = $this->user;
        }

        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $property->setValue($locator, $this->schemes);
        $locator->clearCache();
        TestFolder::delete($this->root);
        parent::tearDown();
    }

    private function resetAccounts(): void
    {
        foreach (glob($this->root . '/accounts/*.yaml') ?: [] as $file) {
            unlink($file);
        }
        foreach (self::ACCOUNTS as $name => $yaml) {
            file_put_contents($this->root . "/accounts/{$name}.yaml", $yaml);
            // Older than any index written by the test.
            touch($this->root . "/accounts/{$name}.yaml", time() - 10);
        }
        @unlink($this->root . '/data/flex/indexes/accounts.yaml');
    }

    /**
     * Registers fresh `user-accounts` and `user-groups` directories, with or without a site override of the Flex
     * accounts blueprint (or of `$at`), and returns the accounts directory.
     */
    private function directories(?string $override, string $at = 'flex/user-accounts.yaml'): FlexDirectory
    {
        @unlink($this->root . '/blueprints/flex/user-accounts.yaml');
        @unlink($this->root . '/blueprints/user/account.yaml');
        if (null !== $override) {
            file_put_contents($this->root . '/blueprints/' . $at, $override);
        }
        $this->grav['locator']->clearCache();

        $cache = ['object' => ['cache' => ['index' => ['enabled' => false], 'object' => ['enabled' => false]]]];
        $groups = new FlexDirectory('user-groups', 'blueprints://flex/user-groups.yaml', ['enabled' => true] + $cache + [
            'data' => ['storage' => ['options' => ['folder' => 'user-data://groups.yaml']]],
        ]);
        $accounts = new FlexDirectory('user-accounts', 'blueprints://flex/user-accounts.yaml', ['enabled' => true] + $cache);

        $flex = $this->grav['flex'];
        $flex->addDirectory($groups);
        $flex->addDirectory($accounts);

        return $accounts;
    }

    private function actAsSuperAdmin(FlexDirectory $accounts): void
    {
        $root = $accounts->createObject(['state' => 'enabled', 'access' => ['admin' => ['super' => true, 'login' => true]]], 'root');
        $root->authenticated = true;
        $root->authorized = true;
        unset($this->grav['user']);
        $this->grav['user'] = $root;
    }

    /** @return array<string,string> */
    private function files(): array
    {
        $files = [];
        foreach (glob($this->root . '/accounts/*.yaml') ?: [] as $file) {
            $files[basename($file)] = (string)file_get_contents($file);
        }

        return $files;
    }

    /**
     * Saves accounts the ways core code does and returns the account files.
     *
     * @return array<string,string>
     */
    private function saveRound(?string $override): array
    {
        $this->resetAccounts();
        $accounts = $this->directories($override);
        $this->actAsSuperAdmin($accounts);

        // A form or api save with a list, and with a comma separated string.
        $accounts->getObject('bob')->update(['groups' => ['writers', 'editors']])->save();
        $accounts->getObject('carol')->update(['groups' => 'editors, retired'])->save();
        // Login's registration and plugins set the property directly.
        $dave = $accounts->getObject('dave');
        $dave->set('groups', ['writers']);
        $dave->save();
        // A save that doesn't touch groups.
        $alice = $accounts->getObject('alice');
        $alice->set('fullname', 'Alice A.');
        $alice->save();
        // A new account. Without `created` it gets the time of the save, which can differ between two rounds.
        $accounts->createObject(['email' => 'gina@example.com', 'fullname' => 'Gina', 'state' => 'enabled', 'groups' => ['editors'], 'created' => 1700000000], 'gina')->save();

        return $this->files();
    }

    public function testAccountFilesAreByteIdenticalBeforeAndAfter(): void
    {
        $before = $this->saveRound(self::SELECT_OVERRIDE);
        $after = $this->saveRound(null);

        self::assertSame($before, $after);
        self::assertStringContainsString("groups:\n  - writers\n  - editors\n", $after['bob.yaml']);
        self::assertStringContainsString("groups:\n  - editors\n  - retired\n", $after['carol.yaml']);
        self::assertStringContainsString("groups: 'editors, writers'\n", $after['erin.yaml']);
        self::assertStringContainsString("groups:\n  - editors\n", $after['gina.yaml']);
    }

    /** @return array<string,array> */
    private function readers(?string $override): array
    {
        $this->resetAccounts();
        $accounts = $this->directories($override);
        $out = [];
        foreach (array_keys(self::ACCOUNTS) as $name) {
            $user = $accounts->getObject($name);
            $out[$name] = [
                'get' => $user->get('groups'),
                'property' => $user->getProperty('groups'),
                'roles' => $user->getRoles()->getKeys(),
                'admin.login' => $user->authorize('admin.login', 'test'),
                'admin.super' => $user->authorize('admin.super', 'test'),
                'site.login' => $user->authorize('site.login', 'test'),
                'json' => $user->jsonSerialize()['groups'] ?? null,
                'by email' => $accounts->getIndex()->find((string)$user->get('email'), ['email'])->username,
                'by username' => $accounts->getIndex()->find($name, ['username'])->username,
            ];
        }
        $schema = $accounts->getBlueprint()->schema()->get('groups');
        $out['schema'] = ['security@' => $schema['security@'] ?? null, 'multiple' => $schema['multiple'] ?? null, 'validate' => $schema['validate'] ?? null];

        return $out;
    }

    public function testReadersGetTheSameValues(): void
    {
        $before = $this->readers(self::SELECT_OVERRIDE);
        $after = $this->readers(null);

        self::assertSame($before, $after);
        self::assertSame(['editors', 'writers'], $after['alice']['roles']);
        self::assertTrue($after['alice']['admin.login']);
        self::assertSame([], $after['bob']['roles']);
        self::assertFalse($after['bob']['admin.login']);
        // A disabled group grants nothing, a dangling name is ignored, a disabled account gets nothing.
        self::assertFalse($after['carol']['admin.super']);
        self::assertSame(['writers'], $after['dave']['roles']);
        self::assertTrue($after['dave']['site.login']);
        self::assertFalse($after['frank']['admin.login']);
        self::assertSame(['security@' => 'admin.super', 'multiple' => true, 'validate' => ['type' => 'commalist']], $after['schema']);
    }

    public function testAccountsIndexIsRebuiltOnceAndGainsGroups(): void
    {
        $file = $this->root . '/data/flex/indexes/accounts.yaml';

        $this->directories(self::SELECT_OVERRIDE)->getIndex();
        $before = Yaml::parse((string)file_get_contents($file));
        self::assertSame('1.2', $before['version']);
        self::assertArrayNotHasKey('fields', $before);

        $accounts = $this->directories(null);
        $index = $accounts->getIndex();
        $after = Yaml::parse((string)file_get_contents($file));
        self::assertSame('1.2', $after['version']);
        self::assertSame(['groups'], $after['fields']);
        self::assertSame(['groups' => true], $after['relations']);
        self::assertSame(['version', 'timestamp', 'count', 'fields', 'relations', 'index'], array_keys($after));
        self::assertSame($before['count'], $after['count']);

        // Nothing else in the entries changes.
        foreach ($before['index'] as $key => $entry) {
            self::assertArrayHasKey('groups', $after['index'][$key]);
            $without = $after['index'][$key];
            unset($without['groups']);
            self::assertSame($entry, $without, $key);
        }
        self::assertSame(['editors', 'writers'], $after['index']['alice']['groups']);
        self::assertNull($after['index']['bob']['groups']);
        self::assertSame('alice@example.com', $after['index']['alice']['email']);

        // Loading again doesn't rebuild it.
        $written = file_get_contents($file);
        sleep(1);
        $this->directories(null)->getIndex();
        self::assertSame($written, file_get_contents($file));

        // Lookups by username and email behave the same, and group members come from the index.
        self::assertSame('alice', $index->find('alice@example.com', ['email'])->username);
        self::assertSame('alice', $index->find('ALICE', ['username'])->username);
        // The comma-separated string reads as two groups, as related('groups') and a form save read it.
        self::assertSame(['alice', 'erin', 'frank'], $index->filterBy(['groups' => 'editors'])->getKeys());
    }

    public function testDeletingAGroupRemovesItFromItsMembers(): void
    {
        $accounts = $this->directories(null);
        $this->actAsSuperAdmin($accounts);
        $groups = $this->grav['flex']->getDirectory('user-groups');

        $relation = $accounts->getRelation('groups');
        self::assertSame(['user-groups', true, 'nullify', 'members'], [$relation->targetType, $relation->multiple, $relation->onDelete, $relation->inverse]);
        $editors = $groups->getObject('editors');
        self::assertSame('Editors', $groups->getObjectLabel($editors));
        self::assertSame('Alice', $accounts->getObjectLabel($accounts->getObject('alice')));
        // No fullname: the list title field (the username), then the key.
        self::assertSame('dave', $accounts->getObjectLabel($accounts->getObject('dave')));
        self::assertSame(['alice', 'erin', 'frank'], $editors->referencedBy('members')->getKeys());

        $editors->delete();

        self::assertSame("state: enabled\nemail: Alice@Example.com\nfullname: Alice\ngroups:\n  - writers\n", file_get_contents($this->root . '/accounts/alice.yaml'));
        self::assertStringNotContainsString('groups', (string)file_get_contents($this->root . '/accounts/frank.yaml'));
        // The comma-separated string holds the group as related('groups') reads it, and the rest stays a string:
        // group checks only read lists, so the delete must not turn a value they ignore into one they grant.
        self::assertSame("state: enabled\nemail: erin@example.com\ngroups: writers\n", file_get_contents($this->root . '/accounts/erin.yaml'));
        self::assertStringNotContainsString('editors:', (string)file_get_contents($this->root . '/data/groups.yaml'));
    }

    public function testASiteOverrideThatOnlyAddsFieldsKeepsTheRelation(): void
    {
        $accounts = $this->directories("extends@: '@parent'\nform:\n  fields:\n    nickname:\n      type: text\n", 'user/account.yaml');

        self::assertSame('text', $accounts->getBlueprint()->schema()->get('nickname')['type'] ?? null);
        self::assertSame('relation', $accounts->getBlueprint()->schema()->get('groups')['type'] ?? null);
        self::assertSame(['groups'], array_keys($accounts->getRelations()));
        self::assertSame(['groups'], $accounts->getIndexFields());
    }

    public function testASiteOverrideRedefiningGroupsAsASelectWins(): void
    {
        $accounts = $this->directories(self::SELECT_OVERRIDE);
        $this->actAsSuperAdmin($accounts);

        self::assertSame('select', $accounts->getBlueprint()->schema()->get('groups')['type'] ?? null);
        self::assertSame([], $accounts->getRelations());
        self::assertSame([], $accounts->getIndexFields());
        self::assertSame([], $this->grav['flex']->getInverseRelations('user-groups'));

        // Deleting a group leaves the accounts alone, as before.
        $this->grav['flex']->getDirectory('user-groups')->getObject('editors')->delete();
        self::assertSame(self::ACCOUNTS['alice'], file_get_contents($this->root . '/accounts/alice.yaml'));
        self::assertSame(self::ACCOUNTS['frank'], file_get_contents($this->root . '/accounts/frank.yaml'));
    }

    public function testTheAccountFormKeepsTheSelect(): void
    {
        // The account form that the API serves to Admin2 (and that Grav 2.2.42's editors render) is the select it
        // always was; only the Flex directory reads `groups` as a relation.
        $this->directories(null);
        $form = new \Grav\Common\Data\Blueprint('blueprints://user/account.yaml');
        $form->load()->init();
        self::assertSame('select', $form->schema()->get('groups')['type'] ?? null);
        self::assertArrayNotHasKey('to', $form->schema()->get('groups') ?? []);

        $accounts = $this->directories(null);
        self::assertSame('relation', $accounts->getBlueprint()->schema()->get('groups')['type'] ?? null);
        self::assertSame('user-groups', $accounts->getBlueprint()->schema()->get('groups')['to'] ?? null);
        self::assertSame(['groups'], array_keys($accounts->getRelations()));
    }
}
