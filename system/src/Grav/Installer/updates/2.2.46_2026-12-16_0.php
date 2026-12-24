<?php

/**
 * Pass the Authorization header on to PHP in an upgraded site's root `.htaccess`.
 *
 * Apache doesn't hand the `Authorization` header to PHP when PHP runs under
 * PHP-FPM or FastCGI, so `Authorization: Bearer` sign-in (the API plugin, MCP
 * connectors) arrives with no credentials. 2.2.46 copies the header into the
 * environment with a rewrite rule, and since `.htaccess` is never replaced by an
 * upgrade, this postflight carries the rule to existing sites.
 *
 * The block goes in directly after the `RewriteEngine On` line, where the shipped
 * file has it, using the file's own line endings. Best-effort and non-destructive:
 * nothing is written unless exactly one `RewriteEngine On` line exists and the file
 * doesn't already pass the header on in its own words (`%{HTTP:Authorization}`,
 * `HTTP_AUTHORIZATION` or `CGIPassAuth`), and a read-only `.htaccess` is left alone.
 * Plain PHP only, because the classes loaded during an upgrade are the old ones.
 */

return [
    'preflight' => null,
    'postflight' =>
        function (?string $file = null) {
            $file ??= GRAV_ROOT . '/.htaccess';
            if (!is_file($file) || !is_readable($file) || !is_writable($file)) {
                return;
            }

            $contents = file_get_contents($file);
            if (!is_string($contents) || preg_match('/HTTP:Authorization|HTTP_AUTHORIZATION|CGIPassAuth/i', $contents)) {
                return;
            }

            if (preg_match_all('/^[ \t]*RewriteEngine[ \t]+On\b[^\r\n]*(\r?\n)/mi', $contents, $matches, PREG_OFFSET_CAPTURE) !== 1) {
                return;
            }

            [$anchor, $offset] = $matches[0][0];
            $eol = $matches[1][0][0];
            $block = $eol
                . '## Begin - Authorization header' . $eol
                . '# Apache doesn\'t hand the Authorization header to PHP when PHP runs under PHP-FPM' . $eol
                . '# or FastCGI, so `Authorization: Bearer` sign-in (API and MCP clients) arrives' . $eol
                . '# with no credentials. Copy it into the environment when the client sent one.' . $eol
                . 'RewriteCond %{HTTP:Authorization} .' . $eol
                . 'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]' . $eol
                . '## End - Authorization header' . $eol;

            $insertAt = $offset + strlen($anchor);
            file_put_contents($file, substr($contents, 0, $insertAt) . $block . substr($contents, $insertAt));
        },
];
