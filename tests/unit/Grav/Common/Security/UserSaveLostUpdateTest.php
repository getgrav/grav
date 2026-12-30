<?php

use Codeception\Util\Fixtures;
use Grav\Common\Data\Blueprint;
use Grav\Common\File\CompiledYamlFile;
use Grav\Common\Grav;
use Grav\Common\Session;
use Grav\Common\User\DataUser\User;
use Grav\Common\User\DataUser\UserCollection;

/**
 * Class UserSaveLostUpdateTest
 *
 * DataUser\User::save() writes the whole account the way the object knows it. An object which was
 * loaded before somebody else saved or removed the account (a self-service save which is still
 * hashing its password while a super admin disables, demotes or deletes the account) must not put
 * the old account back.
 */
class UserSaveLostUpdateTest extends \PHPUnit\Framework\TestCase
{
    private const ACCOUNT = [
        'state' => 'enabled',
        'fullname' => 'Page Editor',
        'hashed_password' => 'old-hash',
        'access' => ['api' => ['pages' => ['write' => true]]],
    ];

    /** @var Grav */
    private $grav;
    /** @var string */
    private $root;
    /** @var string */
    private $path;

    protected function setUp(): void
    {
        $grav = Fixtures::get('grav');
        /** @var Grav $grav */
        $grav();

        $this->grav = Grav::instance();
        $this->root = sys_get_temp_dir() . '/grav-user-lost-update-' . bin2hex(random_bytes(4));
        $this->path = $this->root . '/editor.yaml';
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        CompiledYamlFile::instance($this->path)->free();
        TestFolder::delete($this->root);
    }

    /** What UserCollection::load() does, in a request of its own. */
    private function load(): User
    {
        $file = CompiledYamlFile::instance($this->path);
        $user = new User((array)$file->content() + ['username' => 'editor'], new Blueprint('user/account'));
        $user->file($file);
        $file->free();

        return $user;
    }

    private function stored(): array
    {
        $file = CompiledYamlFile::instance($this->path);
        $content = (array)$file->content();
        $file->free();

        return $content;
    }

    public function testObjectLoadedBeforeALockOutDoesNotUndoIt(): void
    {
        $this->load()->update(self::ACCOUNT)->save();

        $own = $this->load();
        $admin = $this->load();

        $admin->set('state', 'disabled');
        $admin->undef('access');
        $admin->save();

        $own->set('password', 'Editor-pass-1');
        try {
            $own->save();
            self::fail('save() wrote an object which is older than the stored account');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('has been changed', $e->getMessage());
        }

        $stored = $this->stored();
        self::assertSame('disabled', $stored['state']);
        self::assertSame('old-hash', $stored['hashed_password']);
        self::assertArrayNotHasKey('access', $stored);
    }

    public function testObjectOfARemovedAccountDoesNotBringItBack(): void
    {
        $this->load()->update(self::ACCOUNT)->save();

        $own = $this->load();
        unlink($this->path);

        try {
            $own->save();
            self::fail('save() created an account which has been removed');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('has been changed', $e->getMessage());
        }

        self::assertFileDoesNotExist($this->path);
    }

    public function testNewAccountCanBeCreated(): void
    {
        $user = $this->load();
        self::assertFalse($user->exists());

        $user->update(self::ACCOUNT)->save();

        self::assertSame('Page Editor', $this->stored()['fullname']);
    }

    public function testOneObjectCanBeSavedAgainAndAgain(): void
    {
        $user = $this->load();
        $user->update(self::ACCOUNT + ['title' => null, 'modified' => 1900000000, 'zip' => '00100'])->save();
        $user->set('fullname', 'Second save');
        $user->save();
        $user->set('fullname', 'Third save');
        $user->save();

        self::assertSame('Third save', $this->stored()['fullname']);
    }

