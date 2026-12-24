<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex\Traits;

use Grav\Common\Data\Data;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Common\Utils;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;

/**
 * Implements basic ACL
 */
trait FlexAuthorizeTrait
{
    /**
     * Check if user is authorized for the action.
     *
     * Note: There are two deny values: denied (false), not set (null). This allows chaining multiple rules together
     * when the previous rules were not matched.
     *
     * To override the default behavior, please use isAuthorizedOverride().
     *
     * @param string $action
     * @param string|null $scope
     * @param UserInterface|null $user
     * @return bool|null
     * @final
     */
    public function isAuthorized(string $action, ?string $scope = null, ?UserInterface $user = null): ?bool
    {
        $action = $this->getAuthorizeAction($action);
        $scope ??= $this->getAuthorizeScope();

        $isMe = null === $user;
        if ($isMe) {
            $user = $this->getActiveUser();
        }

        if (null === $user) {
            return false;
        }

        // Finally authorize against given action.
        return $this->isAuthorizedOverride($user, $action, $scope, $isMe);
    }

    /**
     * Please override this method
     *
     * @param UserInterface $user
     * @param string $action
     * @param string $scope
     * @param bool $isMe
     * @return bool|null
     */
    protected function isAuthorizedOverride(UserInterface $user, string $action, string $scope, bool $isMe): ?bool
    {
        return $this->isAuthorizedAction($user, $action, $scope, $isMe);
    }

    /**
     * Check if user is authorized for the action.
     *
     * @param UserInterface $user
     * @param string $action
     * @param string $scope
     * @param bool $isMe
     * @return bool|null
     */
    protected function isAuthorizedAction(UserInterface $user, string $action, string $scope, bool $isMe): ?bool
    {
        // Check if the action has been denied in the flex type configuration.
        $directory = $this instanceof FlexDirectory ? $this : $this->getFlexDirectory();
        $config = $directory->getConfig();
        $allowed = $config->get("{$scope}.actions.{$action}") ?? $config->get("actions.{$action}") ?? true;
        if (false === $allowed) {
            return false;
        }

        // TODO: Not needed anymore with flex users, remove in 2.0.
        $auth = $user instanceof FlexObjectInterface ? null : $user->authorize('admin.super');
        if (true === $auth) {
            return true;
        }

        // Finally authorize the action.
        $rule = $this->getAuthorizeRule($scope, $action);
        $testScope = !$isMe ? 'test' : null;
        $authorized = $user->authorize($rule, $testScope);

        // A directory whose `flex.<type>` group was generated from its blueprint had no permissions of its own
        // before, so the generic `<scope>.flex-object.<action>` grant keeps working for it. Only while the
        // `flex.<type>` rule is unset: an explicit deny stays a deny. authorize() answers false for a denied
        // and for an unset rule alike, so the account's own ACL decides which one this is.
        if (true !== $authorized && method_exists($directory, 'getLegacyAuthorizeRule')
            && $this->isAuthorizeRuleUnset($user, $rule, $testScope)) {
            $legacy = $directory->getLegacyAuthorizeRule($scope, $action);
            if (null !== $legacy && true === $user->authorize($legacy, $testScope)) {
                return true;
            }
        }

        return $authorized;
    }

    /**
     * Whether neither the account nor one of its groups spells out the rule. When that cannot be told, the rule
     * counts as set, so a denial is never turned into a grant.
     *
     * @param UserInterface $user
     * @param string $rule
     * @param string|null $testScope
     * @return bool
     */
    private function isAuthorizeRuleUnset(UserInterface $user, string $rule, ?string $testScope): bool
    {
        // Flex accounts: the same ACL calls UserObject::authorize() makes.
        if (method_exists($user, 'authorizeExplicit')) {
            return null === $user->authorizeExplicit($rule, $testScope);
        }

        // Data accounts keep the maps in the account and in groups.<name>.access.
        if (!$user instanceof Data) {
            return false;
        }

        $access = $user->get('access');
        if (is_array($access) && null !== Utils::getDotNotation($access, $rule)) {
            return false;
        }

        // Only the groups UserTrait::authorize() reads: enabled ones, named by a string.
        $config = Grav::instance()['config'];
        foreach ((array)$user->get('groups') as $group) {
            if (is_string($group) && $config->get("groups.{$group}.enabled", true)
                && null !== $config->get("groups.{$group}.access.{$rule}")) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param UserInterface $user
     * @return bool|null
     * @deprecated 1.7 Not needed for Flex Users.
     */
    protected function isAuthorizedSuperAdmin(UserInterface $user): ?bool
    {
        // Action authorization includes super user authorization if using Flex Users.
        if ($user instanceof FlexObjectInterface) {
            return null;
        }

        return $user->authorize('admin.super');
    }

    /**
     * @param string $scope
     * @param string $action
     * @return string
     */
    protected function getAuthorizeRule(string $scope, string $action): string
    {
        if ($this instanceof FlexDirectory) {
            return $this->getAuthorizeRule($scope, $action);
        }

        return $this->getFlexDirectory()->getAuthorizeRule($scope, $action);
    }
}
