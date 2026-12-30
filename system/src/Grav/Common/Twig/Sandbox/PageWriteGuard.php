<?php

/**
 * @package    Grav\Common\Twig\Sandbox
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Twig\Sandbox;

use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Twig\Node\LocalVariableNode;
use Grav\Common\Twig\Node\PageReadNode;
use Grav\Common\Twig\Node\PageWriteCaptureNode;
use Grav\Common\Twig\Node\PageWriteCheckNode;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\SandboxExtension;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Source;
use Twig\Template;

/**
 * Lets sandboxed content change only the page being rendered.
 *
 * Most page accessors are setters too: `page.title()` reads, `page.title('x')`
 * writes. The sandbox policy is asked about the name of a call, never its
 * arguments, so on its own it lets content write to any page it can reach
 * (`page.find('/x').header({...})`, an item of `page.collection()`). Those
 * writes change that page for the rest of the request, and through it its
 * permission checks and cached content.
 *
 * Every method call with arguments that compiles with sandbox checks has its
 * arguments passed through checkArguments() first, which refuses a setter
 * (SETTER_METHODS) on any page other than the one Twig::processPage() is
 * rendering. Trusted templates compile without sandbox checks, and so without
 * this call. The page is compared by identity: processPage() hands content
 * the same object it renders as `page`, while a page reached another way, or
 * a translation of it (which shares its folder), is another page.
 *
 * Registered next to the SandboxExtension. Being an extension of its own also
 * changes the compiled class names, so content compiled before it existed is
 * compiled again rather than reused from the cache.
 */
final class PageWriteGuard extends AbstractExtension implements NodeVisitorInterface
{
    /**
     * Page methods that change the page they are called on when given an
     * argument. Lowercase, as Twig resolves method names.
     */
    public const SETTER_METHODS = [
        'addcontentmeta', 'addforms', 'cachecontrol', 'content', 'copy', 'date', 'dateformat', 'etag',
        'expires', 'extension', 'filepath', 'folder', 'frontmatter', 'header', 'id', 'inherited', 'init',
        'language', 'lastmodified', 'maxcount', 'media', 'menu', 'metadata', 'modified', 'modifyheader',
        'modular', 'modulartwig', 'move', 'name', 'order', 'orderby', 'orderdir', 'ordermanual', 'parent',
        'path', 'process', 'publishdate', 'published', 'raw', 'rawmarkdown', 'rawroute', 'redirect',
        'routable', 'route', 'routealiases', 'routecanonical', 'save', 'setcontentmeta', 'setrawcontent',
        'setsummary', 'slug', 'ssl', 'taxonomy', 'template', 'templateformat', 'title', 'unpublishdate',
        'visible',
    ];

    /**
     * Page methods whose arguments only choose what to read. Not consulted at
     * runtime: it is here so that every page method taking arguments is
     * classified one way or the other (see PageWriteGuardTest).
     */
    public const READ_METHODS = [
        'adjacentsibling', 'ancestor', 'canonical', 'collection', 'evaluate', 'find', 'getblueprint',
        'getcontentmeta', 'inheritedfield', 'ispage', 'link', 'shouldprocess', 'summary',
        'translatedlanguages', 'untranslatedlanguages', 'url', 'value',
    ];

    /**
     * The keys content may read through value(), plus `header.*`. value() reads
     * by key, and other keys answer from what content may not call: `content`
     * and `frontmatter` are a page's raw source, and a Flex page answers any
     * stored property by name. Checked on every page, the rendered one too.
     */
    public const VALUE_KEYS = [
        'folder', 'header', 'media', 'media.audio', 'media.file', 'media.image', 'media.video', 'menu', 'name', 'order',
        'ordering', 'published', 'route', 'slug', 'visible',
    ];

    /**
     * Page members that answer with what a page says rather than where it is:
     * its body, its header and the fields read from them. Content reads them
     * on the pages being rendered and on pages anyone may open, never on a
     * page that is unpublished or has access rules (see mayRead()). A read by a
     * name known when the content compiles gives an empty value on such a page
     * (PageReadNode), so a listing skips it; a name only known at runtime
     * (`attribute(p, name)`) is refused by GravSecurityPolicy. Lowercase, as
     * Twig resolves method names; `header` and `taxonomy` are properties too.
     */
    public const PRIVATE_MEMBERS = ['content', 'header', 'metadata', 'summary', 'taxonomy', 'value'];

