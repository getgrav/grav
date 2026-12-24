<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use Grav\Common\Grav;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use RocketTheme\Toolbox\Event\Event;
use RuntimeException;
use Throwable;
use function count;

/**
 * What deleting a Flex object does to the objects that point at it, worked out before anything is written.
 *
 * For every relation pointing at the object's type (hidden ones included), the referring objects are found by the
 * source storage when it answers queries itself (a database), else with an index-only `filterBy()`:
 * - `cascade`: they are deleted too, and their own referrers are planned the same way (a visited set stops data
 *   cycles and self relations);
 * - `restrict`: they block the delete;
 * - `nullify`: the key is removed from them (multiple relation) or the field is cleared (single relation).
 *
 * Objects the plan deletes never block it and are never updated. {@see execute()} throws
 * {@see FlexRestrictException} before any write when anything blocks or when more than {@see MAX_WRITES} other
 * objects would change (a block is reported even when the plan is also too large). Otherwise it saves the nullified
 * objects, then deletes the cascaded ones, each only after every object pointing at it; the object itself is deleted
 * by its own `delete()` afterwards, so no step leaves a key pointing at a deleted object.
 *
 * `FlexObject::delete()` runs the plan; this class is also how a caller (the API) checks a delete before running it.
 * Core delete plans don't check permissions; callers (the plugin API) do.
 *
 * Running a plan fires `onFlexDeletePlan` (`plan`, `object`) once, before anything is written, so a listener (the
 * flex-objects trash) can see the whole delete with {@see getDeletes()} and {@see getNullifies()}. Cascaded deletes
 * don't plan again, so they don't fire it.
 */
final class FlexDeletePlan
{
    /** Most objects one delete may update or delete besides the object itself. */
    public const MAX_WRITES = 500;

    /** @var array<string,true> Objects being deleted by a running plan: their own delete() doesn't plan again. */
    private static array $running = [];

    /** @var array<string,array{type:string,key:string,depth:int}> Objects to delete, the object itself first. */
    private array $deletes = [];
    /** @var array<string,array<string,true>> Objects to delete: `[id => [id of an object pointing at it => true]]`. */
    private array $referrers = [];
    /** @var array<string,array{type:string,key:string,changes:array<string,string[]>}> Objects to update. */
    private array $nullifies = [];
    /** @var array<string,array{relation:FlexRelation,keys:array<string,string>,more?:int}> `more`: blockers past the keys read. */
    private array $blockers = [];
    /** @var array<string,array{relation:FlexRelation,keys:array<string,string>}> */
    private array $nullified = [];
    /** @var array<string,array{relation:FlexRelation,keys:array<string,string>}> */
    private array $cascaded = [];
    private bool $tooLarge = false;

    /**
     * @param FlexObjectInterface $object
     * @param Flex|null $flex
     */
    private function __construct(private readonly FlexObjectInterface $object, private readonly ?Flex $flex)
    {
    }

    /**
     * Plan the delete of an object. Reads indexes only, writes nothing.
     *
     * @param FlexObjectInterface $object
     * @return self
     */
    public static function create(FlexObjectInterface $object): self
    {
        $grav = Grav::instance();
        $flex = isset($grav['flex']) ? $grav['flex'] : null;
        $plan = new self($object, $flex instanceof Flex ? $flex : null);
        $plan->build();

        return $plan;
    }

    /**
     * Whether the object is being deleted by a running plan (a cascade), so its own delete must not plan again.
     *
     * @param FlexObjectInterface $object
     * @return bool
     */
    public static function isRunning(FlexObjectInterface $object): bool
    {
        return isset(self::$running[static::id($object->getFlexType(), (string)$object->getKey())]);
    }

    /**
     * @return FlexObjectInterface
     */
    public function getObject(): FlexObjectInterface
    {
        return $this->object;
    }

    /**
     * @return bool True when a `restrict` relation blocks the delete.
     */
    public function isBlocked(): bool
    {
        return (bool)$this->blockers;
    }

