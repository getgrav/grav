<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex\Interfaces;

use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Framework\Flex\FlexStorageResult;

/**
 * A Flex storage that can answer queries itself (a database), so callers don't have to load the whole index.
 *
 * A directory whose storage implements this interface:
 * - loads one object, or a list of keys, from {@see FlexStorageInterface::getMetaData()} of those keys instead of the
 *   full index (the object key is the storage key, there is no separate storage key);
 * - asks {@see query()} first for backlinks (`referencedBy()`) and delete plans, and falls back to the full index
 *   when it returns null;
 * - takes its index entries from {@see FlexStorageInterface::getExistingKeys()}, which already carry the index fields;
 * - keeps its index and object caches in memory for the request only, since other servers may write the rows.
 *
 * Matching contract of {@see FlexStorageQuery} conditions:
 * - `eq` and `in` match a scalar value, or any item of a list, by string equality (`(string)$value === $filter`);
 *   a storage may also match boolean words (`true`, `yes`, `on`, `1`...) against boolean fields;
 * - `from` and `to` are inclusive bounds that compare numbers, or times (`strtotime()`) when either side isn't numeric;
 * - `contains` and the search are case-insensitive substring matches on string values;
 * - in `orderBy`, the names `key` and `storage_key` mean the object key and `storage_timestamp` the storage timestamp.
 *
 * A storage returns null rather than an approximate answer: anything it can't answer exactly (an unknown field, an
 * operator or option it doesn't support, a value too long for its columns) makes {@see query()} return null, and
 * the caller falls back to the in-memory path, which is always correct.
 *
 * @since 2.2.43
 */
interface FlexQueryableStorageInterface extends FlexStorageInterface
{
    /**
     * Keys matching the query, in order, or null when this storage can't answer it exactly (the caller falls back).
     *
     * @param FlexStorageQuery $query
     * @return FlexStorageResult|null
     */
    public function query(FlexStorageQuery $query): ?FlexStorageResult;

    /**
     * Stable identity of where the rows live (engine, database, table prefix and flex type, never credentials),
     * for cache keys.
     *
     * @return string
     */
    public function getStorageId(): string;
}
