<?php

class HtaccessAuthorizationTest extends \PHPUnit\Framework\TestCase
{
    private const UPDATE = '/system/src/Grav/Installer/updates/2.2.46_2026-12-16_0.php';
    private const RULE = "RewriteEngine On\n\n## Begin - Authorization header\n";

    /**
     * Apache doesn't hand the Authorization header to PHP-FPM or FastCGI, so both
     * shipped copies must copy it into the environment, first thing after the
     * rewrite engine is turned on (#4469).
     */
    public function testShippedHtaccessPassesTheAuthorizationHeader(): void
    {
        foreach (['.htaccess', 'webserver-configs/htaccess.txt'] as $file) {
            $contents = (string) file_get_contents(GRAV_ROOT . '/' . $file);
            self::assertStringContainsString(self::RULE, $contents, $file);
            self::assertStringContainsString("RewriteCond %{HTTP:Authorization} .\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n", $contents, $file);
        }
    }

    public function testUpgradeTurnsThePreviousHtaccessIntoTheShippedOne(): void
    {
        $update = require GRAV_ROOT . self::UPDATE;
        $file = tempnam(sys_get_temp_dir(), 'htaccess');

        try {
            copy(GRAV_ROOT . '/tests/fake/htaccess-2.2.45.txt', $file);
            $update['postflight']($file);
            self::assertSame(file_get_contents(GRAV_ROOT . '/.htaccess'), file_get_contents($file));

            $update['postflight']($file);
            self::assertSame(file_get_contents(GRAV_ROOT . '/.htaccess'), file_get_contents($file), 'A second run changes nothing.');
        } finally {
            @unlink($file);
        }
    }

    public function testUpgradeKeepsWindowsLineEndings(): void
    {
        $update = require GRAV_ROOT . self::UPDATE;
        $file = tempnam(sys_get_temp_dir(), 'htaccess');

        try {
            file_put_contents($file, str_replace("\n", "\r\n", (string) file_get_contents(GRAV_ROOT . '/tests/fake/htaccess-2.2.45.txt')));
            $update['postflight']($file);
            $new = (string) file_get_contents($file);
            self::assertSame(str_replace("\n", "\r\n", (string) file_get_contents(GRAV_ROOT . '/.htaccess')), $new);
            self::assertStringNotContainsString("\r\r", $new);
        } finally {
            @unlink($file);
        }
    }

    public function testUpgradeLeavesOtherFilesAlone(): void
    {
        $update = require GRAV_ROOT . self::UPDATE;
        $file = tempnam(sys_get_temp_dir(), 'htaccess');

        try {
            $cases = [
                // Already passes the header on, in its own words.
                "RewriteEngine On\nSetEnvIf Authorization \"(.*)\" HTTP_AUTHORIZATION=\$1\n",
                "RewriteEngine on\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization},L]\n",
                "CGIPassAuth On\nRewriteEngine On\n",
                // No rewrite engine, or more than one: nowhere safe to put it.
                "Options -Indexes\n",
                "# RewriteEngine On\n",
                "RewriteEngine On\n<IfModule mod_rewrite.c>\nRewriteEngine On\n</IfModule>\n",
            ];
            foreach ($cases as $case) {
                file_put_contents($file, $case);
                $update['postflight']($file);
                self::assertSame($case, file_get_contents($file), $case);
            }
        } finally {
            @unlink($file);
        }
    }
}