    /**
     * @return bool True when the delete would change more than {@see MAX_WRITES} other objects.
     */
    public function isTooLarge(): bool
    {
        return $this->tooLarge;
    }

    /**
     * Number of other objects the delete updates (nullify) or deletes (cascade). When planning stopped early because
     * the plan grew past {@see MAX_WRITES}, this is the count reached so far.
     *
     * @return int
     */
    public function getWriteCount(): int
    {
        return count($this->nullifies) + count($this->deletes) - 1;
    }

    /**
     * Objects that block the delete, per relation: `[{ relation: FlexRelation, keys: string[], count: int }]`.
     *
     * @return array<int,array{relation:FlexRelation,keys:string[],count:int}>
     */
    public function getBlockers(): array
    {
        return static::summary($this->blockers);
    }

    /**
     * Objects the delete updates, per relation, in the same format as {@see getBlockers()}.
     *
     * @return array<int,array{relation:FlexRelation,keys:string[],count:int}>
     */
    public function getNullified(): array
    {
        return static::summary($this->nullified);
    }

    /**
     * Objects the delete also deletes, per relation, in the same format as {@see getBlockers()}.
     *
     * @return array<int,array{relation:FlexRelation,keys:string[],count:int}>
     */
    public function getCascaded(): array
    {
        return static::summary($this->cascaded);
    }

    /**
     * Every object the delete removes, the object itself first (depth 0), then the cascaded ones with their depth in
     * the cascade (1 for the objects pointing at the object itself, and so on).
     *
     * @return list<array{type:string,key:string,depth:int}>
     * @since 2.2.43
     */
    public function getDeletes(): array
    {
        return array_values($this->deletes);
    }

    /**
     * Every object the delete updates, with the keys removed from each of its relations
     * (`changes: [relation name => removed keys]`).
     *
     * @return list<array{type:string,key:string,changes:array<string,list<string>>}>
     * @since 2.2.43
     */
    public function getNullifies(): array
    {
        return array_values($this->nullifies);
    }

    /**
     * Throw if the delete can't go ahead, without writing anything.
     *
     * @return void
     * @throws FlexRestrictException
     */
    public function check(): void
    {
        if ($this->blockers) {
            $label = $this->object->getFlexDirectory()->getObjectLabel($this->object);

            throw new FlexRestrictException(sprintf("%s can't be deleted while other items point to it.", $label), $this->getBlockers(), FlexRestrictException::RESTRICTED, max(0, $this->getWriteCount()));
        }

        if ($this->tooLarge) {
            $label = $this->object->getFlexDirectory()->getObjectLabel($this->object);

            throw new FlexRestrictException(sprintf("%s can't be deleted: it would change more than %d other items.", $label, self::MAX_WRITES), [], FlexRestrictException::TOO_LARGE, $this->getWriteCount());
        }
    }

