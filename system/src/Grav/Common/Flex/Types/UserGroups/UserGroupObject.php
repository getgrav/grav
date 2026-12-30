<?php

declare(strict_types=1);

/**
 * @package    Grav\Common\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Flex\Types\UserGroups;

use Grav\Common\Flex\FlexObject;
use Grav\Common\Grav;
use Grav\Common\User\Access;
use Grav\Common\User\Interfaces\UserGroupInterface;
use Grav\Common\User\Interfaces\UserInterface;
use RuntimeException;
use function in_array;
use function is_bool;

/**
 * Flex User Group
 *
 * @package Grav\Common\User
 *
 * @property string $groupname
 * @property Access $access
 */
class UserGroupObject extends FlexObject implements UserGroupInterface
{
    /** @var Access */
    protected $_access;
    /** @var array|null */
    protected $access;

    /**
     * @return array
     */
    public static function getCachedMethods(): array
    {
        return [
            'authorize' => false,
        ] + parent::getCachedMethods();
    }

    /**
     * {@inheritdoc}
     * @see FlexObject::refresh()
     */
    public function refresh(bool $keepMissing = false): bool
    {
        $refreshed = parent::refresh($keepMissing);
        if ($refreshed) {
            // Loading the access which was read again also replaces $this->_access, see offsetLoad_access().
            $this->getProperty('access');
        }

        return $refreshed;
    }

    /**
     * @return string
     */
    public function getTitle(): string
    {
        return $this->getProperty('readableName');
    }

    /**
     * Checks user authorization to the action.
     *
     * @param  string $action
     * @param  string|null $scope
     * @param  bool $super  False if the group may not fall back to its super user access.
     * @return bool|null
     */
    public function authorize(string $action, ?string $scope = null, bool $super = true): ?bool
    {
        if ($scope === 'test') {
            $scope = null;
        } elseif (!$this->getProperty('enabled', true)) {
            return null;
        }

        $access = $this->getAccess();

        $authorized = $access->authorize($action, $scope);
        if (is_bool($authorized)) {
            return $authorized;
        }

        return $super && $access->authorize('admin.super') ? true : null;
    }

    /**
     * Save user group
     *
     * @return static
     */
    public function save()
    {
        // Prevent overwriting an existing group, access map included, when a user who
        // is only allowed to create groups submits an already-taken group name. The
        // storage names the row after its key field (`groupname`) whenever the row has
        // one, so that is the key to check, not the key of the object.
        $storage = $this->getFlexDirectory()->getStorage();
        $oldKey = (string)($this->getMetaData()['storage_key'] ?? '');
        $newKey = (string)($this->getElement($storage->getKeyField()) ?? $this->getStorageKey());
        if ($newKey !== $oldKey && $storage->hasKey($newKey)) {
            throw new RuntimeException('User group with this name already exists');
        }

        // `access` and `enabled` are written by super admins only (`security@: admin.super`), so for anyone else
        // they are the values this object was read with. A super admin may have changed them since: save them as
        // they are stored now, not as they were read.
        $user = $this->getActiveUser();
        if ($oldKey !== '' && $user && $user->authenticated && !$this->actorHasSuperAccess($user, true)) {
            clearstatcache();
            $storage->getMetaData([$oldKey], true);
            $stored = $storage->readRows([$oldKey => null])[$oldKey] ?? [];
            foreach (['access', 'enabled'] as $property) {
                if (isset($stored[$property])) {
                    $this->setProperty($property, $stored[$property]);
                } else {
                    // Both the loaded value and the element it was loaded from.
                    $this->unsetObjectProperty($property);
                    $this->unsetArrayProperty($property);
                    if ($property === 'access') {
                        $this->_access = null;
                    }
                }
            }
        }

        return parent::save();
    }

    public static function groupNames(): array
    {
        $groups = [];
        $user_groups = Grav::instance()['user_groups'] ?? [];

        foreach ($user_groups as $key => $group) {
            $groups[$key] = $group->readableName ?: $key;
        }

        return $groups;
    }

    /**
     * @param UserInterface $user
     * @param string $action
     * @param string $scope
     * @param bool $isMe
     * @return bool|null
     */
    protected function isAuthorizedOverride(UserInterface $user, string $action, string $scope, bool $isMe): ?bool
    {
        // Managing groups does not reach the super-admin tier either: the line
        // UserObject::isAuthorizedOverride() holds for accounts would be worth
        // little if a user manager could switch off, re-permission or delete the
        // group its members are super-admins through. Read straight from the ACL,
        // so a group that is switched off is guarded the same as one that is on.
        // `create` is guarded as well, as it is for accounts: it is also asked of an
        // existing group (a create task posted to it) and of an unsaved one that
        // already carries a super access map (restored from a form flash).
        if (in_array($action, ['create', 'update', 'delete'], true)
            && $this->hasSuperAccess()
            && !$this->actorHasSuperAccess($user, $isMe)
        ) {
            return false;
        }

        // A denial in a group outranks what the member's other groups grant, see UserGroupCollection::authorize().
        // Deleting the group lifts it, which is as much a change of its members' access as writing `access` is.
        if ($action === 'delete' && $this->hasDenial() && !$this->actorHasSuperAccess($user, $isMe)) {
            return false;
        }

        return parent::isAuthorizedOverride($user, $action, $scope, $isMe);
    }

    /**
     * Whether the access map of this group grants super-admin access to its members.
     *
     * @return bool
     */
    protected function hasSuperAccess(): bool
    {
        $access = $this->getAccess();

        return $access->authorize('admin.super') === true || $access->authorize('api.super') === true;
    }

    /**
     * Whether the access map of this group denies something to its members.
     *
     * @return bool
     */
    protected function hasDenial(): bool
    {
        return in_array(false, $this->getAccess()->getAllActions(), true);
    }

    /**
     * Whether the actor is a super admin. Super-admin access has to be granted by name: a blanket grant of its
     * parent (`api: true`) does not make the actor a super admin here, as it doesn't in the API. A target's
     * super-admin access is read with inheritance, see hasSuperAccess(), so the guard errs towards protecting it.
     *
     * @param UserInterface $user
     * @param bool $isMe
     * @return bool
     */
    protected function actorHasSuperAccess(UserInterface $user, bool $isMe): bool
    {
        $scope = $isMe ? null : 'test';
        foreach (['admin.super', 'api.super'] as $rule) {
            if ($user->authorize($rule, $scope) === true && Access::isGrantedExplicitly($user, $rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Access
     */
    protected function getAccess(): Access
    {
        if (null === $this->_access) {
            $this->getProperty('access');
        }

        return $this->_access;
    }

    /**
     * @return array
     */
    protected function offsetLoad_access(mixed $value): array
    {
        if (!$value instanceof Access) {
            $value = new Access($value);
        }

        $this->_access = $value;

        return $value->jsonSerialize();
    }

    /**
     * @return array
     */
    protected function offsetPrepare_access(mixed $value): array
    {
        return $this->offsetLoad_access($value);
    }

    /**
     * @param array|null $value
     * @return array|null
     */
    protected function offsetSerialize_access(?array $value): ?array
    {
        return $value;
    }
}
