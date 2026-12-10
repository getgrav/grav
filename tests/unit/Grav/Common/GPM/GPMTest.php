<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\GPM\GPM;

define('EXCEPTION_BAD_FORMAT', 1);
define('EXCEPTION_INCOMPATIBLE_VERSIONS', 2);

/**
 * Class GpmStub
 */
class GpmStub extends GPM
{
    /** @var array */
    public $data;

    /**
     * @inheritdoc
     */
    public function findPackage($search, $ignore_exception = false)
    {
        return $this->data[$search] ?? false;
    }

    /**
     * @inheritdoc
     */
    public function findPackages($searches = [])
    {
        return $this->data;
    }

    /**
     * Keep unit tests offline: avoid fetching the live remote GPM repository index
     * when cache/gpm is empty.
     *
     * @inheritdoc
     */
    public function getRepository()
    {
        return ['plugins' => [], 'themes' => []];
    }
}

/**
 * Class InstallCommandTest
 */
class GpmTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav $grav */
    protected $grav;

    /** @var GpmStub */
    protected $gpm;

    protected function setUp(): void
    {
        parent::setUp();

$this->grav = Fixtures::get('grav');
        $this->gpm = new GpmStub();
    }

    protected function tearDown(): void
    {
    }

    public function testCalculateMergedDependenciesOfPackages(): void
    {
        //////////////////////////////////////////////////////////////////////////////////////////
        // First working example
        //////////////////////////////////////////////////////////////////////////////////////////
        $this->gpm->data = [
            'admin' => (object)[
                'dependencies' => [
                    ['name' => 'grav', 'version' => '>=1.0.10'],
                    ['name' => 'form', 'version' => '~2.0'],
                    ['name' => 'login', 'version' => '>=2.0'],
                    ['name' => 'errors', 'version' => '*'],
                    ['name' => 'problems'],
                ]
            ],
            'test' => (object)[
                'dependencies' => [
                    ['name' => 'errors', 'version' => '>=1.0']
                ]
            ],
            'grav',
            'form' => (object)[
                'dependencies' => [
                    ['name' => 'errors', 'version' => '>=3.2']
                ]
            ]


        ];

        $packages = ['admin', 'test'];

        $dependencies = $this->gpm->calculateMergedDependenciesOfPackages($packages);

        self::assertIsArray($dependencies);
        self::assertCount(5, $dependencies);

        self::assertSame('>=1.0.10', $dependencies['grav']);
        self::assertArrayHasKey('errors', $dependencies);
        self::assertArrayHasKey('problems', $dependencies);

        //////////////////////////////////////////////////////////////////////////////////////////
        // Second working example
        //////////////////////////////////////////////////////////////////////////////////////////
        $packages = ['admin', 'form'];

        $dependencies = $this->gpm->calculateMergedDependenciesOfPackages($packages);
        self::assertIsArray($dependencies);
        self::assertCount(5, $dependencies);
        self::assertSame('>=3.2', $dependencies['errors']);

        //////////////////////////////////////////////////////////////////////////////////////////
        // Third working example
        //////////////////////////////////////////////////////////////////////////////////////////
        $this->gpm->data = [

            'admin' => (object)[
                'dependencies' => [
                    ['name' => 'errors', 'version' => '>=4.0'],
                ]
            ],
            'test' => (object)[
                'dependencies' => [
                    ['name' => 'errors', 'version' => '>=1.0']
                ]
            ],
            'another' => (object)[
                'dependencies' => [
                    ['name' => 'errors', 'version' => '>=3.2']
                ]
            ]

        ];

        $packages = ['admin', 'test', 'another'];


        $dependencies = $this->gpm->calculateMergedDependenciesOfPackages($packages);
        self::assertIsArray($dependencies);
        self::assertCount(1, $dependencies);
        self::assertSame('>=4.0', $dependencies['errors']);



        //////////////////////////////////////////////////////////////////////////////////////////
        // Test alpha / beta / rc
        //////////////////////////////////////////////////////////////////////////////////////////
        $this->gpm->data = [
            'admin' => (object)[
                'dependencies' => [
                    ['name' => 'package1', 'version' => '>=4.0.0-rc1'],
                    ['name' => 'package4', 'version' => '>=3.2.0'],
                ]
            ],
            'test' => (object)[
                'dependencies' => [
                    ['name' => 'package1', 'version' => '>=4.0.0-rc2'],
                    ['name' => 'package2', 'version' => '>=3.2.0-alpha'],
                    ['name' => 'package3', 'version' => '>=3.2.0-alpha.2'],
                    ['name' => 'package4', 'version' => '>=3.2.0-alpha'],
                ]
            ],
            'another' => (object)[
                'dependencies' => [
                    ['name' => 'package2', 'version' => '>=3.2.0-beta.11'],
                    ['name' => 'package3', 'version' => '>=3.2.0-alpha.1'],
                    ['name' => 'package4', 'version' => '>=3.2.0-beta'],
                ]
            ]
        ];

        $packages = ['admin', 'test', 'another'];


        $dependencies = $this->gpm->calculateMergedDependenciesOfPackages($packages);
        self::assertSame('>=4.0.0-rc2', $dependencies['package1']);
        self::assertSame('>=3.2.0-beta.11', $dependencies['package2']);
        self::assertSame('>=3.2.0-alpha.2', $dependencies['package3']);
        self::assertSame('>=3.2.0', $dependencies['package4']);


        //////////////////////////////////////////////////////////////////////////////////////////
        // Raise exception if no version is specified
        //////////////////////////////////////////////////////////////////////////////////////////
        $this->gpm->data = [

            'admin' => (object)[
                'dependencies' => [
                    ['name' => 'errors', 'version' => '>=4.0'],
                ]
            ],
            'test' => (object)[
                'dependencies' => [
                    ['name' => 'errors', 'version' => '>=']
                ]
            ],

        ];

        $packages = ['admin', 'test'];

        try {
            $this->gpm->calculateMergedDependenciesOfPackages($packages);
            self::fail('Expected Exception not thrown');
        } catch (Exception $e) {
            self::assertEquals(EXCEPTION_BAD_FORMAT, $e->getCode());
            self::assertStringStartsWith('Bad format for version of dependency', $e->getMessage());
        }

        //////////////////////////////////////////////////////////////////////////////////////////
        // Raise exception if incompatible versions are specified
        //////////////////////////////////////////////////////////////////////////////////////////
        $this->gpm->data = [
            'admin' => (object)[
                'dependencies' => [
                    ['name' => 'errors', 'version' => '~4.0'],
                ]
            ],
            'test' => (object)[
                'dependencies' => [
                    ['name' => 'errors', 'version' => '~3.0']
                ]
            ],
        ];

        $packages = ['admin', 'test'];

        try {
            $this->gpm->calculateMergedDependenciesOfPackages($packages);
            self::fail('Expected Exception not thrown');
        } catch (Exception $e) {
            self::assertEquals(EXCEPTION_INCOMPATIBLE_VERSIONS, $e->getCode());
            self::assertStringEndsWith('required in two incompatible versions', $e->getMessage());
        }

        //////////////////////////////////////////////////////////////////////////////////////////
        // Test dependencies of dependencies
        //////////////////////////////////////////////////////////////////////////////////////////
        $this->gpm->data = [
            'admin' => (object)[
                'dependencies' => [
                    ['name' => 'grav', 'version' => '>=1.0.10'],
                    ['name' => 'form', 'version' => '~2.0'],
                    ['name' => 'login', 'version' => '>=2.0'],
                    ['name' => 'errors', 'version' => '*'],
                    ['name' => 'problems'],
                ]
            ],
            'login' => (object)[
                'dependencies' => [
                    ['name' => 'antimatter', 'version' => '>=1.0']
                ]
            ],
            'grav',
            'antimatter' => (object)[
                'dependencies' => [
                    ['name' => 'something', 'version' => '>=3.2']
                ]
            ]


        ];

        $packages = ['admin'];

        $dependencies = $this->gpm->calculateMergedDependenciesOfPackages($packages);

        self::assertIsArray($dependencies);
        self::assertCount(7, $dependencies);

        self::assertSame('>=1.0.10', $dependencies['grav']);
        self::assertArrayHasKey('errors', $dependencies);
        self::assertArrayHasKey('problems', $dependencies);
        self::assertArrayHasKey('antimatter', $dependencies);
        self::assertArrayHasKey('something', $dependencies);
        self::assertSame('>=3.2', $dependencies['something']);
    }

    public function testVersionFormatIsNextSignificantRelease(): void
    {
        self::assertFalse($this->gpm->versionFormatIsNextSignificantRelease('>=1.0'));
        self::assertFalse($this->gpm->versionFormatIsNextSignificantRelease('>=2.3.4'));
        self::assertFalse($this->gpm->versionFormatIsNextSignificantRelease('>=2.3.x'));
        self::assertFalse($this->gpm->versionFormatIsNextSignificantRelease('1.0'));
        self::assertTrue($this->gpm->versionFormatIsNextSignificantRelease('~2.3.x'));
        self::assertTrue($this->gpm->versionFormatIsNextSignificantRelease('~2.0'));
    }

    public function testVersionFormatIsEqualOrHigher(): void
    {
        self::assertTrue($this->gpm->versionFormatIsEqualOrHigher('>=1.0'));
        self::assertTrue($this->gpm->versionFormatIsEqualOrHigher('>=2.3.4'));
        self::assertTrue($this->gpm->versionFormatIsEqualOrHigher('>=2.3.x'));
        self::assertFalse($this->gpm->versionFormatIsEqualOrHigher('~2.3.x'));
        self::assertFalse($this->gpm->versionFormatIsEqualOrHigher('1.0'));
    }

    public function testCheckNextSignificantReleasesAreCompatible(): void
    {
        /*
         * ~1.0     is equivalent to >=1.0 < 2.0.0
         * ~1.2     is equivalent to >=1.2 <2.0.0
         * ~1.2.3   is equivalent to >=1.2.3 <1.3.0
         */
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('1.0', '1.2'));
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('1.2', '1.0'));
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('1.0', '1.0.10'));
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('1.1', '1.1.10'));
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('30.0', '30.10'));
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('1.0', '1.1.10'));
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('1.0', '1.8'));
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('1.0.1', '1.1'));
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('2.0.0-beta', '2.0'));
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('2.0.0-rc.1', '2.0'));
        self::assertTrue($this->gpm->checkNextSignificantReleasesAreCompatible('2.0', '2.0.0-alpha'));

        self::assertFalse($this->gpm->checkNextSignificantReleasesAreCompatible('1.0', '2.2'));
        self::assertFalse($this->gpm->checkNextSignificantReleasesAreCompatible('1.0.0-beta.1', '2.0'));
        self::assertFalse($this->gpm->checkNextSignificantReleasesAreCompatible('0.9.99', '1.0.0'));
        self::assertFalse($this->gpm->checkNextSignificantReleasesAreCompatible('0.9.99', '1.0.10'));
        self::assertFalse($this->gpm->checkNextSignificantReleasesAreCompatible('0.9.99', '1.0.10.2'));
    }

    /**
     * A blueprint that names Grav generations it does not include must not be
     * treated as installable here. Two thirds of the repository declares
     * nothing at all, so an absent declaration has to stay compatible
     * (getgrav/grav-premium-issues#618).
     */
    public function testDeclaresGravCompatibility(): void
    {
        $isGrav2 = ((int)GRAV_VERSION) >= 2;

        // No declaration is always compatible, whichever Grav is running.
        self::assertTrue(GPM::declaresGravCompatibility(null));
        self::assertTrue(GPM::declaresGravCompatibility([]));
        self::assertTrue(GPM::declaresGravCompatibility(''));

        // Naming both generations is compatible either way.
        self::assertTrue(GPM::declaresGravCompatibility(['1.7', '2.0']));

        // A single generation is compatible only with its own.
        self::assertSame($isGrav2, GPM::declaresGravCompatibility(['2.0']));
        self::assertSame(!$isGrav2, GPM::declaresGravCompatibility(['1.7']));

        // The nested form the blueprint actually uses, and a bare string.
        self::assertSame(!$isGrav2, GPM::declaresGravCompatibility(['grav' => ['1.7']]));
        self::assertSame($isGrav2, GPM::declaresGravCompatibility(['grav' => ['2.0']]));
        self::assertSame($isGrav2, GPM::declaresGravCompatibility('2.0'));

        // A later minor still belongs to its generation.
        self::assertSame($isGrav2, GPM::declaresGravCompatibility(['2.1']));

        self::assertSame($isGrav2 ? '2.0' : '1.7', GPM::gravGeneration());
    }

    /**
     * A dependency entry may name the Grav generation(s) it applies to. Entries
     * for another generation are skipped; entries with no `grav` key apply
     * everywhere, so existing blueprints are unaffected.
     */
    public function testDependenciesCanBeQualifiedByGravGeneration(): void
    {
        $isGrav2 = ((int)GRAV_VERSION) >= 2;
        $mine  = $isGrav2 ? '2.0' : '1.7';
        $other = $isGrav2 ? '1.7' : '2.0';

        $this->gpm->data = [
            'dual' => (object)[
                'dependencies' => [
                    ['name' => 'always', 'version' => '>=1.0.0'],
                    ['name' => 'only-mine', 'version' => '>=2.0.0', 'grav' => $mine],
                    ['name' => 'only-other', 'version' => '>=3.0.0', 'grav' => $other],
                    ['name' => 'listed-both', 'version' => '>=4.0.0', 'grav' => ['1.7', '2.0']],
                ]
            ],
        ];

        $merged = $this->invokeMerge('dual');

        self::assertSame('>=1.0.0', $merged['always'] ?? null, 'an unqualified entry always applies');
        self::assertSame('>=2.0.0', $merged['only-mine'] ?? null, 'an entry for this generation applies');
        self::assertArrayNotHasKey('only-other', $merged, 'an entry for another generation is skipped');
        self::assertSame('>=4.0.0', $merged['listed-both'] ?? null, 'a list naming this generation applies');
    }

    /**
     * A qualified entry beats an unqualified one for the same package instead
     * of being merged with it — merging keeps the higher version, which would
     * throw away a deliberately lower requirement for this generation.
     */
    public function testQualifiedDependencyBeatsUnqualifiedOne(): void
    {
        $isGrav2 = ((int)GRAV_VERSION) >= 2;
        $mine = $isGrav2 ? '2.0' : '1.7';

        $this->gpm->data = [
            'pkg' => (object)[
                'dependencies' => [
                    ['name' => 'form', 'version' => '>=9.0.0'],
                    ['name' => 'form', 'version' => '>=7.0.0', 'grav' => $mine],
                ]
            ],
        ];

        self::assertSame('>=7.0.0', $this->invokeMerge('pkg')['form'] ?? null);
    }

    /** Run the private merge for one package and return the resulting map. */
    private function invokeMerge(string $package): array
    {
        $method = new ReflectionMethod(GPM::class, 'calculateMergedDependenciesOfPackage');

        return $method->invoke($this->gpm, $package, []);
    }

    /**
     * A plugin supporting both generations that asks for `admin` means "the
     * admin panel". On Grav 2 that is admin2, so the requirement is met there
     * rather than being unsatisfiable, and the classic admin's version
     * constraint is dropped because it describes a different version line.
     */
    public function testAdminDependencyResolvesToAdmin2OnGrav2(): void
    {
        if (((int)GRAV_VERSION) < 2) {
            self::markTestSkipped('Behaviour is specific to Grav 2.');
        }

        $this->gpm->data = [
            'dual-compat-plugin' => (object)[
                'dependencies' => [
                    ['name' => 'admin', 'version' => '>=1.10.49'],
                ]
            ],
            'admin2' => (object)[],
        ];

        $dependencies = $this->gpm->getDependencies(['dual-compat-plugin']);

        self::assertArrayNotHasKey('admin', $dependencies, 'the classic admin slug never survives on Grav 2');
        // admin2 is not installed in the test environment, so it is offered.
        self::assertSame('install', $dependencies['admin2'] ?? null, 'the requirement is carried over to admin2');
    }

    /**
     * The same requirement is simply satisfied when admin2 is already there,
     * which is every real Grav 2 site with an admin.
     */
    public function testAdminDependencySatisfiedWhenAdmin2Installed(): void
    {
        if (((int)GRAV_VERSION) < 2) {
            self::markTestSkipped('Behaviour is specific to Grav 2.');
        }

        $gpm = new class extends GpmStub {
            public function isPluginInstalled($slug): bool
            {
                return $slug === 'admin2';
            }
        };
        $gpm->data = [
            'dual-compat-plugin' => (object)[
                'dependencies' => [
                    ['name' => 'admin', 'version' => '>=1.10.49'],
                ]
            ],
            'admin2' => (object)[],
        ];

        $dependencies = $gpm->getDependencies(['dual-compat-plugin']);

        self::assertArrayNotHasKey('admin', $dependencies);
        self::assertArrayNotHasKey('admin2', $dependencies, 'nothing to do when the admin panel is already installed');
    }

    /**
     * A dependency is uninstallable both when the repository does not serve it
     * and when it serves it declaring another generation.
     */
    public function testDependencyIsInstallable(): void
    {
        $isGrav2 = ((int)GRAV_VERSION) >= 2;

        $this->gpm->data = [
            'declares-nothing' => (object)[],
            'this-generation' => (object)['compatibility' => ['grav' => [$isGrav2 ? '2.0' : '1.7']]],
            'other-generation' => (object)['compatibility' => ['grav' => [$isGrav2 ? '1.7' : '2.0']]],
        ];

        // Absent from the index entirely — what the download feed does to a
        // package built for another generation, and the classic `admin` plugin
        // on Grav 2 stable.
        self::assertFalse($this->gpm->dependencyIsInstallable('not-in-the-index'));

        self::assertTrue($this->gpm->dependencyIsInstallable('declares-nothing'));
        self::assertTrue($this->gpm->dependencyIsInstallable('this-generation'));
        self::assertFalse($this->gpm->dependencyIsInstallable('other-generation'));
    }

    /**
     * An unsatisfiable dependency is dropped from the resolution rather than
     * marked `install`, which is what used to make `bin/gpm install` fatal.
     */
    public function testGetDependenciesDropsUninstallableDependency(): void
    {
        $isGrav2 = ((int)GRAV_VERSION) >= 2;

        $this->gpm->data = [
            'test-plugin' => (object)[
                'dependencies' => [
                    ['name' => 'wrong-generation', 'version' => '>=1.0.0'],
                    ['name' => 'not-in-the-index', 'version' => '>=1.0.0'],
                    ['name' => 'fine', 'version' => '>=1.0.0'],
                ]
            ],
            'wrong-generation' => (object)['compatibility' => ['grav' => [$isGrav2 ? '1.7' : '2.0']]],
            'fine' => (object)[],
        ];

        $dependencies = $this->gpm->getDependencies(['test-plugin']);

        self::assertArrayNotHasKey('wrong-generation', $dependencies, 'a dependency for another Grav generation is dropped');
        self::assertArrayNotHasKey('not-in-the-index', $dependencies, 'a dependency the repository does not serve is dropped');
        self::assertSame('install', $dependencies['fine'] ?? null, 'a satisfiable dependency is still reported');
    }

    /**
     * `if_installed: true` asks for a version only when the package is already installed: it is never installed
     * for the dependent package, and neither are its own dependencies.
     */
    public function testConditionalDependencyIsSkippedWhenNotInstalled(): void
    {
        $this->gpm->data = [
            'needs-admin' => (object)[
                'dependencies' => [
                    ['name' => 'fine', 'version' => '>=1.0.0'],
                    ['name' => 'panel', 'version' => '>=2.2.32', 'if_installed' => true],
                ]
            ],
            'fine' => (object)[],
            'panel' => (object)['dependencies' => [['name' => 'panel-backend', 'version' => '>=1.0.0']]],
            'panel-backend' => (object)[],
        ];

        $merged = $this->invokeMerge('needs-admin');
        self::assertArrayNotHasKey('panel', $merged);
        self::assertArrayNotHasKey('panel-backend', $merged, 'the dependencies of a skipped package are skipped too');

        $dependencies = $this->gpm->getDependencies(['needs-admin']);
        self::assertArrayNotHasKey('panel', $dependencies);
        self::assertSame('install', $dependencies['fine'] ?? null);
    }

    /** An installed package keeps the requirement, so an older version gets updated. */
    public function testConditionalDependencyAppliesWhenInstalled(): void
    {
        $gpm = new class extends GpmStub {
            public function isPluginInstalled($slug): bool
            {
                return $slug === 'panel';
            }
        };
        $gpm->data = [
            'needs-admin' => (object)['dependencies' => [['name' => 'panel', 'version' => '>=2.2.32', 'if_installed' => true]]],
            'panel' => (object)[],
        ];

        $method = new ReflectionMethod(GPM::class, 'calculateMergedDependenciesOfPackage');
        self::assertSame(['panel' => '>=2.2.32'], $method->invoke($gpm, 'needs-admin', []));
    }

    /**
     * When another package needs it outright, the package is installed as usual, and the conditional version counts
     * whichever order the packages come in.
     */
    public function testUnconditionalDependencyWinsOverConditionalOne(): void
    {
        foreach ([['conditional', 'required'], ['required', 'conditional']] as $order) {
            $this->gpm->data = [
                'conditional' => (object)['dependencies' => [['name' => 'panel', 'version' => '>=2.2.32', 'if_installed' => true]]],
                'required' => (object)['dependencies' => [['name' => 'panel', 'version' => '>=2.0.0']]],
                'panel' => (object)[],
            ];

            $label = implode(' then ', $order);
            self::assertSame(['panel' => '>=2.2.32'], $this->gpm->calculateMergedDependenciesOfPackages($order), $label);
            self::assertSame('install', $this->gpm->getDependencies($order)['panel'] ?? null, $label);
        }
    }

    /** Two requirements that cannot both be met fail in either order. */
    public function testConditionalAndUnconditionalVersionsThatConflictFailInEitherOrder(): void
    {
        foreach ([['conditional', 'required'], ['required', 'conditional']] as $order) {
            $this->gpm->data = [
                'conditional' => (object)['dependencies' => [['name' => 'panel', 'version' => '~2.2.0', 'if_installed' => true]]],
                'required' => (object)['dependencies' => [['name' => 'panel', 'version' => '~1.0.0']]],
                'panel' => (object)[],
            ];

            try {
                $this->gpm->calculateMergedDependenciesOfPackages($order);
                self::fail('expected a conflict for ' . implode(' then ', $order));
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('two incompatible versions', $e->getMessage());
            }
        }
    }

    /** A theme that is already installed is checked like an installed plugin, and a symlinked one is left alone. */
    public function testConditionalDependencyOnASymlinkedThemeIsLeftAlone(): void
    {
        $gpm = new class extends GpmStub {
            public function isThemeInstalled($slug): bool
            {
                return $slug === 'look';
            }

            public function getInstalledTheme($slug)
            {
                return $slug === 'look' ? (object)['symlink' => true] : null;
            }
        };
        $gpm->data = [
            'themed' => (object)['dependencies' => [['name' => 'look', 'version' => '>=2.0.0', 'if_installed' => true]]],
            'look' => (object)[],
        ];

        self::assertSame(['look' => '>=2.0.0'], $gpm->calculateMergedDependenciesOfPackages(['themed']));
        self::assertArrayNotHasKey('look', $gpm->getDependencies(['themed']), 'never reinstalled over the symlink');
    }

    /** Uninstalling a package only conditionally depended on doesn't count the conditional dependent. */
    public function testPackagesThatDependOnPackageCanLeaveOutConditionalOnes(): void
    {
        $list = static fn (array $items) => new class($items) {
            public function __construct(private array $items) {}
            public function toArray(): array { return $this->items; }
        };
        $plugins = $list([
            'needs-panel' => ['dependencies' => [['name' => 'panel', 'version' => '>=1.0.0']]],
            'likes-panel' => ['dependencies' => [['name' => 'panel', 'version' => '>=2.2.32', 'if_installed' => true]]],
            'other' => ['dependencies' => ['panel']],
        ]);
        $gpm = new class extends GpmStub {
            public $plugins;
            public function getInstalledPlugins()
            {
                return $this->plugins;
            }

            public function getInstalledThemes()
            {
                return new class {
                    public function toArray(): array { return []; }
                };
            }
        };
        $gpm->plugins = $plugins;

        self::assertSame(['needs-panel', 'likes-panel', 'other'], $gpm->getPackagesThatDependOnPackage('panel'));
        self::assertSame(['needs-panel', 'other'], $gpm->getPackagesThatDependOnPackage('panel', false));
    }

    public function testIsConditionalDependency(): void
    {
        self::assertTrue(GPM::isConditionalDependency(['name' => 'a', 'if_installed' => true]));
        self::assertTrue(GPM::isConditionalDependency(['name' => 'a', 'if_installed' => 'true']));
        self::assertTrue(GPM::isConditionalDependency(['name' => 'a', 'if_installed' => 'True']));
        self::assertTrue(GPM::isConditionalDependency(['name' => 'a', 'if_installed' => 1]));
        self::assertFalse(GPM::isConditionalDependency(['name' => 'a', 'if_installed' => false]));
        self::assertFalse(GPM::isConditionalDependency(['name' => 'a', 'if_installed' => 'no']));
        self::assertFalse(GPM::isConditionalDependency(['name' => 'a']));
        self::assertFalse(GPM::isConditionalDependency('a'));
    }

    public function testCalculateVersionNumberFromDependencyVersion(): void
    {
        self::assertSame('2.0', $this->gpm->calculateVersionNumberFromDependencyVersion('>=2.0'));
        self::assertSame('2.0.2', $this->gpm->calculateVersionNumberFromDependencyVersion('>=2.0.2'));
        self::assertSame('2.0.2', $this->gpm->calculateVersionNumberFromDependencyVersion('~2.0.2'));
        self::assertSame('1', $this->gpm->calculateVersionNumberFromDependencyVersion('~1'));
        self::assertNull($this->gpm->calculateVersionNumberFromDependencyVersion(''));
        self::assertNull($this->gpm->calculateVersionNumberFromDependencyVersion('*'));
        self::assertSame('2.0.2', $this->gpm->calculateVersionNumberFromDependencyVersion('2.0.2'));
    }
}
