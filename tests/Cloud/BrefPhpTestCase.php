<?php declare(strict_types=1);

namespace Bref\Test\Cloud;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\Process;

/**
 * Runs `bref.php` files in a separate process, like the `bref` CLI does, because `Bref\Cloud` keeps
 * the configuration in static properties and prints it when the script ends.
 */
abstract class BrefPhpTestCase extends TestCase
{
    /** The directory of the application, where `bref.php` runs. */
    protected string $appDir;

    protected function setUp(): void
    {
        $this->appDir = sys_get_temp_dir() . '/bref-php-test-' . bin2hex(random_bytes(4));
        $this->createFile('public/index.php', '<?php');
        $this->createFile('public/robots.txt', '');
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->appDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->appDir);
    }

    protected function createFile(string $path, string $content): void
    {
        $file = $this->appDir . '/' . $path;
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $content);
    }

    /**
     * Runs a `bref.php` file and returns the configuration it prints.
     *
     * @param string                      $code The content of `bref.php`, where `Cloud`, `Laravel`, `Rate` and `Symfony` are imported.
     * @param array<string, string|false> $env  Environment variables, e.g. those set by the `bref` CLI: `BREF_CLI_ENV`, `dev` by default, `false` unsets it.
     */
    protected function brefPhp(string $code, array $env = []): array
    {
        $process = $this->runBrefPhp($code, $env);
        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Asserts that a `bref.php` file fails with an error, and returns everything it printed.
     */
    protected function assertBrefPhpFails(string $code, string $expectedError, array $env = []): string
    {
        $process = $this->runBrefPhp($code, $env);
        self::assertNotSame(0, $process->getExitCode());
        $output = $process->getOutput() . $process->getErrorOutput();
        self::assertStringContainsString($expectedError, $output);

        return $output;
    }

    /**
     * The apps of a configuration, with their packages (`package` and `assets`) instead of the
     * `${packages:…}` references to them.
     */
    protected static function appsWithPackages(array $config): array
    {
        return array_map(function (array $app) use ($config): array {
            foreach (['package', 'assets'] as $key) {
                if (isset($app[$key])) {
                    self::assertMatchesRegularExpression('/^\$\{packages:(a[0-9a-f]{8})\}$/', $app[$key]);
                    $id = substr($app[$key], strlen('${packages:'), -1);
                    self::assertArrayHasKey($id, $config['packages']);
                    $app[$key] = $config['packages'][$id];
                }
            }

            return $app;
        }, $config['apps']);
    }

    /**
     * Runs a `bref.php` file and returns the only app of the configuration it prints.
     *
     * @param array<string, string> $env
     */
    protected function app(string $code, array $env = []): array
    {
        $apps = self::appsWithPackages($this->brefPhp($code, $env));
        self::assertCount(1, $apps);

        return $apps[0];
    }

    private function runBrefPhp(string $code, array $env = []): Process
    {
        $autoloader = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $this->createFile('bref.php', "<?php\n\nrequire " . var_export($autoloader, true) . ";\n\nuse Bref\\Cloud;\nuse Bref\\Cloud\\Laravel;\nuse Bref\\Cloud\\Rate;\nuse Bref\\Cloud\\Symfony;\n\n$code\n");

        $process = new Process([PHP_BINARY, 'bref.php'], $this->appDir, [
            'BREF_CLI_ENV' => 'dev',
            // Could be set in the environment of the tests
            'BREF_CLI_TEAM' => false,
            ...$env,
        ]);
        $process->run();

        return $process;
    }
}
