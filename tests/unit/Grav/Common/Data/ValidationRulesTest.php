<?php

use Grav\Common\Data\Validation;

/**
 * Rules of a field which look at the whole value.
 */
class ValidationRulesTest extends \PHPUnit\Framework\TestCase
{
    public function testColorIsAcceptedWithThreeOrSixDigits(): void
    {
        self::assertTrue(Validation::typeColor('#fff', [], []));
        self::assertTrue(Validation::typeColor('#1A2b3C', [], []));

        foreach (['#', '#ff', '#ffff', '#fffff', '#fffffff', 'fff', '#ggg'] as $color) {
            self::assertFalse(Validation::typeColor($color, [], []), $color);
        }
    }

    public function testPatternHasToMatchTheWholeValueWithEachAlternative(): void
    {
        $pattern = '[a-z]+|[0-9]{4}';

        self::assertTrue(Validation::validatePattern('abc', $pattern));
        self::assertTrue(Validation::validatePattern('2026', $pattern));

        foreach (['abc!', '!2026', 'abc 1', '20261'] as $value) {
            self::assertFalse(Validation::validatePattern($value, $pattern), $value);
        }
    }

    public function testEveryJsonDocumentIsAccepted(): void
    {
        foreach (['{"a": 1}', '[1]', '{}', '[]', '0', 'false', 'null', '""'] as $json) {
            self::assertTrue(Validation::validateJson($json, true), $json);
        }

        foreach (['', '{', '[1,]', "{'a': 1}", 'abc'] as $json) {
            self::assertFalse(Validation::validateJson($json, true), $json);
        }

        self::assertFalse(Validation::validateJson(['[]'], true));
    }
}