    /**
     * Apply the writes the delete needs: save the nullified objects (one write per directory, with
     * {@see FlexDirectory::saveObjects()}), then delete the cascaded ones, deepest first. The object itself is not
     * deleted here; its own `delete()` does that afterwards.
     *
     * When a step fails, nothing else is written and a RuntimeException names the steps done and the one that
     * failed; the object itself stays, and deleting it again finishes the job.
     *
     * @return void
     * @throws FlexRestrictException When the delete is blocked or too large (nothing is written).
     * @throws RuntimeException When a step fails.
     */
    public function execute(): void
    {
        $this->check();

        // Once per top-level delete, before anything is written: cascades don't plan (or run a plan) again.
        $grav = Grav::instance();
        if (isset($grav['events'])) {
            $grav->fireEvent('onFlexDeletePlan', new Event(['plan' => $this, 'object' => $this->object]));
        }

        if (!$this->flex || count($this->deletes) + count($this->nullifies) <= 1) {
            return;
        }

        $ids = array_keys($this->deletes);
        foreach ($ids as $id) {
            self::$running[$id] = true;
        }

        // Every directory the plan writes to rebuilds its index once at the end, not after every write.
        $directories = [];
        foreach (array_merge(array_values($this->nullifies), array_slice($this->deletes, 1)) as $entry) {
            $directory = $this->flex->getDirectory($entry['type']);
            if ($directory && !isset($directories[$entry['type']])) {
                $directories[$entry['type']] = $directory;
                $directory->deferIndexReload(true);
            }
        }

        $done = [];
        $step = '';
        try {
            // All objects the plan writes, one batch per directory, before anything is written.
            $objects = $this->loadObjects();

            // The nullified objects of each directory are saved together, with one storage write per directory.
            $changed = [];
            foreach ($this->nullifies as $id => $entry) {
                $directory = $directories[$entry['type']] ?? null;
                $object = $objects[$id] ?? null;
                if (null === $directory || null === $object) {
                    continue;
                }

                $touched = false;
                foreach ($entry['changes'] as $name => $removed) {
                    $relation = $directory->getRelation($name);
                    if (null === $relation) {
                        continue;
                    }
                    $stored = $object->getNestedProperty($relation->field);
                    $current = FlexRelation::keysFromValue($stored, $relation->multiple);
                    // Only keys the delete removes are cleared: a value changed since the plan was made stays.
                    if (!array_intersect($current, $removed)) {
                        continue;
                    }
                    $keys = $relation->multiple ? array_values(array_diff($current, $removed)) : [];
                    if ($keys) {
                        // A value stored as a comma string stays a string, so code that reads only lists (such as
                        // account group checks) sees the same kind of value as before the delete.
                        $object->setNestedProperty($relation->field, is_string($stored) ? implode(', ', $keys) : $keys);
                    } else {
                        $object->unsetNestedProperty($relation->field);
                    }
                    $touched = true;
                }
                if ($touched) {
                    $changed[$entry['type']][$id] = $object;
                }
            }
            foreach ($changed as $type => $list) {
                $names = array_keys($list);
                $step = 'update ' . implode(', ', array_slice($names, 0, 10)) . (count($names) > 10 ? sprintf(' and %d more', count($names) - 10) : '');
                $directories[$type]->saveObjects($list);
                $done[] = $step;
            }

            foreach ($this->deleteOrder() as $id) {
                $step = "delete {$id}";
                $object = $objects[$id] ?? null;
                if (null !== $object) {
                    $object->delete();
                }
                $done[] = $step;
            }
        } catch (Throwable $e) {
            $message = sprintf(
                'Flex: deleting %s stopped at "%s" (%s). Done before it: %s. %s was not deleted; deleting it again finishes the job.',
                $ids[0],
                $step,
                $e->getMessage(),
                $done ? implode(', ', $done) : 'nothing',
                $ids[0]
            );

            $grav = Grav::instance();
            if (isset($grav['log'])) {
                $grav['log']->error($message);
            }

            throw new RuntimeException($message, 500, $e);
        } finally {
            foreach ($ids as $id) {
                unset(self::$running[$id]);
            }
            foreach ($directories as $directory) {
                try {
                    $directory->deferIndexReload(false);
                } catch (Throwable $e) {
                    // The index is a cache of the storage, rebuilt on its next load; as in save() and delete().
                    $grav = Grav::instance();
                    if (isset($grav['debugger'])) {
                        $grav['debugger']->addException($e);
                    }
                }
            }
        }
    }

