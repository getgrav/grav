<?php

/**
 * @package    Grav\Common\Twig\Node
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Twig\Node;

use Twig\Compiler;
use Twig\Node\Expression\AbstractExpression;

/**
 * Reads a PHP local set earlier in the same compiled expression
 * (see PageReadNode).
 *
 * @internal
 */
final class LocalVariableNode extends AbstractExpression
{
    public function __construct(string $var, int $lineno)
    {
        parent::__construct([], ['var' => $var], $lineno);
    }

    public function compile(Compiler $compiler): void
    {
        $compiler->raw('$' . $this->getAttribute('var'));
    }
}
