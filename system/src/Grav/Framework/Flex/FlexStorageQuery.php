<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use Grav\Framework\Flex\Interfaces\FlexQueryableStorageInterface;

/**
 * A query for a {@see FlexQueryableStorageInterface}: conditions, a search, an order, a page and an optional key list.
 * See the interface for how each part matches.
 *
 * Callers build it only from what their own checks already allowed (field access, filterable fields, sortable
 * fields); the storage answers it or returns null.
 *
 * @since 2.2.43
 */
final class FlexStorageQuery
{
    /** Condition operators. */
    public const OPERATORS = ['eq', 'in', 'from', 'to', 'contains'];

    /**
     * @param list<array{field:string, op:'eq'|'in'|'from'|'to'|'contains', value:string|list<string>}> $conditions ANDed
     * @param string|null $search Search term; null or empty means no search
     * @param list<string> $searchFields ORed; empty means no search
     * @param array<string,mixed> $searchOptions the directory's `data.search.options`
     * @param array<string,'asc'|'desc'> $orderBy in priority order
     * @param int $offset
     * @param int|null $limit null means no limit
     * @param list<string>|null $keys restrict to these keys
     * @param bool $withTotal also count the matches before offset and limit
     */
    public function __construct(
        public readonly array $conditions = [],
        public readonly ?string $search = null,
        public readonly array $searchFields = [],
        public readonly array $searchOptions = [],
        public readonly array $orderBy = [],
        public readonly int $offset = 0,
        public readonly ?int $limit = null,
        public readonly ?array $keys = null,
        public readonly bool $withTotal = false,
    ) {
    }
}