    /**
     * Load the objects the plan updates or deletes (not the object itself), one batch per directory.
     *
     * @return array<string,FlexObjectInterface>
     */
    private function loadObjects(): array
    {
        $byType = [];
        foreach ($this->nullifies as $id => $entry) {
            $byType[$entry['type']][$entry['key']] = $id;
        }
        foreach (array_slice($this->deletes, 1, null, true) as $id => $entry) {
            $byType[$entry['type']][$entry['key']] = $id;
        }

        $objects = [];
        foreach ($byType as $type => $list) {
            $directory = $this->flex?->getDirectory($type);
            if (null === $directory) {
                continue;
            }
            $collection = $directory->getIndex(array_map('strval', array_keys($list)), 'key')->getCollection();
            foreach ($collection as $key => $object) {
                $id = $list[(string)$key] ?? null;
                if (null !== $id && $object instanceof FlexObjectInterface) {
                    // A frontend request in another language loads translated objects, which never write shared
                    // fields (relations) and can't be deleted: the plan writes the base objects.
                    $objects[$id] = $object instanceof FlexObject ? $object->getTranslationBase() : $object;
                }
            }
        }

        return $objects;
    }

    /**
     * The cascaded objects in the order they are deleted: every object after all the objects of the plan that point
     * at it (a depth-first walk from the object itself; a cycle is cut where it closes). The object itself is not
     * in the list, its own `delete()` runs last.
     *
     * @return string[]
     */
    private function deleteOrder(): array
    {
        $root = array_key_first($this->deletes);
        if (null === $root) {
            return [];
        }

        $order = [];
        $state = [$root => 1];
        $stack = [[$root, array_keys($this->referrers[$root] ?? [])]];
        while ($stack) {
            $top = count($stack) - 1;
            $next = array_shift($stack[$top][1]);
            if (null === $next) {
                // Everything pointing at this object is ordered before it.
                $order[] = $stack[$top][0];
                array_pop($stack);
                continue;
            }
            if (isset($state[$next]) || !isset($this->deletes[$next])) {
                continue;
            }
            $state[$next] = 1;
            $stack[] = [$next, array_keys($this->referrers[$next] ?? [])];
        }

        // Objects the walk didn't reach (none, as every cascaded object points at one being deleted).
        foreach (array_keys($this->deletes) as $id) {
            if (!isset($state[$id])) {
                array_unshift($order, $id);
            }
        }

        return array_values(array_filter($order, static fn(string $id): bool => $id !== $root));
    }

    /**
     * @return void
     */
    private function build(): void
    {
        $type = $this->object->getFlexType();
        $key = (string)$this->object->getKey();
        $this->deletes[static::id($type, $key)] = ['type' => $type, 'key' => $key, 'depth' => 0];
        if (!$this->flex || $key === '') {
            return;
        }

        // Pass 1: everything the delete cascades to, up to one past the limit.
        $queue = [static::id($type, $key)];
        while ($queue && !$this->tooLarge) {
            $currentId = array_shift($queue);
            $current = $this->deletes[$currentId];
            foreach ($this->flex->getRelationsTo($current['type']) as $relation) {
                if ($relation->onDelete !== 'cascade') {
                    continue;
                }
                [$found, $more] = $this->referrers($relation, $current['key']);
                if ($more > 0) {
                    // More referrers than the limit: each is deleted or already is, so the plan is too large.
                    $this->tooLarge = true;
                }
                foreach ($found as $referrer) {
                    $id = static::id($relation->sourceType, $referrer);
                    $this->referrers[$currentId][$id] = true;
                    if (isset($this->deletes[$id])) {
                        continue;
                    }
                    $this->deletes[$id] = ['type' => $relation->sourceType, 'key' => $referrer, 'depth' => $current['depth'] + 1];
                    $this->add($this->cascaded, $relation, $referrer);
                    $queue[] = $id;
                    if (count($this->deletes) - 1 > self::MAX_WRITES) {
                        $this->tooLarge = true;
                        break 2;
                    }
                }
            }
        }

        // Pass 2: what blocks it and what gets cleared. Objects being deleted are neither, but they are deleted
        // before the objects they point at. Blockers are always looked for, so a blocked delete is reported as
        // blocked even when it is also too large; updates stop being collected past the limit.
        foreach ($this->deletes as $currentId => $current) {
            foreach ($this->flex->getRelationsTo($current['type']) as $relation) {
                if ($relation->onDelete === 'cascade') {
                    continue;
                }
                [$found, $more] = $this->referrers($relation, $current['key']);
                if ($more > 0 && $relation->onDelete === 'restrict') {
                    // Only the first keys are read; the count still covers every blocker.
                    $group = "{$relation->sourceType}/{$relation->name}";
                    $this->blockers[$group] ??= ['relation' => $relation, 'keys' => []];
                    $this->blockers[$group]['more'] = ($this->blockers[$group]['more'] ?? 0) + $more;
                }
                foreach ($found as $referrer) {
                    $id = static::id($relation->sourceType, $referrer);
                    if (isset($this->deletes[$id])) {
                        $this->referrers[$currentId][$id] = true;
                        continue;
                    }
                    if ($relation->onDelete === 'restrict') {
                        $this->add($this->blockers, $relation, $referrer);
                    } elseif (!$this->tooLarge) {
                        $this->nullifies[$id] ??= ['type' => $relation->sourceType, 'key' => $referrer, 'changes' => []];
                        $this->nullifies[$id]['changes'][$relation->name][] = $current['key'];
                        $this->add($this->nullified, $relation, $referrer);
                        if ($this->getWriteCount() > self::MAX_WRITES) {
                            $this->tooLarge = true;
                        }
                    }
                }
                if ($more > 0 && $relation->onDelete !== 'restrict') {
                    // Each referrer is cleared or deleted, so more than the limit makes the plan too large.
                    $this->tooLarge = true;
                }
            }
        }
    }

