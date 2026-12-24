<?php

use Grav\Common\Grav;

/**
 * A response body over the 2 MB streaming threshold is streamed in chunks
 * instead of echoed. Streaming used to end the output buffers after the
 * response headers had been emitted, and the buffer cleanup also removes
 * Content-Encoding, so a pre-compressed body (the API plugin's gzipped JSON)
 * went out without its Content-Encoding: gzip header (#4467).
 *
 * Headers can only be read back from a SAPI that sends them, so each case runs
 * in a child php-cgi, which prints them in front of the body.
 */
class GravStreamedResponseHeadersTest extends \Codeception\Test\Unit
{
    /**
     * @dataProvider bodySizes
     */
    public function testStreamingKeepsTheResponseContentEncoding(int $bytes): void
    {
        [$headers, $body] = $this->runCgi(<<<PHP
            ob_start();                                   // Grav's own buffer (InitializeProcessor)
            \$gz = gzencode(random_bytes({$bytes}), 1);
            \$response = new \\Grav\\Framework\\Psr7\\Response(200, [
                'Content-Type' => 'application/json',
                'Content-Encoding' => 'gzip',
                'Vary' => 'Accept-Encoding',
            ], \$gz);
            \$grav->header(\$response);                    // what process() and close() run
            if (!\$stream->invoke(\$grav, \$response->getBody())) {
                echo \$response->getBody();               // the buffered path
                ob_end_flush();
            }
            PHP);

        $this->assertSame('gzip', $headers['content-encoding'] ?? null, 'Content-Encoding was dropped');
        $this->assertSame('application/json', $headers['content-type'] ?? null);
        $this->assertSame("\x1f\x8b\x08", substr($body, 0, 3));
        $this->assertSame($bytes, strlen((string) gzdecode($body)));
    }

    public static function bodySizes(): array
    {
        return [
            'echoed (under 2 MB)' => [64 * 1024],
            'streamed (over 2 MB)' => [3 * 1024 * 1024],
        ];
    }

    public function testCleaningBuffersBeforeTheHeadersStillDropsAStaleContentEncoding(): void
    {
        // The Content-Encoding a discarded compression buffer left behind (PHP
        // GH-8218) must still go, so cleaning happens before the headers.
        [$headers, $body] = $this->runCgi(<<<'PHP'
            header('Content-Encoding: gzip');
            ob_start();
            echo 'discard me';
            $grav->cleanOutputBuffers();
            $grav->header(new \Grav\Framework\Psr7\Response(200, ['Content-Type' => 'text/plain'], ''));
            echo 'plain';
            PHP);

        $this->assertArrayNotHasKey('content-encoding', $headers);
        $this->assertSame('plain', $body);
    }

    /**
     * @return array{array<string,string>, string} lower-cased headers and the body
     */
    private function runCgi(string $code): array
    {
        $cgi = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi';
        if (!is_executable($cgi) || !function_exists('proc_open')) {
            $this->markTestSkipped('Needs php-cgi next to the PHP binary and proc_open().');
        }

        $autoload = var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true);
        $file = tempnam(sys_get_temp_dir(), 'grav-stream-') . '.php';
        file_put_contents($file, <<<PHP
            <?php
            require {$autoload};
            \$grav = (new ReflectionClass(\\Grav\\Common\\Grav::class))->newInstanceWithoutConstructor();
            \$stream = new ReflectionMethod(\\Grav\\Common\\Grav::class, 'streamResponseBody');

            PHP . $code . "\n");

        try {
            $process = proc_open(
                [$cgi, '-d', 'output_buffering=0', '-d', 'zlib.output_compression=0', '-d', 'display_errors=stderr', $file],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
        } finally {
            @unlink($file);
            @unlink(substr($file, 0, -4));
        }

        $this->assertSame(0, $exit, $stderr);
        [$head, $body] = explode("\r\n\r\n", (string) $stdout, 2) + [1 => ''];
        $headers = [];
        foreach (explode("\r\n", $head) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }

        return [$headers, $body];
    }
}