    /** @var list<PageInterface> */
    private static array $rendering = [];

    /** @var int */
    private int $count = 0;

    /**
     * Runs $render with $page as the page being rendered.
     *
     * @template T
     * @param callable(): T $render
     * @return T
     */
    public static function rendering(PageInterface $page, callable $render): mixed
    {
        self::$rendering[] = $page;
        try {
            return $render();
        } finally {
            array_pop(self::$rendering);
        }
    }

    /**
     * Whether content may read what $page says (PRIVATE_MEMBERS): it is one of
     * the pages being rendered, or a published page with no access rules, so
     * one anyone could open at its own URL.
     *
     * The answer never depends on who is viewing. Rendered content is cached
     * once for every visitor, so a page restricted to some of them is refused
     * to all of them. Access rules are read the way the Login plugin reads
     * them: the page's own `access`, and its parents' when
     * `plugins.login.parent_acl` is on.
     *
     * A module goes with the page that holds it: content of a module reads that
     * page and its other modules, and a module is read only where its page is.
     *
     * @param PageInterface|null $reader A page to count as being rendered.
     */
    public static function mayRead(PageInterface $page, ?PageInterface $reader = null): bool
    {
        foreach ($reader ? [...self::$rendering, $reader] : self::$rendering as $current) {
            for (; $current instanceof PageInterface; $current = self::moduleParent($current)) {
                if ($current === $page) {
                    return true;
                }
            }
        }

        // The page that holds a module answers for its own parents, and may be the one being rendered.
        $parent = self::moduleParent($page);

        return self::hasNoRules($page, $parent) && (null === $parent || self::mayRead($parent, $reader));
    }

    /**
     * Whether anyone can open $page at its own URL, whatever is being rendered.
     *
     * @see mayRead()
     */
    public static function isOpen(PageInterface $page): bool
    {
        $parent = self::moduleParent($page);

        return self::hasNoRules($page, $parent) && (null === $parent || self::isOpen($parent));
    }

