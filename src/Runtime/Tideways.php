<?php declare(strict_types=1);

namespace Bref\Runtime;

use Bref\Bref;
use Bref\Context\Context;
// @phpcs:disable
use Bref\Event\Handler;
use Bref\Event\Http\HttpHandler;
use Bref\Listener\BrefEventSubscriber;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use Tideways\Profiler;

/**
 * Tideways (https://tideways.com) support, enabled when the `tideways` extension is loaded.
 *
 * - The process running the runtime loop is not a transaction: it runs for the whole life of the execution
 *   environment, waiting for invocations.
 * - With the `function` runtime, each invocation is a transaction (with the `fpm` and `console` runtimes,
 *   PHP-FPM and the command's process report their own).
 * - When the runtime runs the Tideways daemon in the execution environment (`BREF_TIDEWAYS_DAEMON`, set when
 *   `TIDEWAYS_APIKEY` is set), Bref waits for the daemon to finish sending data after each invocation:
 *   Lambda freezes the execution environment once the invocation is over, in the middle of what the daemon
 *   is sending. The response has already been sent: the client does not wait.
 *
 * @internal
 */
final class Tideways extends BrefEventSubscriber
{
    /** Bref's launcher closes connections on this address once the daemon has nothing in flight. */
    private const DAEMON_WAIT_ADDRESS = 'tcp://127.0.0.1:9138';

    public static function register(string $runtime): void
    {
        $extensionLoaded = class_exists(Profiler::class, false);
        $daemon = getenv('BREF_TIDEWAYS_DAEMON') === '1';
        if (! $extensionLoaded && ! $daemon) {
            return;
        }

        if ($extensionLoaded) {
            // The runtime loop itself (the extension starts profiling CLI scripts automatically)
            Profiler::ignoreTransaction();
            Profiler::stop();
        }

        Bref::events()->subscribe(new self($extensionLoaded && $runtime === 'function', $daemon));
    }

    public function __construct(
        private bool $profileInvocations,
        private bool $waitForDaemon,
    ) {
    }

    public function beforeInvoke(
        callable | Handler | RequestHandlerInterface $handler,
        mixed $event,
        Context $context,
    ): void {
        if (! $this->profileInvocations) {
            return;
        }

        Profiler::start();
        if ($handler instanceof HttpHandler || $handler instanceof RequestHandlerInterface) {
            Profiler::markAsWebTransaction();
        }
    }

    public function afterInvoke(
        callable | Handler | RequestHandlerInterface $handler,
        mixed $event,
        Context $context,
        mixed $result,
        Throwable | null $error = null,
    ): void {
        if ($this->profileInvocations) {
            // Unless Tideways named it from the framework (route, job…)
            if (! Profiler::getTransactionName()) {
                Profiler::setTransactionName((string) getenv('_HANDLER'));
            }
            if ($error) {
                Profiler::logException($error);
            }
            Profiler::stop();
        }

        if ($this->waitForDaemon) {
            self::waitForDaemon();
        }
    }

    private static function waitForDaemon(): void
    {
        $connection = @stream_socket_client(self::DAEMON_WAIT_ADDRESS, $errorCode, $errorMessage, 0.1);
        if ($connection === false) {
            return;
        }
        // The launcher stops waiting after 1 second
        stream_set_timeout($connection, 2);
        fread($connection, 1);
        fclose($connection);
    }
}
