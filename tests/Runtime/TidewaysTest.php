<?php declare(strict_types=1);

namespace Bref\Test\Runtime;

use Bref\Runtime\LambdaRuntime;
use Bref\Runtime\Tideways;
use Bref\Test\RuntimeTestCase;
use RuntimeException;
use Tideways\Profiler;

class TidewaysTest extends RuntimeTestCase
{
    private LambdaRuntime $runtime;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runtime = new LambdaRuntime('localhost:8126', 'phpunit');
        putenv('_HANDLER=handler.php');
    }

    protected function tearDown(): void
    {
        putenv('_HANDLER');
        putenv('BREF_TIDEWAYS_DAEMON');
        if (class_exists(Profiler::class, false)) {
            Profiler::$calls = [];
            Profiler::$transactionName = null;
        }
        parent::tearDown();
    }

    public function test nothing happens without the extension or the daemon()
    {
        if (class_exists(Profiler::class, false)) {
            $this->markTestSkipped('The fake Tideways extension was loaded by another test');
        }

        Tideways::register('function');

        $this->givenAnEvent([]);
        $this->runtime->processNextEvent(fn () => 'ok');

        $this->assertInvocationResult('ok');
    }

    public function test the runtime loop is not profiled()
    {
        $this->loadExtension();

        Tideways::register('fpm');

        $this->assertSame(['ignoreTransaction', 'stop'], Profiler::$calls);
    }

    public function test each invocation of the function runtime is profiled()
    {
        $this->loadExtension();
        Tideways::register('function');
        Profiler::$calls = [];

        $this->givenAnEvent([]);
        $this->runtime->processNextEvent(fn () => 'ok');

        $this->assertSame(['start', 'setTransactionName(handler.php)', 'stop'], Profiler::$calls);
    }

    public function test the name given by Tideways is kept()
    {
        $this->loadExtension();
        Tideways::register('function');
        Profiler::$calls = [];
        Profiler::$transactionName = 'App\\Jobs\\SendEmail';

        $this->givenAnEvent([]);
        $this->runtime->processNextEvent(fn () => 'ok');

        $this->assertSame(['start', 'stop'], Profiler::$calls);
    }

    public function test exceptions are reported()
    {
        $this->loadExtension();
        Tideways::register('function');
        Profiler::$calls = [];

        $this->givenAnEvent([]);
        $this->runtime->processNextEvent(fn () => throw new RuntimeException('boom'));

        $this->assertSame(['start', 'setTransactionName(handler.php)', 'logException(boom)', 'stop'], Profiler::$calls);
    }

    public function test invocations of the fpm runtime are left to PHP FPM()
    {
        $this->loadExtension();
        Tideways::register('fpm');
        Profiler::$calls = [];

        $this->givenAnEvent([]);
        $this->runtime->processNextEvent(fn () => 'ok');

        $this->assertSame([], Profiler::$calls);
    }

    public function test Bref waits for the daemon after each invocation()
    {
        putenv('BREF_TIDEWAYS_DAEMON=1');
        Tideways::register('fpm');
        // Stands for Bref's launcher: closes the connection once the daemon has sent its data
        $server = stream_socket_server('tcp://127.0.0.1:9138');
        $this->assertNotFalse($server);

        $this->givenAnEvent([]);
        $start = microtime(true);
        $pid = pcntl_fork();
        if ($pid === 0) {
            $connection = stream_socket_accept($server, 5);
            usleep(300_000);
            fclose($connection);
            exit(0);
        }
        $this->runtime->processNextEvent(fn () => 'ok');
        pcntl_waitpid($pid, $status);
        fclose($server);

        $this->assertGreaterThanOrEqual(0.3, microtime(true) - $start);
    }

    public function test Bref does not wait when the daemon does not run()
    {
        putenv('BREF_TIDEWAYS_DAEMON=1');
        Tideways::register('fpm');

        $this->givenAnEvent([]);
        $start = microtime(true);
        $this->runtime->processNextEvent(fn () => 'ok');

        $this->assertLessThan(0.3, microtime(true) - $start);
    }

    private function loadExtension(): void
    {
        require_once __DIR__ . '/Tideways/Profiler.php';
    }
}
