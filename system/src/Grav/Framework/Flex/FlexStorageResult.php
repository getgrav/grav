<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

/**
 * What a {@see \Grav\Framework\Flex\Interfaces\FlexQueryableStorageInterface::query()} found.
 *
 * @since 2.2.43
 */
final class FlexStorageResult
{
    /**
     * @param list<string> $keys Matching keys in order, after offset and limit
     * @param int|null $total Matches before offset and limit, when the query asked for it
     */
    public function __construct(
        public readonly array $keys,
        public readonly ?int $total = null,
    ) {
    }
}