    /**
     * The session keeps its own copy of the account. When the session starts, the fields which
     * decide what the account may do are read from the stored account again.
     */
    public function testSessionStartRefreshesAccessFromTheStoredAccount(): void
    {
        $this->load()->update(self::ACCOUNT + ['groups' => ['editors']])->save();

        /** @var User $sessionUser */
        $sessionUser = unserialize(serialize($this->load()));
        $sessionUser->file()->free();

        $admin = $this->load();
        $admin->set('state', 'disabled');
        $admin->set('hashed_password', 'new-hash');
        $admin->set('fullname', 'Renamed by admin');
        $admin->undef('access');
        $admin->undef('groups');
        $admin->save();
        CompiledYamlFile::instance($this->path)->free();

        $this->startSessionWith($sessionUser);

        self::assertSame('disabled', $sessionUser->get('state'));
        self::assertSame('new-hash', $sessionUser->get('hashed_password'));
        self::assertNull($sessionUser->get('access'));
        self::assertNull($sessionUser->get('groups'));
        self::assertFalse($sessionUser->authorize('api.pages.write'));
        // Other fields are left as the session has them.
        self::assertSame('Page Editor', $sessionUser->get('fullname'));

        // A save of the session's copy keeps what the session was refreshed with.
        $sessionUser->set('title', 'Profile save');
        $sessionUser->save();
        $stored = $this->stored();
        self::assertSame('disabled', $stored['state']);
        self::assertSame('new-hash', $stored['hashed_password']);
        self::assertArrayNotHasKey('access', $stored);
    }

    /**
     * A session opened before the account was deleted: there is no stored account left to refresh it from, so the
     * session's copy is signed out instead of keeping the access it had.
     */
    public function testSessionFromBeforeTheAccountWasDeletedIsSignedOut(): void
    {
        $this->load()->update(self::ACCOUNT)->save();

        /** @var User $sessionUser */
        $sessionUser = unserialize(serialize($this->load()));
        $sessionUser->file()->free();
        $sessionUser->authenticated = true;
        $sessionUser->authorized = true;
        self::assertTrue($sessionUser->authorize('api.pages.write'));

        unlink($this->path);
        CompiledYamlFile::instance($this->path)->free();

        $this->startSessionWith($sessionUser);

        self::assertSame('disabled', $sessionUser->get('state'));
        self::assertFalse($sessionUser->authorize('api.pages.write'));
    }

    /**
     * A session opened before the account was deleted and a new account was created under the same username: the
     * stored account is not the one the session signed in to, so the session is signed out instead of taking the
     * new account's access.
     */
    public function testSessionOfARemovedAccountIsNotASessionOfItsSuccessor(): void
    {
        $this->load()->update(self::ACCOUNT + ['created' => 1700000000])->save();

        /** @var User $sessionUser */
        $sessionUser = unserialize(serialize($this->load()));
        $sessionUser->file()->free();
        $sessionUser->authenticated = true;
        $sessionUser->authorized = true;

        unlink($this->path);
        CompiledYamlFile::instance($this->path)->free();
        $this->load()->update(self::ACCOUNT + ['created' => 1800000000, 'access' => ['admin' => ['super' => true]]])->save();
        CompiledYamlFile::instance($this->path)->free();

        $this->startSessionWith($sessionUser);

        self::assertSame('disabled', $sessionUser->get('state'));
        self::assertFalse($sessionUser->authorize('admin.super'));
    }

    /** The account the session signed in to is still the stored one: the session stays signed in. */
    public function testSessionOfTheSameAccountIsKept(): void
    {
        $this->load()->update(self::ACCOUNT + ['created' => 1700000000])->save();

        /** @var User $sessionUser */
        $sessionUser = unserialize(serialize($this->load()));
        $sessionUser->file()->free();
        $sessionUser->authenticated = true;
        $sessionUser->authorized = true;

        $this->startSessionWith($sessionUser);

        self::assertSame('enabled', $sessionUser->get('state'));
        self::assertTrue($sessionUser->authorize('api.pages.write'));
    }

    /** A new account records when it was created, so it isn't taken for an earlier one with the same username. */
    public function testNewAccountRecordsWhenItWasCreated(): void
    {
        file_put_contents($this->path, "state: enabled\nfullname: First\naccess:\n  site:\n    login: true\n");
        CompiledYamlFile::instance($this->path)->free();

        /** @var User $sessionUser */
        $sessionUser = unserialize(serialize($this->load()));
        $sessionUser->file()->free();
        $sessionUser->authenticated = true;
        $sessionUser->authorized = true;

        unlink($this->path);
        CompiledYamlFile::instance($this->path)->free();
        $before = time();
        $this->load()->update(self::ACCOUNT)->set('access', ['admin' => ['super' => true]])->save();
        CompiledYamlFile::instance($this->path)->free();
        self::assertGreaterThanOrEqual($before, $this->stored()['created'] ?? 0);

        $this->startSessionWith($sessionUser);

        self::assertSame('disabled', $sessionUser->get('state'));
        self::assertFalse($sessionUser->authorize('admin.super'));
    }

