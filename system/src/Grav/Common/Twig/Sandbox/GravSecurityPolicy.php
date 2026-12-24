<?php

/**
 * @package    Grav\Common\Twig\Sandbox
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Twig\Sandbox;

use Grav\Common\Page\Interfaces\PageInterface;
use Twig\Sandbox\SecurityNotAllowedFilterError;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityNotAllowedPropertyError;
use Twig\Sandbox\SecurityNotAllowedTagError;
use Twig\Sandbox\SecurityNotAllowedTestError;
use Twig\Sandbox\SecurityPolicyInterface;

/**
 * Grav-flavoured Twig sandbox policy. Feature-compatible with Twig's built-in
 * `SecurityPolicy`, plus one extension: wildcard `'*'` in per-class method /
 * property allowlists means "any member". Intended for small, safe classes like
 * `stdClass` (used for page headers built from YAML — dynamic key set) and
 * plain-data wrappers whose properties carry no executable risk.
 */
final class GravSecurityPolicy implements SecurityPolicyInterface
{
    /** @var (callable(): self)|null */
    private $factory = null;

    /** @var self|null */
    private ?self $resolved = null;

    /**
     * @param list<string>                         $allowedTags
     * @param list<string>                         $allowedFilters
     * @param array<class-string, list<string>>    $allowedMethods
     * @param array<class-string, list<string>>    $allowedProperties
     * @param list<string>                         $allowedFunctions
     * @param list<string>|null                    $allowedTests     null leaves tests unrestricted
     */
    public function __construct(
        private array $allowedTags = [],
        private array $allowedFilters = [],
        private array $allowedMethods = [],
        private array $allowedProperties = [],
        private array $allowedFunctions = [],
        private ?array $allowedTests = null,
        private array $deniedMethods = [],
        private array $deniedProperties = [],
    ) {
    }

    /**
     * Create a lazy policy that defers building the allow/deny tables (and firing
     * `onBuildTwigSandboxPolicy`) until a sandboxed template actually runs a check.
     *
     * @param callable(): self $factory
     * @return self
     */
    public static function lazy(callable $factory): self
    {
        $policy = new self();
        $policy->factory = $factory;

        return $policy;
    }

