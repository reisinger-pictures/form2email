<?php

namespace Form2Email\Tests;

use PHPUnit\Framework\TestCase;

final class NativeBootstrapTest extends TestCase
{
    /**
     * A native installation has no vendor directory. The real entry point
     * must process a preflight request without attempting mail delivery.
     *
     * @return void
     */
    public function testCleanNativeInstallationCanBootstrap(): void
    {
        $root = dirname(__DIR__);
        $dir = sys_get_temp_dir() . '/form-native-' . bin2hex(random_bytes(8));
        mkdir($dir);
        mkdir($dir . '/src');
        try {
            copy($root . '/index.php', $dir . '/index.php');
            copy($root . '/mailer.php', $dir . '/mailer.php');
            copy($root . '/src/functions.php', $dir . '/src/functions.php');
            file_put_contents($dir . '/config.php', '<?php return ["domains" => ["example.test" => ["mailer_type" => "native"]]];');
            $script = '$_SERVER["HTTP_ORIGIN"] = "https://example.test"; '
                . '$_SERVER["REQUEST_METHOD"] = "OPTIONS"; '
                . 'register_shutdown_function(static function () { echo http_response_code(); }); '
                . 'require "index.php";';
            $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir);
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $stderr);
            self::assertSame('200', $stdout);
            self::assertSame('', $stderr);
        } finally {
            foreach (['index.php', 'mailer.php', 'src/functions.php', 'config.php'] as $file) {
                if (is_file($dir . '/' . $file)) {
                    unlink($dir . '/' . $file);
                }
            }
            rmdir($dir . '/src');
            rmdir($dir);
        }
    }
}
