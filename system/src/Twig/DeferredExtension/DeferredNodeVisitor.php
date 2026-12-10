<?php

/**
 * This file is part of the rybakit/twig-deferred-extension package.
 *
 * (c) Eugene Leonovich <gen.work@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Twig\DeferredExtension;

use Twig\Environment;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;

final class DeferredNodeVisitor implements NodeVisitorInterface
{
    private $hasDeferred = false;

    public function shouldTraverse(Node $node, Environment $env): bool
    {
        if (!$node instanceof ModuleNode) {
            return true;
        }

        // Embedded templates have their own ModuleNodes; fall back to full traversal when present.
        if ($node->hasNode('embedded_templates') && \count($node->getNode('embedded_templates')) > 0) {
            return true;
        }

        if ($node->hasNode('blocks')) {
            foreach ($node->getNode('blocks') as $blockBody) {
                foreach ($blockBody as $blockNode) {
                    if ($blockNode instanceof DeferredBlockNode) {
                        $node->getNode('constructor_end')->setNode('deferred_initialize', new DeferredInitializeNode());
                        $node->getNode('display_end')->setNode('deferred_resolve', new DeferredResolveNode());
                        $node->getNode('class_end')->setNode('deferred_declare', new DeferredDeclareNode());
                        return false;
                    }
                }
            }
        }

        return false;
    }

    public function enterNode(Node $node, Environment $env) : Node
    {
        if (!$this->hasDeferred && $node instanceof DeferredBlockNode) {
            $this->hasDeferred = true;
        }

        return $node;
    }

    public function leaveNode(Node $node, Environment $env) : ?Node
    {
        if ($this->hasDeferred && $node instanceof ModuleNode) {
            $node->getNode('constructor_end')->setNode('deferred_initialize', new DeferredInitializeNode());
            $node->getNode('display_end')->setNode('deferred_resolve', new DeferredResolveNode());
            $node->getNode('class_end')->setNode('deferred_declare', new DeferredDeclareNode());
            $this->hasDeferred = false;
        }

        return $node;
    }

    public function getPriority() : int
    {
        return 0;
    }
}