    private function resolve(): self
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }
        if ($this->factory !== null) {
            $resolved = ($this->factory)();
            $this->factory = null;

            return $this->resolved = $resolved;
        }

        return $this;
    }

    /**
     * Twig 3.28 added the `$tests` argument, required from Twig 4.0.
     *
     * Grav has no allowlist for tests yet, so the default is to leave them unrestricted, which is
     * what the sandbox did before 3.28. Pass `$allowedTests` to the constructor to start enforcing.
     *
     * The one exception is `constant`: `x is constant('NAME')` compiles to PHP's constant() with a
     * name the template picks, which is the `constant` function behind a comparison. Without a list
     * of tests it is held to the function allowlist, so the two are granted or refused together.
     */
    public function checkSecurity($tags, $filters, $functions, array $tests = []): void
    {
        if ($this->factory !== null || $this->resolved !== null) {
            $this->resolve()->checkSecurity($tags, $filters, $functions, $tests);

            return;
        }

        foreach ($tests as $test) {
            $allowed = null !== $this->allowedTests
                ? in_array($test, $this->allowedTests, true)
                : 'constant' !== $test || in_array('constant', $this->allowedFunctions, true);
            if (!$allowed) {
                throw new SecurityNotAllowedTestError(sprintf('Test "%s" is not allowed.', $test), $test);
            }
        }

        foreach ($tags as $tag) {
            if (!in_array($tag, $this->allowedTags, true)) {
                throw new SecurityNotAllowedTagError(sprintf('Tag "%s" is not allowed.', $tag), $tag);
            }
        }

        foreach ($filters as $filter) {
            if (!in_array($filter, $this->allowedFilters, true)) {
                throw new SecurityNotAllowedFilterError(sprintf('Filter "%s" is not allowed.', $filter), $filter);
            }
        }

        foreach ($functions as $function) {
            if (!in_array($function, $this->allowedFunctions, true)) {
                throw new SecurityNotAllowedFunctionError(sprintf('Function "%s" is not allowed.', $function), $function);
            }
        }
    }

    public function checkMethodAllowed($obj, $method): void
    {
        if ($this->factory !== null || $this->resolved !== null) {
            $this->resolve()->checkMethodAllowed($obj, $method);

            return;
        }

        $method = strtolower($method);

        // Denials win, and are matched by type exactly as grants are, so a denial
        // cannot be undone by a mis-cased class key or by an allowlisted parent
        // class/interface the object also satisfies (e.g. denying Page\Media while
        // MediaCollectionInterface stays allowed).
        foreach ($this->deniedMethods as $class => $methods) {
            if ($obj instanceof $class && (in_array('*', $methods, true) || in_array($method, $methods, true))) {
                $denied = $obj::class;
                throw new SecurityNotAllowedMethodError(
                    sprintf('Calling "%s" method on a "%s" object is not allowed.', $method, $denied),
                    $denied,
                    $method
                );
            }
        }

        if ($obj instanceof PageInterface && in_array($method, PageWriteGuard::PRIVATE_MEMBERS, true) && !PageWriteGuard::mayRead($obj)) {
            throw new SecurityNotAllowedMethodError(
                sprintf('Calling "%s" method on a page that is unpublished or has access rules is not allowed.', $method),
                $obj::class,
                $method
            );
        }

        foreach ($this->allowedMethods as $class => $methods) {
            if ($obj instanceof $class && (in_array('*', $methods, true) || in_array($method, $methods, true))) {
                return;
            }
        }

        $class = $obj::class;
        throw new SecurityNotAllowedMethodError(
            sprintf('Calling "%s" method on a "%s" object is not allowed.', $method, $class),
            $class,
            $method
        );
    }

    /**
     * True when $obj is an instance of any class in the method allowlist — i.e.
     * a type sandboxed content is permitted to interact with at all. The
     * dump/serialize filter guards (print_r, json_encode, yaml_encode, string)
     * use this to refuse objects that bypass the member gate by serializing PHP
     * state directly. Note: when `security.twig_content.config_access` is off,
     * the raw `Config`/`Data` entries are stripped in
     * Security::buildTwigSandboxPolicy(), so this returns false for them — only
     * the redacting SandboxConfig facade stays allowed. (GHSA-mc5q-6hpj-rp7j)
     */
    public function isClassAllowed(object $obj): bool
    {
        if ($this->factory !== null || $this->resolved !== null) {
            return $this->resolve()->isClassAllowed($obj);
        }

        foreach (array_keys($this->allowedMethods) as $class) {
            if ($obj instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public function checkPropertyAllowed($obj, $property): void
    {
        if ($this->factory !== null || $this->resolved !== null) {
            $this->resolve()->checkPropertyAllowed($obj, $property);

            return;
        }

        foreach ($this->deniedProperties as $class => $properties) {
            $props = is_array($properties) ? $properties : [$properties];
            if ($obj instanceof $class && (in_array('*', $props, true) || in_array($property, $props, true))) {
                $denied = $obj::class;
                throw new SecurityNotAllowedPropertyError(
                    sprintf('Calling "%s" property on a "%s" object is not allowed.', $property, $denied),
                    $denied,
                    $property
                );
            }
        }

        if ($obj instanceof PageInterface && in_array(strtolower((string) $property), PageWriteGuard::PRIVATE_MEMBERS, true) && !PageWriteGuard::mayRead($obj)) {
            throw new SecurityNotAllowedPropertyError(
                sprintf('Calling "%s" property on a page that is unpublished or has access rules is not allowed.', $property),
                $obj::class,
                (string) $property
            );
        }

        foreach ($this->allowedProperties as $class => $properties) {
            $props = is_array($properties) ? $properties : [$properties];
            if ($obj instanceof $class && (in_array('*', $props, true) || in_array($property, $props, true))) {
                return;
            }
        }

        $class = $obj::class;
        throw new SecurityNotAllowedPropertyError(
            sprintf('Calling "%s" property on a "%s" object is not allowed.', $property, $class),
            $class,
            $property
        );
    }
}
