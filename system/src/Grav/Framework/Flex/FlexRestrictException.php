<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use RuntimeException;
use Throwable;

/**
 * A Flex object can't be deleted: other objects point at it through a `restrict` relation, or the delete would change
 * more objects than one delete may. Thrown before anything is written. Code 409.
 */
class FlexRestrictException extends RuntimeException
{
    /** Objects point at the target (or at an object the delete would cascade to) through a `restrict` relation. */
    public const RESTRICTED = 'restricted';
    /** The delete would update or delete more than {@see FlexDeletePlan::MAX_WRITES} other objects. */
    public const TOO_LARGE = 'too_large';

    /**
     * @param string $message
     * @param array<int,array{relation:FlexRelation,keys:string[],count:int}> $blockers
     * @param string $reason
     * @param int $writes
     * @param Throwable|null $previous
     */
    public function __construct(string $message, private readonly array $blockers = [], private readonly string $reason = self::RESTRICTED, private readonly int $writes = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, 409, $previous);
    }

    /**
     * Every blocking relation in the delete: `[{ relation: FlexRelation, keys: string[], count: int }]`, where
     * `keys` are the source objects that still point at the target.
     *
     * @return array<int,array{relation:FlexRelation,keys:string[],count:int}>
     */
    public function getBlockers(): array
    {
        return $this->blockers;
    }

    /**
     * `restricted` or `too_large`.
     *
     * @return string
     */
    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * Number of other objects the delete would update or delete.
     *
     * @return int
     */
    public function getWrites(): int
    {
        return $this->writes;
    }
}
