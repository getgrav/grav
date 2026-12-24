<?php

declare(strict_types=1);

namespace Extension;

use Codeception\Event\TestEvent;
use Codeception\Events;
use Codeception\Extension;
use Codeception\Test\TestCaseWrapper;
use PHPUnit\Framework\TestCase;
use ReflectionObject;
use ReflectionProperty;

/**
 * Releases user-defined test case properties after each test finishes so PHPUnit's
 * retained TestSuite tree does not pin hundreds of Grav/Pages/Flex/Twig instances
 * in memory until process exit.
 */
class TestMemoryReclaimer extends Extension
{
    public static array $events = [
        Events::TEST_END => 'afterTest',
    ];

    /** @var array<class-string, list<ReflectionProperty>> */
    private array $propertyCache = [];

    private int $counter = 0;

    public function afterTest(TestEvent $event): void
    {
        $test = $event->getTest();
        if ($test instanceof TestCaseWrapper) {
            $test = $test->getTestCase();
        }
        if (!$test instanceof TestCase) {
            return;
        }

        $class = $test::class;
        if (!isset($this->propertyCache[$class])) {
            $props = [];
            $ref = new ReflectionObject($test);
            do {
                $declaring = $ref->getName();
                if (str_starts_with($declaring, 'PHPUnit\\') || str_starts_with($declaring, 'Codeception\\')) {
                    break;
                }
                foreach ($ref->getProperties() as $prop) {
                    if ($prop->getDeclaringClass()->getName() !== $declaring || $prop->isStatic() || $prop->isReadOnly()) {
                        continue;
                    }
                    $type = $prop->getType();
                    if ($type === null || $type->allowsNull()) {
                        $props[] = $prop;
                    }
                }
            } while ($ref = $ref->getParentClass());

            $this->propertyCache[$class] = $props;
        }

        foreach ($this->propertyCache[$class] as $prop) {
            if ($prop->isInitialized($test)) {
                $prop->setValue($test, null);
            }
        }

        if (++$this->counter % 50 === 0) {
            gc_collect_cycles();
        }
    }
}
