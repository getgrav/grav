<?php

/**
 * @package    Grav\Console
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Console\Application;

use Grav\Console\Cli\BackupCommand;
use Grav\Console\Cli\CacheCleanupCommand;
use Grav\Console\Cli\CleanCommand;
use Grav\Console\Cli\ClearCacheCommand;
use Grav\Console\Cli\ComposerCommand;
use Grav\Console\Cli\InstallCommand;
use Grav\Console\Cli\LogRotateCommand;
use Grav\Console\Cli\LogViewerCommand;
use Grav\Console\Cli\NewProjectCommand;
use Grav\Console\Cli\PageIdsCommand;
use Grav\Console\Cli\PageSystemValidatorCommand;
use Grav\Console\Cli\SandboxCommand;
use Grav\Console\Cli\SchedulerCommand;
use Grav\Console\Cli\SecurityCommand;
use Grav\Console\Cli\ServerCommand;
use Grav\Console\Cli\YamlLinterCommand;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class GravApplication
 * @package Grav\Console\Application
 */
class GravApplication extends Application
{
    public function __construct(string $name = 'UNKNOWN', string $version = 'UNKNOWN')
    {
        parent::__construct($name, $version);

        $this->addCommands([
            new InstallCommand(),
            new ComposerCommand(),
            new SandboxCommand(),
            new CleanCommand(),
            new ClearCacheCommand(),
            new CacheCleanupCommand(),
            new BackupCommand(),
            new NewProjectCommand(),
            new SchedulerCommand(),
            new SecurityCommand(),
            new LogViewerCommand(),
            new LogRotateCommand(),
            new YamlLinterCommand(),
            new ServerCommand(),
            new PageSystemValidatorCommand(),
            new PageIdsCommand(),
        ]);
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        if ($input->hasParameterOption('--version-only', true)) {
            $output->writeln($this->getVersion());

            return 0;
        }

        return parent::doRun($input, $output);
    }

    /**
     * @return InputDefinition
     */
    protected function getDefaultInputDefinition(): InputDefinition
    {
        $inputDefinition = parent::getDefaultInputDefinition();
        $inputDefinition->addOption(
            new InputOption(
                '--version-only',
                '',
                InputOption::VALUE_NONE,
                'Display only the Grav version'
            )
        );

        return $inputDefinition;
    }
}
