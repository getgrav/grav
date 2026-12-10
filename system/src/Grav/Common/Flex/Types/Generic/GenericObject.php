<?php

declare(strict_types=1);

/**
 * @package    Grav\Common\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Flex\Types\Generic;

use Grav\Common\Flex\FlexObject;

/**
 * Class GenericObject
 * @package Grav\Common\Flex\Generic
 */
class GenericObject extends FlexObject
{
    /**
     * Searching `key` matches the object's key, as a storage that answers the search itself (a database) does.
     *
     * @param string $property
     * @param string $search
     * @param array|null $options
     * @return float
     */
    public function searchProperty(string $property, string $search, ?array $options = null): float
    {
        if ($property === 'key') {
            return $this->searchNestedProperty($property, $search, $options);
        }

        return parent::searchProperty($property, $search, $options);
    }
}