    /** The successor was stored without the time it was created (written by hand, or by an older version). */
    public function testSessionIsNotASessionOfASuccessorWithoutCreated(): void
    {
        $this->load()->update(self::ACCOUNT + ['created' => 1700000000])->save();

        /** @var User $sessionUser */
        $sessionUser = unserialize(serialize($this->load()));
        $sessionUser->file()->free();
        $sessionUser->authenticated = true;
        $sessionUser->authorized = true;

        file_put_contents($this->path, "state: enabled\nfullname: Second\naccess:\n  admin:\n    super: true\n");
        CompiledYamlFile::instance($this->path)->free();

        $this->startSessionWith($sessionUser);

        self::assertSame('disabled', $sessionUser->get('state'));
        self::assertFalse($sessionUser->authorize('admin.super'));
    }

    /** An account stored without the time it was created is saved without it, and its sessions stay signed in. */
    public function testStoredAccountWithoutCreatedIsLeftAlone(): void
    {
        file_put_contents($this->path, "state: enabled\nfullname: First\naccess:\n  site:\n    login: true\n");
        CompiledYamlFile::instance($this->path)->free();

        /** @var User $sessionUser */
        $sessionUser = unserialize(serialize($this->load()));
        $sessionUser->file()->free();
        $sessionUser->authenticated = true;
        $sessionUser->authorized = true;

        $this->load()->update(['fullname' => 'Edited'])->save();
        CompiledYamlFile::instance($this->path)->free();
        self::assertSame('Edited', $this->stored()['fullname']);
        self::assertArrayNotHasKey('created', $this->stored());

        $this->startSessionWith($sessionUser);

        self::assertSame('enabled', $sessionUser->get('state'));
        self::assertTrue($sessionUser->authorize('site.login'));
    }

    /** A passkey removed from the stored account is removed from the session's copy too, so a save can't restore it. */
    public function testSessionStartRefreshesPasskeysFromTheStoredAccount(): void
    {
        $passkey = ['id' => 'cred-1', 'public_key' => 'key'];
        $this->load()->update(self::ACCOUNT + ['passkeys' => [$passkey], 'webauthn_id' => 'handle-1'])->save();

        /** @var User $sessionUser */
        $sessionUser = unserialize(serialize($this->load()));
        $sessionUser->file()->free();

        $admin = $this->load();
        $admin->undef('passkeys');
        $admin->undef('webauthn_id');
        $admin->save();
        CompiledYamlFile::instance($this->path)->free();

        $this->startSessionWith($sessionUser);

        self::assertNull($sessionUser->get('passkeys'));
        self::assertNull($sessionUser->get('webauthn_id'));

        $sessionUser->set('title', 'Profile save');
        $sessionUser->save();
        self::assertArrayNotHasKey('passkeys', $this->stored());
    }

    /** A user the session holds without an account file (a plugin signing in from elsewhere) is left alone. */
    public function testSessionUserWithoutAccountFileIsKept(): void
    {
        $sessionUser = $this->load();
        $sessionUser->update(self::ACCOUNT);
        $sessionUser->authenticated = true;
        $sessionUser->authorized = true;

        $this->startSessionWith($sessionUser);

        self::assertSame('enabled', $sessionUser->get('state'));
        self::assertTrue($sessionUser->authorize('api.pages.write'));
    }

    private function startSessionWith(User $user): void
    {
        $path = $this->path;
        $accounts = new class($path) extends UserCollection {
            public function __construct(private string $path)
            {
                parent::__construct(User::class);
            }

            public function load($username): \Grav\Common\User\Interfaces\UserInterface
            {
                $file = CompiledYamlFile::instance($this->path);
                $user = new User((array)$file->content() + ['username' => 'editor'], new Blueprint('user/account'));
                $user->file($file);

                return $user;
            }
        };

        $session = new class($user) extends Session {
            public function __construct(private User $sessionUser)
            {
                parent::__construct([]);
            }

            public function __get($name)
            {
                return $name === 'user' ? $this->sessionUser : null;
            }

            public function start($readonly = false)
            {
                $this->onSessionStart();

                return $this;
            }
        };

        $previous = $this->grav['accounts'];
        unset($this->grav['accounts']);
        $this->grav['accounts'] = $accounts;
        try {
            $session->start();
        } finally {
            unset($this->grav['accounts']);
            $this->grav['accounts'] = $previous;
        }
    }

    public function testSessionCopyCanStillBeSaved(): void
    {
        $this->load()->update(self::ACCOUNT)->save();

        /** @var User $restored */
        $restored = unserialize(serialize($this->load()));
        $restored->set('fullname', 'Changed in profile');
        $restored->save();
        $restored->file()->free();

        self::assertSame('Changed in profile', $this->stored()['fullname']);
    }
}