    private static function hasNoRules(PageInterface $page, ?PageInterface $parent): bool
    {
        if (!$page->published()) {
            return false;
        }

        $parents = null === $parent && Grav::instance()['config']->get('plugins.login.parent_acl', false);
        for ($current = $page; $current instanceof PageInterface; $current = $parents ? $current->parent() : null) {
            $header = $current->header();
            if (!empty($header->access)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The page that holds $page when it is a module, by its folder name
     * (`_hero`, `01._hero`): isModule() is a flag content can set.
     */
    private static function moduleParent(PageInterface $page): ?PageInterface
    {
        return preg_match('/^(\d+\.)?_/', basename((string) $page->path())) ? $page->parent() : null;
    }

    /**
     * Compiled in front of a read of a PRIVATE_MEMBERS name in Twig that may
     * be sandboxed (see PageReadNode): false for a page sandboxed content may
     * not read, true for anything else and in a trusted template.
     *
     * @internal
     */
    public static function mayReadMember(Environment $env, Source $source, mixed $object): bool
    {
        if (!$object instanceof PageInterface
            || !$env->hasExtension(SandboxExtension::class)
            || !$env->getExtension(SandboxExtension::class)->isSandboxed($source)
        ) {
            return true;
        }

        return self::mayRead($object);
    }

    /**
     * What a read of $member gives on a page content may not read: empty, of
     * the member's kind, so a listing that prints it skips that page.
     *
     * @internal
     */
    public static function emptyMember(string $member): mixed
    {
        return match ($member) {
            'header' => new \stdClass(),
            'content', 'summary' => '',
            'metadata', 'taxonomy' => [],
            default => null,
        };
    }

    /**
     * Compiled in front of the arguments of a method call in sandboxed Twig.
     * Returns the arguments unchanged, or refuses a setter call on a page
     * other than the one being rendered.
     *
     * @internal
     */
    public static function checkArguments(Environment $env, Source $source, mixed $object, mixed $method, mixed $arguments, int $lineno): mixed
    {
        if ([] === $arguments || !$object instanceof PageInterface) {
            return $arguments;
        }

        // A name that is not a string is refused rather than turned into one here,
        // before the sandbox has checked its __toString().
        $method = \is_string($method) ? strtolower($method) : null;
        $value = 'value' === $method;
        if ($value) {
            $name = $arguments[0] ?? null;
            if (\is_string($name) && (\in_array($name, self::VALUE_KEYS, true) || str_starts_with($name, 'header.'))) {
                return $arguments;
            }
        } else {
            $key = array_key_last(self::$rendering);
            if (null !== $key && $object === self::$rendering[$key]) {
                return $arguments;
            }
            if (null !== $method && !\in_array($method, self::SETTER_METHODS, true)) {
                return $arguments;
            }
        }

        if (!$env->hasExtension(SandboxExtension::class) || !$env->getExtension(SandboxExtension::class)->isSandboxed($source)) {
            return $arguments;
        }

        $method ??= '(dynamic)';
        $error = new SecurityNotAllowedMethodError(
            $value
                ? 'Calling "value" method on a page is allowed only for header and page fields.'
                : sprintf('Calling "%s" method with arguments on a page other than the one being rendered is not allowed.', $method),
            $object::class,
            $method
        );
        $error->setSourceContext($source);
        $error->setTemplateLine($lineno);

        throw $error;
    }

    public function getNodeVisitors(): array
    {
        return [$this];
    }

    /**
     * @return array{}
     */
    public function getSandboxSignatureEntries(): array
    {
        return [];
    }

    public function shouldTraverse(Node $node, Environment $env): bool
    {
        // SandboxNodeVisitor (priority 0, before us at priority 10) sets sandbox_trusted_module
        // only when the module is trusted and has no sandbox tags, arrow functions, or embeds.
        return !($node instanceof ModuleNode && $node->hasAttribute('sandbox_trusted_module'));
    }

    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): ?Node
    {
        // The SandboxNodeVisitor marks the attribute access of a trusted template,
        // which then compiles without sandbox checks.
        if (!$node instanceof GetAttrExpression
            || $node->hasAttribute('sandbox_trusted')
            || Template::ARRAY_CALL === $node->getAttribute('type')
        ) {
            return $node;
        }

        // A read of what a page says, by a name known here: the page is checked
        // first and the read skipped, empty, when content may not read it. A
        // name only known at runtime is left to GravSecurityPolicy, which
        // refuses it instead.
        $read = null;
        $attribute = $node->getNode('attribute');
        if ($attribute instanceof ConstantExpression && \is_string($member = $attribute->getAttribute('value'))
            && \in_array($member = strtolower($member), self::PRIVATE_MEMBERS, true)
        ) {
            $read = '__grav_page_read_' . ++$this->count;
            $object = $node->getNode('node');
            $node->setNode('node', new LocalVariableNode($read, $node->getTemplateLine()));
        }

        $node = $this->checkWrites($node);

        return null === $read ? $node : new PageReadNode($node, $object, $read, $member, $node->getTemplateLine());
    }

    private function checkWrites(GetAttrExpression $node): GetAttrExpression
    {
        if (!$node->hasNode('arguments') || 0 === \count($arguments = $node->getNode('arguments'))) {
            return $node;
        }

        // The object and a dynamic method name are evaluated once, into locals the
        // check reads: PHP evaluates the object, the name and then the arguments.
        $object = '__grav_page_write_' . ++$this->count;
        $node->setNode('node', new PageWriteCaptureNode($node->getNode('node'), $object));

        $attribute = $node->getNode('attribute');
        if ($attribute instanceof ConstantExpression) {
            $check = new PageWriteCheckNode($arguments, $object, null, $attribute->getAttribute('value'), $node->getTemplateLine());
        } else {
            $method = '__grav_page_write_' . ++$this->count;
            $node->setNode('attribute', new PageWriteCaptureNode($attribute, $method));
            $check = new PageWriteCheckNode($arguments, $object, $method, null, $node->getTemplateLine());
        }

        $node->setNode('arguments', $check);

        return $node;
    }

    public function getPriority(): int
    {
        // After the sandbox's visitor (0), which marks trusted templates.
        return 10;
    }
}