    /**
     * Keys of the source objects whose relation field holds the key, at most one past {@see MAX_WRITES}, and how many
     * more there are: asked of the source storage when it answers queries itself, else read from the source index
     * (index-only when the field is an index field).
     *
     * @param FlexRelation $relation
     * @param string $key
     * @return array{0: string[], 1: int}
     */
    private function referrers(FlexRelation $relation, string $key): array
    {
        $source = $this->flex?->getDirectory($relation->sourceType);
        if (null === $source) {
            return [[], 0];
        }

        $limit = self::MAX_WRITES + 1;
        $conditions = [['field' => $relation->field, 'op' => 'eq', 'value' => $key]];
        $index = $source->queryIndex(new FlexStorageQuery($conditions, limit: $limit, withTotal: true));
        if (null !== $index) {
            $keys = array_map('strval', $index->getKeys());
            $total = $index instanceof FlexIndex ? $index->getQueryTotal() : null;

            return [$keys, max(0, ($total ?? count($keys)) - count($keys))];
        }

        $keys = array_map('strval', $source->getIndex()->filterBy([$relation->field => $key])->getKeys());

        return [array_slice($keys, 0, $limit), max(0, count($keys) - $limit)];
    }

    /**
     * @param array $list
     * @param FlexRelation $relation
     * @param string $key
     * @return void
     */
    private function add(array &$list, FlexRelation $relation, string $key): void
    {
        $group = "{$relation->sourceType}/{$relation->name}";
        $list[$group] ??= ['relation' => $relation, 'keys' => []];
        $list[$group]['keys'][$key] = $key;
    }

    /**
     * @param array<string,array{relation:FlexRelation,keys:array<string,string>}> $list
     * @return array<int,array{relation:FlexRelation,keys:string[],count:int}>
     */
    private static function summary(array $list): array
    {
        $summary = [];
        foreach ($list as $group) {
            $keys = array_values($group['keys']);
            $summary[] = ['relation' => $group['relation'], 'keys' => $keys, 'count' => count($keys) + ($group['more'] ?? 0)];
        }

        return $summary;
    }

    /**
     * @param string $type
     * @param string $key
     * @return string
     */
    private static function id(string $type, string $key): string
    {
        return "{$type}/{$key}";
    }
}
