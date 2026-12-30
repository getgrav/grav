<?php

/**
 * @package    Grav\Common\Page
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Page;

use Grav\Common\File\CompiledMarkdownFile;
use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Twig\Sandbox\PageWriteGuard;
use Grav\Framework\Acl\Access;
use function is_array;
use function is_bool;

/**
 * What the `permissions` block of a page means for other pages that show it.
 *
 * The block says which user groups may read and edit a page in the admin. A
 * group that may not read a page could still name it in a page it can edit (a
 * collection, an included file, a form's `display` action) and read it there.
 * So a page that denies `read` to a group is shown only by a page that group
 * can't edit either, unless anyone may open it anyway.
 *
 * The answer never depends on who is viewing: it compares the two pages.
 */
final class PageReadRules
{
    /** Letters of a rule written as a string, as in PageAuthorsTrait::loadPermissions(). */
    private const RULES = ['c' => 'create', 'r' => 'read', 'u' => 'update', 'd' => 'delete', 'p' => 'publish', 'l' => 'list'];

    /**
     * Whether $reader may show $page: a visitor can open $page without signing in,
     * or everyone who is denied reading it is kept out of $reader too.
     */
    public static function mayShow(PageInterface $page, PageInterface $reader): bool
    {
        return PageWriteGuard::isOpen($page) || !self::isDenied($page, $reader);
    }

    /**
     * Whether $page denies `read` to someone who may read and edit $reader.
     *
     * An account can be in more than one group, and a grant on $reader itself wins over a denial
     * its parents give, so each denied group is also tried together with every other group named.
     */
    public static function isDenied(PageInterface $page, PageInterface $reader): bool
    {
        if ($page === $reader) {
            return false;
        }

        $chain = self::chain($page);
        $denied = self::groups($chain);
        if (!$denied) {
            return false;
        }

        $readerChain = self::chain($reader);
        $others = array_unique([...$denied, ...self::groups($readerChain)]);
        foreach ($denied as $group) {
            foreach ($others as $other) {
                // The authors of one page are not the authors of the other.
                $groups = $other === 'authors' ? [$group] : [$group, $other];
                if (false !== self::verdict($chain, $groups, 'read')) {
                    continue;
                }
                $groups = $group === 'authors' ? [$other] : [$group, $other];
                if (false !== self::verdict($readerChain, $groups, 'read') && false !== self::verdict($readerChain, $groups, 'update')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the page's own `permissions` deny `read` to any group.
     *
     * @internal
     */
    public static function hasDenial(PageInterface $page): bool
    {
        foreach (self::rules($page)['groups'] as $access) {
            if (false === $access->get('read')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rules of the page and of the parents it inherits from, closest first.
     *
     * @return list<array<string,Access>>
     */
    private static function chain(PageInterface $page): array
    {
        $chain = [];
        for ($current = $page; $current instanceof PageInterface; $current = $current->parent()) {
            $rules = self::rules($current);
            $chain[] = $rules['groups'];
            if (!$rules['inherit']) {
                break;
            }
        }

        return $chain;
    }

    /**
     * @return array{groups: array<string,Access>, inherit: bool}
     */
    private static function rules(PageInterface $page): array
    {
        $permissions = $page->root() ? self::rootPermissions($page) : ($page->header()->permissions ?? null);
        if (!is_array($permissions)) {
            return ['groups' => [], 'inherit' => true];
        }

        $config = Grav::instance()['config'];
        $groups = [];
        foreach (is_array($permissions['groups'] ?? null) ? $permissions['groups'] : [] as $group => $access) {
            // A disabled group has no say, as in PageAuthorsTrait::isAuthorizedByGroup().
            if ($config->get("groups.{$group}.enabled", true)) {
                $groups[(string)$group] = new Access($access, self::RULES);
            }
        }

        return ['groups' => $groups, 'inherit' => (bool)($permissions['inherit'] ?? true)];
    }

    /**
     * The rules every page inherits are kept in `root.md` in the pages folder. Only Flex pages load
     * that file, so it is read here, which also keeps an edit to it out of the cached page index.
     */
    private static function rootPermissions(PageInterface $page): mixed
    {
        $path = (string)$page->path();
        $file = $path . '/root.md';
        if ($path === '' || !is_file($file)) {
            return null;
        }

        return ((array)CompiledMarkdownFile::instance($file)->header())['permissions'] ?? null;
    }

    /**
     * Every group the rules name, and `defaults`, which applies to everyone who is signed in and
     * stands here for an account in none of the others. Empty when there are no rules.
     *
     * @param list<array<string,Access>> $chain
     * @return list<string>
     */
    private static function groups(array $chain): array
    {
        $groups = [];
        foreach ($chain as $rules) {
            $groups += $rules;
        }

        return $groups ? array_values(array_unique(['defaults', ...array_map('strval', array_keys($groups))])) : [];
    }

    /**
     * What the rules say to a member of $groups, as PageAuthorsTrait::isAuthorizedByGroup() reads them:
     * on each page a denial wins over a grant, and the parents are asked only when a page says neither.
     *
     * @param list<array<string,Access>> $chain
     * @param list<string> $groups
     */
    private static function verdict(array $chain, array $groups, string $action): ?bool
    {
        $groups = array_unique([...$groups, 'defaults']);
        foreach ($chain as $rules) {
            $verdict = null;
            foreach ($groups as $group) {
                $allowed = isset($rules[$group]) ? $rules[$group]->get($action) : null;
                if (is_bool($allowed)) {
                    $verdict = $allowed && $verdict !== false;
                }
            }
            if (null !== $verdict) {
                return $verdict;
            }
        }

        return null;
    }
}
