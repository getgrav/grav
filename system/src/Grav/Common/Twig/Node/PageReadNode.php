<?php

/**
 * @package    Grav\Common\Twig\Node
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Twig\Node;

use Grav\Common\Twig\Sandbox\PageWriteGuard;
use Twig\Compiler;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Node;

/**
 * Reading what a page says (PageWriteGuard::PRIVATE_MEMBERS) in Twig that may
 * be sandboxed:
 * the object is evaluated once into a local, and the attribute is read only
 * when PageWriteGuard::mayRead() allows it. Otherwise the expression is an
 * empty value of the member's kind, so a listing skips the page quietly.
 *
 * @internal
 */
final class PageReadNode extends AbstractExpression
{
    /**
     * @param Node   $read   The attribute access, its object replaced by a read of $var.
     * @param Node   $object The object expression.
     * @param string $var    The local the object is evaluated into.
     * @param string $member The member name, lowercase.
     */
    public function __construct(Node $read, Node $object, string $var, string $member, int $lineno)
    {
        parent::__construct(['read' => $read, 'object' => $object], ['var' => $var, 'member' => $member], $lineno);
    }

    public function compile(Compiler $compiler): void
    {
        $compiler
            ->raw('(\\' . PageWriteGuard::class . '::mayReadMember($this->env, $this->source, ($' . $this->getAttribute('var') . ' = ')
            ->subcompile($this->getNode('object'))
            ->raw(')) ? ')
            ->subcompile($this->getNode('read'))
            ->raw(' : \\' . PageWriteGuard::class . '::emptyMember(')
            ->repr($this->getAttribute('member'))
            ->raw('))')
        ;
    }
}
