<?php

use Grav\Framework\Acl\Permissions;
use Grav\Framework\Acl\PermissionsReader;

/**
 * Permission types that use other types, and actions registered after their children (flex-objects#249).
 */
class PermissionsReaderTest extends \PHPUnit\Framework\TestCase
{
    /** A type that uses another type declared after it, the order flex-objects' permissions.yaml has. */
    private const TYPES = [
        'crudpl' => ['type' => 'crud', 'use' => ['crudp', 'crudl']],
        'crudp' => ['type' => 'crud', 'letters' => ['p' => ['action' => 'publish', 'label' => 'Publish']]],
        'crudl' => ['type' => 'crud', 'letters' => ['l' => ['action' => 'list', 'label' => 'List']]],
        'crud' => [
            'type' => 'compact',
            'letters' => [
                'c' => ['action' => 'create', 'label' => 'Create'],
                'r' => ['action' => 'read', 'label' => 'Read'],
                'u' => ['action' => 'update', 'label' => 'Update'],
                'd' => ['action' => 'delete', 'label' => 'Delete'],
            ],
        ],
        'default' => ['type' => 'access'],
    ];

    private static function children(?\Grav\Framework\Acl\Action $action): array
    {
        $names = array_keys($action ? $action->getChildren() : []);
        sort($names);

        return $names;
    }

    public function testTypeKeepsTheLettersOfATypeDeclaredAfterIt(): void
    {
        $actions = PermissionsReader::fromArray(['admin.things' => ['type' => 'crudl', 'label' => 'Things']], self::TYPES);

        self::assertSame(['create', 'delete', 'list', 'read', 'update'], self::children($actions['admin.things'] ?? null));
    }

    public function testTypeUsingTwoTypesGetsAllTheirLetters(): void
    {
        $actions = PermissionsReader::fromArray(['flex.books' => ['type' => 'crudpl', 'label' => 'Books']], self::TYPES);

        self::assertSame(['create', 'delete', 'list', 'publish', 'read', 'update'], self::children($actions['flex.books'] ?? null));
    }

    public function testTypesThatUseEachOtherDoNotFail(): void
    {
        $types = [
            'a' => ['type' => 'crud', 'use' => ['b'], 'letters' => ['x' => ['action' => 'x', 'label' => 'X']]],
            'b' => ['type' => 'crud', 'use' => ['a'], 'letters' => ['y' => ['action' => 'y', 'label' => 'Y']]],
        ] + self::TYPES;

        $actions = PermissionsReader::fromArray(['admin.loop' => ['type' => 'a', 'label' => 'Loop']], $types);

        self::assertArrayHasKey('admin.loop', $actions);
    }

    public function testActionRegisteredAfterItsChildrenKeepsThem(): void
    {
        $children = PermissionsReader::fromArray(['flex.books' => ['type' => 'crudpl', 'label' => 'Books']], self::TYPES);
        $section = PermissionsReader::fromArray(['flex' => ['type' => 'access', 'label' => 'Flex Directories']], self::TYPES);

        $permissions = new Permissions();
        $permissions->addActions($children);
        $permissions->addActions($section);

        $flex = $permissions->getActions()['flex'] ?? null;
        self::assertNotNull($flex);
        self::assertSame('Flex Directories', $flex->label);
        self::assertSame(['books'], self::children($flex));
        self::assertSame($flex, $permissions->getAction('flex.books')->getParent());
        self::assertSame(['create', 'delete', 'list', 'publish', 'read', 'update'], self::children($permissions->getAction('flex.books')));
    }

    public function testActionRegisteredAgainKeepsItsOwnChildOverTheOldOne(): void
    {
        $permissions = new Permissions();
        $permissions->addActions(PermissionsReader::fromArray(['admin.things' => ['type' => 'crud', 'label' => 'Old']], self::TYPES));
        $permissions->addActions(PermissionsReader::fromArray(['admin.things' => ['type' => 'crudl', 'label' => 'New']], self::TYPES));

        $things = $permissions->getAction('admin.things');
        self::assertSame('New', $things->label);
        self::assertSame(['create', 'delete', 'list', 'read', 'update'], self::children($things));
        self::assertSame($things, $things->getChild('read')->getParent());
    }
}
