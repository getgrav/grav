<?php

/**
 * @package    Grav\Console\Gpm
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Console\Gpm;

use Grav\Common\Filesystem\Folder;
use Grav\Common\HTTP\Response;
use Grav\Common\GPM\Installer;
use Grav\Common\GPM\Upgrader;
use Grav\Common\Grav;
use Grav\Console\GpmCommand;
use Grav\Installer\Install;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Yaml;
use ZipArchive;
use function date;
use function count;
use function is_callable;
use function strlen;
use function stripos;

/**
 * Class SelfupgradeCommand
 * @package Grav\Console\Gpm
 */
class SelfupgradeCommand extends GpmCommand
{
    /** @var array */
    protected $data;
    /** @var string */
    protected $file;
    /** @var array */
    protected $types = ['plugins', 'themes'];
    /** @var string|null */
    private $tmp;
    /** @var Upgrader */
    private $upgrader;
    /** @var string|null */
    private $lastProgressMessage = null;
    /** @var float|null */
    private $operationTimerStart = null;
    /** @var string|null */
    private $currentProgressStage = null;
    /** @var float|null */
    private $currentStageStartedAt = null;
    /** @var array */
    private $currentStageExtras = [];
    /** @var \Throwable|null Last throwable captured while staging the upgrade */
    private $lastThrowable = null;

    /** @var string */
    protected $all_yes;
    /** @var string */
    protected $overwrite;
    /** @var int */
    protected $timeout;

    /**
     * @return void
     */
    protected function configure(): void
    {
        $this
            ->setName('self-upgrade')
            ->setAliases(['selfupgrade', 'selfupdate'])
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Force re-fetching the data from remote'
            )
            ->addOption(
                'all-yes',
                'y',
                InputOption::VALUE_NONE,
                'Assumes yes (or best approach) instead of prompting'
            )
            ->addOption(
                'overwrite',
                'o',
                InputOption::VALUE_NONE,
                'Option to overwrite packages if they already exist'
            )
            ->addOption(
                'timeout',
                't',
                InputOption::VALUE_OPTIONAL,
                'Option to set the timeout in seconds when downloading the update (0 for no timeout)',
                30
            )
            ->setDescription('Detects and performs an update of Grav itself when available')
            ->setHelp('The <info>update</info> command updates Grav itself when a new version is available');
    }

    /**
     * @return int
     */
    protected function serve(): int
    {
        $input = $this->getInput();
        $io = $this->getIO();

        if (!class_exists(ZipArchive::class)) {
                $io->title('GPM Self Upgrade');
                $io->error('php-zip extension needs to be enabled!');

                return 1;
            }

            $this->upgrader = new Upgrader($input->getOption('force'));
            $this->all_yes = $input->getOption('all-yes');
            $this->overwrite = $input->getOption('overwrite');
            $this->timeout = (int) $input->getOption('timeout');

            $this->displayGPMRelease();

            $update = $this->upgrader->getAssets()['grav-update'];

            $local = $this->upgrader->getLocalVersion();
            $remote = $this->upgrader->getRemoteVersion();
            $release = date('D M j H:i:s Y', (int)strtotime($this->upgrader->getReleaseDate()));

            if (!$this->upgrader->meetsRequirements()) {
                $io->writeln('<red>ATTENTION:</red>');
                $io->writeln('   Grav has increased the minimum PHP requirement.');
                $io->writeln('   You are currently running PHP <red>' . phpversion() . '</red>, but PHP <green>' . $this->upgrader->minPHPVersion() . '</green> is required.');
                $io->writeln('   Additional information: <white>http://getgrav.org/blog/changing-php-requirements</white>');
                $io->newLine();
                $io->writeln('Selfupgrade aborted.');
                $io->newLine();

                return 1;
            }

            if (!$this->overwrite && !$this->upgrader->isUpgradable()) {
                $io->writeln("You are already running the latest version of <green>Grav v{$local}</green>");
                $io->writeln("which was released on {$release}");

                if ($this->upgrader->isNextMajorAvailable()) {
                    $next = $this->upgrader->getNextMajorVersion();
                    $io->newLine();
                    $io->writeln("Grav <green>v{$next}</green> is out as a new major version, which selfupgrade does not install.");
                    $url = $this->upgrader->getMigrationUrl();
                    if ($url) {
                        $io->writeln("How to move to it: <white>{$url}</white>");
                    }
                }

                $config = Grav::instance()['config'];
                $schema = $config->get('versions.core.grav.schema');
                if ($schema !== GRAV_SCHEMA && version_compare($schema, GRAV_SCHEMA, '<')) {
                    $io->newLine();
                    $io->writeln('However post-install scripts have not been run.');
                    if (!$this->all_yes) {
                        $question = new ConfirmationQuestion(
                            'Would you like to run the scripts? [Y|n] ',
                            true
                        );
                        $answer = $io->askQuestion($question);
                    } else {
                        $answer = true;
                    }

                    if ($answer) {
                        // Finalize installation.
                        Install::instance()->finalize();

                        $io->write('  |- Running post-install scripts...  ');
                        $io->writeln("  |- <green>Success!</green>  ");
                        $io->newLine();
                    }
                }

                return 0;
            }

            Installer::isValidDestination(GRAV_ROOT . '/system');
            if (Installer::IS_LINK === Installer::lastErrorCode()) {
                $io->writeln('<red>ATTENTION:</red> Grav is symlinked, cannot upgrade, aborting...');
                $io->newLine();
                $io->writeln("You are currently running a symbolically linked Grav v{$local}. Latest available is v{$remote}.");

                return 1;
            }

            // not used but preloaded just in case!
            new ArrayInput([]);

            $io->writeln("Grav v<cyan>{$remote}</cyan> is now available [release date: {$release}].");
            $io->writeln('You are currently using v<cyan>' . GRAV_VERSION . '</cyan>.');

            if (!$this->all_yes) {
                $question = new ConfirmationQuestion(
                    'Would you like to read the changelog before proceeding? [y|N] ',
                    false
                );
                $answer = $io->askQuestion($question);

                if ($answer) {
                    $changelog = $this->upgrader->getChangelog(GRAV_VERSION);

                    $io->newLine();
                    foreach ($changelog as $version => $log) {
                        $title = $version . ' [' . $log['date'] . ']';
                        $content = preg_replace_callback('/\d\.\s\[\]\(#(.*)\)/', static function ($match) {
                            return "\n" . ucfirst((string) $match[1]) . ':';
                        }, (string) $log['content']);

                        $io->writeln($title);
                        $io->writeln(str_repeat('-', strlen($title)));
                        $io->writeln($content);
                        $io->newLine();
                    }

                    $question = new ConfirmationQuestion('Press [ENTER] to continue.', true);
                    $io->askQuestion($question);
                }

                $question = new ConfirmationQuestion('Would you like to upgrade now? [y|N] ', false);
                $answer = $io->askQuestion($question);

                if (!$answer) {
                    $io->writeln('Aborting...');
                    if (!$input->isInteractive()) {
                        // -n takes each prompt's default answer, and for this one that is No (#4459).
                        $io->writeln('Prompts are off (-n), so the default answer [N] was used. Run <cyan>bin/gpm selfupgrade -y</cyan> to upgrade without being asked.');
                    }

                    return 1;
                }
            }

            $io->newLine();
            $io->writeln("Preparing to upgrade to v<cyan>{$remote}</cyan>..");

            $io->write("  |- Downloading upgrade [{$this->formatBytes($update['size'])}]...     0%");
            $this->file = $this->download($update);

            $io->write('  |- Installing upgrade...  ');
            $this->operationTimerStart = microtime(true);
            $installation = $this->upgrade();

            $error = 0;
            if (!$installation) {
                $io->writeln("  |- <red>Installation failed or aborted.</red>");
                $io->newLine();
                $error = 1;
            } else {
                $io->writeln("  |- <green>Success!</green>  ");
                $io->newLine();
            }

            // The upgrade is done by now: a temporary folder that can't be removed (an open file,
            // or a VirtualBox shared folder's stale paths) is reported, not failed on (#4457).
            if ($this->tmp && is_dir($this->tmp)) {
                try {
                    Folder::delete($this->tmp);
                } catch (\Throwable $e) {
                    $io->writeln("  |- <yellow>Could not remove the temporary folder {$this->tmp}, delete it by hand:</yellow>");
                    $io->writeln('  |  ' . $e->getMessage());
                    $this->logUpgrade('warning', 'Could not remove the temporary folder: ' . $e->getMessage());
                }
            }

            return $error;
    }

    /**
     * @param array $package
     * @return string
     */
    private function download(array $package): string
    {
        $io = $this->getIO();

        $tmp_dir = Grav::instance()['locator']->findResource('tmp://', true, true);
        $this->tmp = $tmp_dir . '/grav-update-' . uniqid('', false);
        $options = [
            'timeout' => $this->timeout,
        ];

        $output = Response::get($package['download'], $options, $this->progress(...));

        Folder::create($this->tmp);

        $io->write("\x0D");
        $io->write("  |- Downloading upgrade [{$this->formatBytes($package['size'])}]...   100%");
        $io->newLine();

        file_put_contents($this->tmp . DS . $package['name'], $output);

        return $this->tmp . DS . $package['name'];
    }

    /**
     * @param array $preflight
     * @return bool
     */
    protected function handlePreflightReport(array $preflight): bool
    {
        $io = $this->getIO();
        $pending = $preflight['plugins_pending'] ?? [];
        $blocking = $preflight['blocking'] ?? [];
        $conflicts = $preflight['psr_log_conflicts'] ?? [];
        $monologConflicts = $preflight['monolog_conflicts'] ?? [];
        $warnings = $preflight['warnings'] ?? [];
        $incompatible = $preflight['incompatible_packages'] ?? [];
        $incompatibleBlocking = $incompatible['blocking'] ?? [];
        $incompatibleTarget = $incompatible['target'] ?? '';
        $isMajorMinorUpgrade = $preflight['is_major_minor_upgrade'] ?? null;
        if ($isMajorMinorUpgrade === null && $this->upgrader) {
            $isMajorMinorUpgrade = Upgrader::family($this->upgrader->getLocalVersion())
                !== Upgrader::family($this->upgrader->getRemoteVersion());
        }
        $isMajorMinorUpgrade = (bool)$isMajorMinorUpgrade;

        if ($warnings) {
            $io->newLine();
            $io->writeln('<magenta>Preflight warnings detected:</magenta>');
            foreach ($warnings as $warning) {
                $io->writeln('  • ' . $warning);
            }
        }

        // Filter out the incompatible-packages blocker (handled separately below)
        $filteredBlocking = array_filter($blocking, static function ($reason) {
            return !stripos($reason, 'not been marked as compatible');
        });

        if ($filteredBlocking && empty($pending)) {
            $io->newLine();
            $io->writeln('<red>Upgrade blocked:</red>');
            foreach ($filteredBlocking as $reason) {
                $io->writeln('  - ' . $reason);
            }

            return false;
        }

        if (empty($pending) && empty($conflicts) && empty($monologConflicts) && empty($incompatibleBlocking)) {
            return true;
        }

        if ($pending && $isMajorMinorUpgrade) {
            $local = $this->upgrader ? $this->upgrader->getLocalVersion() : 'unknown';
            $remote = $this->upgrader ? $this->upgrader->getRemoteVersion() : 'unknown';

            $io->newLine();
            $io->writeln('<yellow>The following packages need updating before Grav upgrade:</yellow>');
            foreach ($pending as $slug => $info) {
                $type = $info['type'] ?? 'plugin';
                $current = $info['current'] ?? 'unknown';
                $available = $info['available'] ?? 'unknown';
                $io->writeln(sprintf('  - %s (%s) %s → %s', $slug, $type, $current, $available));
            }

            $io->writeln('    › For major version upgrades (v' . $local . ' → v' . $remote . '), plugins must be updated to their latest');
            $io->writeln('      compatible versions BEFORE upgrading Grav core to ensure compatibility.');
            $io->writeln('      Please run `bin/gpm update` to update these packages, then retry self-upgrade.');

            $proceed = false;
            if (!$this->all_yes) {
                $question = new ConfirmationQuestion('Proceed anyway? [y|N] ', false);
                $proceed = $io->askQuestion($question);
            }

            if (!$proceed) {
                $io->writeln('Aborting self-upgrade. Run `bin/gpm update` first.');

                return false;
            }

            Install::allowPendingPackageOverride(true);
            $io->writeln('    › Proceeding despite pending plugin/theme updates.');
        }

        // Handle incompatible packages
        if ($incompatibleBlocking) {
            $io->newLine();
            $io->writeln('<yellow>The following enabled plugins/themes are not marked as compatible with Grav ' . $incompatibleTarget . ':</yellow>');
            foreach ($incompatibleBlocking as $slug => $info) {
                $type = $info['type'] ?? 'plugin';
                $ver = $info['version'] ?? 'unknown';
                $gravCompat = implode(', ', $info['compatibility']['grav'] ?? ['?']);
                $io->writeln(sprintf('  - %s (%s v%s) — compatible with: %s', $slug, $type, $ver, $gravCompat));
            }
            $io->writeln('    › Plugins/themes must be marked as compatible with Grav ' . $incompatibleTarget . ' before upgrading.');
            $io->writeln('      Either update the plugins, or disable them to proceed.');

            $choice = $this->all_yes ? 'abort' : $io->choice(
                'How would you like to proceed?',
                ['disable', 'continue', 'abort'],
                'abort'
            );

            if ($choice === 'abort') {
                $io->writeln('Aborting self-upgrade. Update or disable incompatible plugins first.');

                return false;
            }

            if ($choice === 'disable') {
                foreach (array_keys($incompatibleBlocking) as $slug) {
                    $this->disablePluginConfig($slug);
                    $io->writeln(sprintf('  - Disabled %s.', $slug));
                }
                $io->writeln('Continuing with incompatible plugins disabled.');
            } else {
                Install::allowIncompatibleOverride(true);
                $io->writeln('    › Proceeding despite incompatible plugins/themes.');
            }
        }

        // Show incompatible warnings (disabled packages) — informational only
        $incompatibleWarnings = $incompatible['warnings'] ?? [];
        if ($incompatibleWarnings) {
            $io->newLine();
            $io->writeln('<cyan>Disabled plugins/themes not yet compatible with Grav ' . $incompatibleTarget . ' (will not block upgrade):</cyan>');
            foreach ($incompatibleWarnings as $slug => $info) {
                $type = $info['type'] ?? 'plugin';
                $ver = $info['version'] ?? 'unknown';
                $io->writeln(sprintf('  - %s (%s v%s)', $slug, $type, $ver));
            }
        }

        $handled = $this->handleConflicts(
            $conflicts,
            static function (SymfonyStyle $io, array $conflicts): void {
                $io->newLine();
                $io->writeln('<yellow>Potential psr/log incompatibilities:</yellow>');
                foreach ($conflicts as $slug => $info) {
                    $requires = $info['requires'] ?? '*';
                    $io->writeln(sprintf('  - %s (requires psr/log %s)', $slug, $requires));
                }
            },
            'Update the plugin or add "replace": {"psr/log": "*"} to its composer.json and reinstall dependencies.',
            'Aborting self-upgrade. Adjust composer requirements or update affected plugins.',
            'Proceeding with potential psr/log incompatibilities still active.',
            'Disabled before upgrade because of psr/log conflict'
        );

        if (!$handled) {
            return false;
        }

        $handledMonolog = $this->handleConflicts(
            $monologConflicts,
            static function (SymfonyStyle $io, array $conflicts): void {
                $io->newLine();
                $io->writeln('<yellow>Potential Monolog logger API incompatibilities:</yellow>');
                foreach ($conflicts as $slug => $entries) {
                    foreach ($entries as $entry) {
                        $file = $entry['file'] ?? 'unknown file';
                        $method = $entry['method'] ?? 'add*';
                        $io->writeln(sprintf('  - %s (%s in %s)', $slug, $method, $file));
                    }
                }
            },
            'Update the plugin to use PSR-3 style logger methods (e.g. $logger->error()) before upgrading.',
            'Aborting self-upgrade. Update plugins to remove deprecated Monolog add* calls.',
            'Proceeding with potential Monolog API incompatibilities still active.',
            'Disabled before upgrade because of Monolog API conflict'
        );

        if (!$handledMonolog) {
            return false;
        }

        return true;
    }

    /**
     * @param array $conflicts
     * @param callable $printer
     * @param string $advice
     * @param string $abortMessage
     * @param string $continueMessage
     * @param string $disableNote
     * @return bool
     */
    private function handleConflicts(array $conflicts, callable $printer, string $advice, string $abortMessage, string $continueMessage, string $disableNote): bool
    {
        if (empty($conflicts)) {
            return true;
        }

        $io = $this->getIO();
        $printer($io, $conflicts);
        $io->writeln('    › ' . $advice);

        $choice = $this->all_yes ? 'abort' : $io->choice(
            'How would you like to proceed?',
            ['disable', 'continue', 'abort'],
            'abort'
        );

        if ($choice === 'abort') {
            $io->writeln($abortMessage);

            return false;
        }

        if ($choice === 'disable') {
            foreach (array_keys($conflicts) as $slug) {
                $this->disablePluginConfig($slug);
                $io->writeln(sprintf('  - Disabled plugin %s.', $slug));
            }
            $io->writeln('Continuing with conflicted plugins disabled.');

            return true;
        }

        $io->writeln($continueMessage);

        return true;
    }

    /**
     * @return bool
     */
    private function upgrade(): bool
    {
        $io = $this->getIO();
        $this->lastProgressMessage = null;

        $this->upgradeGrav($this->file);
        $this->finalizeStageTracking();

        $elapsed = null;
        if (null !== $this->operationTimerStart) {
            $elapsed = microtime(true) - $this->operationTimerStart;
            $this->operationTimerStart = null;
        }

        $errorCode = Installer::lastErrorCode();
        if ($errorCode) {
            $errorMsg = Installer::lastErrorMsg();

            $io->write("\x0D");
            // extra white spaces to clear out the buffer properly
            $io->writeln('  |- Installing upgrade...    <red>error</red>                             ');
            $io->writeln("  |  '- " . $errorMsg);
            if (!is_string($errorCode)) {
                $io->writeln(sprintf("  |  '- (installer error code: %d)", $errorCode));
            }

            $this->logUpgrade('error', $errorMsg, [
                'error_code' => $errorCode,
                'from' => GRAV_VERSION,
                'to' => $this->upgrader ? $this->upgrader->getRemoteVersion() : null,
                'package' => $this->file,
                'staging_dir' => $this->tmp,
                'php' => PHP_VERSION . ' (cli)',
                'exception' => $this->lastThrowable ? get_class($this->lastThrowable) : null,
            ]);

            if ($io->isVerbose()) {
                $io->writeln("  |  '- <yellow>diagnostics:</yellow>");
                $io->writeln('  |     - installer error code: ' . var_export($errorCode, true));
                $io->writeln('  |     - downloaded package: ' . ($this->file ?: '(none)'));
                $io->writeln('  |     - staging dir: ' . ($this->tmp ?: '(none)'));
                $io->writeln('  |     - PHP: ' . PHP_VERSION . ' (cli)');
                if (null !== $this->lastThrowable) {
                    $io->writeln('  |     - exception: ' . get_class($this->lastThrowable) . ' in ' . $this->lastThrowable->getFile() . ':' . $this->lastThrowable->getLine());
                    $io->writeln($this->lastThrowable->getTraceAsString());
                }
            } else {
                $io->writeln("  |  '- Re-run with <white>-v</white> for diagnostics; details were logged to <white>logs/grav.log</white>.");
            }

            return false;
        }

        if (null !== $elapsed) {
            $io->writeln(sprintf('  |- Safe upgrade staging completed in %s', $this->formatDuration($elapsed)));
        }

        $io->write("\x0D");
        // extra white spaces to clear out the buffer properly
        $io->writeln('  |- Installing upgrade...    <green>ok</green>                             ');

        $this->ensureExecutablePermissions();

        return true;
    }

    /**
     * @param array $progress
     * @return void
     */
    public function progress(array $progress): void
    {
        $io = $this->getIO();

        $io->write("\x0D");
        $io->write("  |- Downloading upgrade [{$this->formatBytes($progress['filesize']) }]... " . str_pad(
            (string) $progress['percent'],
            5,
            ' ',
            STR_PAD_LEFT
        ) . '%');
    }

    /**
     * @param int|float $size
     * @param int $precision
     * @return string
     */
    public function formatBytes($size, int $precision = 2): string
    {
        $base = log($size) / log(1024);
        $suffixes = ['', 'k', 'M', 'G', 'T'];

        return round(1024 ** ($base - floor($base)), $precision) . $suffixes[(int)floor($base)];
    }

    /**
     * @param string $zip
     * @return void
     */
    private function upgradeGrav(string $zip): void
    {
        $io = $this->getIO();

        try {
            $io->write("\x0D  |- Extracting update...                    ");
            $folder = Installer::unZip($zip, $this->tmp . '/zip');
            if ($folder === false) {
                throw new RuntimeException(Installer::lastErrorMsg());
            }
            $io->write("\x0D");
            $io->writeln('  |- Extracting update...    <green>ok</green>                ');

            $script = $folder . '/system/install.php';
            if ((file_exists($script) && $install = include $script) && is_callable($install)) {
                if (is_object($install) && method_exists($install, 'setProgressCallback')) {
                    $install->setProgressCallback(function (string $stage, string $message, ?int $percent = null, array $extra = []) {
                        $this->handleServiceProgress($stage, $message, $percent);
                    });
                }
                if (is_object($install) && method_exists($install, 'generatePreflightReport')) {
                    $report = $install->generatePreflightReport();
                    if (!$this->handlePreflightReport($report)) {
                        Installer::setError('Upgrade aborted due to preflight requirements.');

                        return;
                    }
                }
                $install($zip);
            } else {
                throw new RuntimeException('Uploaded archive file is not a valid Grav update package');
            }
        } catch (\Throwable $e) {
            // Catch Throwable (not just Exception) so a PHP Error/TypeError raised
            // by the bundled installer on a newer PHP runtime still produces a
            // meaningful message instead of an uncaught fatal with no context.
            $this->lastThrowable = $e;

            $message = $e->getMessage();
            if ($message === '') {
                $message = 'Unexpected ' . get_class($e) . ' during upgrade';
            }
            Installer::setError($message);

            $this->logUpgrade('error', 'Exception while staging upgrade: ' . $message, [
                'exception' => get_class($e),
                'where' => $e->getFile() . ':' . $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Log a self-upgrade event to logs/grav.log. Logging must never break the
     * upgrade itself, so any failure here is swallowed.
     *
     * @param string $level   Monolog level method (error|warning|info|debug)
     * @param string $message
     * @param array  $context
     * @return void
     */
    private function logUpgrade(string $level, string $message, array $context = []): void
    {
        try {
            $log = Grav::instance()['log'] ?? null;
            if ($log && is_callable([$log, $level])) {
                $log->{$level}('GPM self-upgrade: ' . $message, array_filter($context, static function ($value) {
                    return $value !== null;
                }));
            }
        } catch (\Throwable) {
            // Never let logging interfere with the upgrade flow.
        }
    }

    private function handleServiceProgress(string $stage, string $message, ?int $percent = null, array $extra = []): void
    {
        $this->trackStageProgress($stage, $message, $extra);

        if ($this->lastProgressMessage === $message) {
            return;
        }

        $this->lastProgressMessage = $message;
        $io = $this->getIO();
        $suffix = '';
        if (null !== $percent) {
            $suffix = sprintf(' (%d%%)', $percent);
        }
        $io->writeln(sprintf('  |- %s%s', $message, $suffix));
    }

    private function ensureExecutablePermissions(): void
    {
        $executables = [
            'bin/grav',
            'bin/plugin',
            'bin/gpm',
            'bin/composer.phar'
        ];

        foreach ($executables as $relative) {
            $path = GRAV_ROOT . '/' . $relative;
            if (!is_file($path) || is_link($path)) {
                continue;
            }

            $mode = @fileperms($path);
            $desired = ($mode & 0777) | 0111;
            if (($mode & 0111) !== 0111) {
                @chmod($path, $desired);
            }
        }
    }

    private function trackStageProgress(string $stage, string $message, array $extra = []): void
    {
        $now = microtime(true);

        if (null !== $this->currentProgressStage && $stage !== $this->currentProgressStage && null !== $this->currentStageStartedAt) {
            $elapsed = $now - $this->currentStageStartedAt;
            $this->emitStageSummary($this->currentProgressStage, $elapsed, $this->currentStageExtras);
            $this->currentStageExtras = [];
        }

        if ($stage !== $this->currentProgressStage) {
            $this->currentProgressStage = $stage;
            $this->currentStageStartedAt = $now;
            $this->currentStageExtras = [];
        }

        if (!isset($this->currentStageExtras['label'])) {
            $this->currentStageExtras['label'] = $message;
        }

        if ($extra) {
            $this->currentStageExtras = array_merge($this->currentStageExtras, $extra);
        }
    }

    private function finalizeStageTracking(): void
    {
        if (null !== $this->currentProgressStage && null !== $this->currentStageStartedAt) {
            $elapsed = microtime(true) - $this->currentStageStartedAt;
            $this->emitStageSummary($this->currentProgressStage, $elapsed, $this->currentStageExtras);
        }

        $this->currentProgressStage = null;
        $this->currentStageStartedAt = null;
        $this->currentStageExtras = [];
    }

    private function emitStageSummary(string $stage, float $seconds, array $extra = []): void
    {
        $io = $this->getIO();
        $label = $extra['label'] ?? ucfirst($stage);
        $modeText = '';
        if (isset($extra['mode'])) {
            $modeText = sprintf(' [%s]', $extra['mode']);
        }

        $io->writeln(sprintf('  |- %s completed in %s%s', $label, $this->formatDuration($seconds), $modeText));
    }

    private function formatDuration(float $seconds): string
    {
        if ($seconds < 1) {
            return sprintf('%0.3fs', $seconds);
        }

        $minutes = (int)floor($seconds / 60);
        $remaining = $seconds - ($minutes * 60);

        if ($minutes === 0) {
            return sprintf('%0.1fs', $remaining);
        }

        return sprintf('%dm %0.1fs', $minutes, $remaining);
    }

    /**
     * Mark a plugin as disabled by writing enabled:false to its user config.
     */
    protected function disablePluginConfig(string $slug): void
    {
        $slug = trim($slug);
        if ($slug === '') {
            return;
        }

        $configPath = GRAV_ROOT . '/user/config/plugins/' . $slug . '.yaml';
        Folder::create(dirname($configPath));

        $configuration = is_file($configPath) ? Yaml::parse(file_get_contents($configPath)) : [];
        if (!is_array($configuration)) {
            $configuration = [];
        }

        if (($configuration['enabled'] ?? true) === false) {
            return;
        }

        $configuration['enabled'] = false;
        file_put_contents($configPath, Yaml::dump($configuration));
    }
}
