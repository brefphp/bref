<?php declare(strict_types=1);

namespace Bref\FpmRuntime;

use Bref\Context\Context;
use Bref\Event\Http\HttpHandler;
use Bref\Event\Http\HttpRequestEvent;
use Bref\Event\Http\HttpResponseWriter;
use Bref\FpmRuntime\FastCgi\FastCgiCommunicationFailed;
use Bref\FpmRuntime\FastCgi\FastCgiRequest;
use Bref\FpmRuntime\FastCgi\StopReadingResponse;
use Bref\FpmRuntime\FastCgi\Timeout;
use Exception;
use hollodotme\FastCGI\Client;
use hollodotme\FastCGI\Exceptions\TimedoutException;
use hollodotme\FastCGI\Responses\Response;
use hollodotme\FastCGI\SocketConnections\UnixDomainSocket;
use RuntimeException;
use Throwable;

/**
 * Handles HTTP events coming from API Gateway/ALB by proxying them to PHP-FPM via FastCGI.
 *
 * Usage example:
 *
 *     $event = [get the Lambda event];
 *     $phpFpm = new FpmHandler('index.php');
 *     $phpFpm->start();
 *     $lambdaResponse = $phpFpm->handle($event);
 *     $phpFpm->stop();
 *     [send the $lambdaResponse];
 *
 * @internal
 */
final class FpmHandler extends HttpHandler
{
    private const SOCKET = '/tmp/.bref/php-fpm.sock';
    private const PID_FILE = '/tmp/.bref/php-fpm.pid';
    private const CONFIG = '/etc/php/php-fpm.conf';
    /**
     * We define this constant instead of using the PHP one because that avoids
     * depending on the pcntl extension.
     */
    private const SIGTERM = 15;

    private ?Client $client = null;
    private UnixDomainSocket $connection;
    private readonly string $handler;
    private readonly string $configFile;
    /** @var resource|null */
    private $fpm;
    /** The read of the previous response was stopped before its end (see handleRequest()). */
    private bool $previousResponseLeftUnread = false;

    public function __construct(string $handler, string $configFile = self::CONFIG)
    {
        $this->handler = $handler;
        $this->configFile = $configFile;
    }

    /**
     * Start the PHP-FPM process.
     *
     * @throws Exception
     */
    public function start(): void
    {
        // In case Lambda stopped our process (e.g. because of a timeout) we need to make sure PHP-FPM has stopped
        // as well and restart it
        if ($this->isReady()) {
            $this->killExistingFpm();
        }

        if (! is_dir(dirname(self::SOCKET))) {
            mkdir(dirname(self::SOCKET));
        }

        /**
         * --nodaemonize: we want to keep control of the process
         * --force-stderr: force logs to be sent to stderr, which will allow us to send them to CloudWatch
         * TODO set `max_execution_time` to the timeout of the Lambda function?
         */
        $command = [
            'php-fpm',
            '--nodaemonize',
            '--force-stderr',
            '--fpm-config',
            $this->configFile,
            // This setting is enabled by default for CLI invocations because it
            // improves performance. We disable if it for PHP-FPM manually
            // because it tanks performance by essentially disabling opcache
            '-d',
            'opcache.file_cache_only=0',
        ];
        // PHP-FPM ignores the file cache written by the CLI (their opcache system ID differs since PHP 8.4.28
        // and 8.5.13) and keeps compiled scripts in shared memory: writing them to the file cache only slows it
        // down. Only Bref's default file cache is disabled: a custom one can be a cache shipped with the code.
        if (ini_get('opcache.file_cache') === '/tmp') {
            $command[] = '-d';
            $command[] = 'opcache.file_cache=';
        }
        $resource = @proc_open($command, [], $pipes);

        if (! is_resource($resource)) {
            throw new RuntimeException('PHP-FPM failed to start');
        }
        $this->fpm = $resource;

        $this->client = new Client;
        $this->connection = new UnixDomainSocket(self::SOCKET, 1000, 900000);

        $this->waitUntilReady();
    }

    /**
     * @throws Exception
     */
    public function stop(): void
    {
        if ($this->isFpmRunning()) {
            // Give it less than a second to stop (500ms should be plenty enough time)
            // this is for the case where the script timed out: we reserve 1 second before the end
            // of the Lambda timeout, so we must kill everything and restart FPM in 1 second.
            $this->stopFpm(0.5);
            if ($this->isReady()) {
                throw new Exception('PHP-FPM cannot be stopped');
            }
        }
    }

    /**
     * @throws Exception
     */
    public function __destruct()
    {
        $this->stop();
    }

    /**
     * Send a GET request for `$uri` to the application and discard its response.
     *
     * Runs during the cold start: the init phase of a Lambda function has a full CPU, the first invocation
     * does not. The request compiles the files that the application loads to answer it, so that the first
     * invocation does not. It has the header `X-Bref-Warmup: 1`, which is removed from the requests of clients.
     *
     * `$uri` is a path (`/login?foo=bar`, the request has the host `localhost`) or an absolute URI
     * (`https://example.com/login`), for applications that depend on the domain.
     *
     * Never fails: an error or a timeout is logged, and PHP-FPM is restarted if it is still busy.
     */
    public function warmUp(string $uri, int $timeoutMs = 2000): void
    {
        $parts = parse_url($uri);
        $isPath = str_starts_with($uri, '/') && ! str_starts_with($uri, '//');
        $isAbsolute = isset($parts['scheme'], $parts['host']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true);
        if ($parts === false || (! $isPath && ! $isAbsolute)) {
            echo "Bref warm-up: the URI must be a path starting with `/` or an absolute http(s) URI, got `$uri`\n";
            return;
        }
        $host = $isAbsolute ? $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') : 'localhost';
        $scheme = $isAbsolute ? strtolower($parts['scheme']) : 'https';
        $path = $parts['path'] ?? '/';

        $start = hrtime(true);
        $event = new HttpRequestEvent([
            'version' => '2.0',
            'rawPath' => $path,
            'rawQueryString' => $parts['query'] ?? '',
            'headers' => [
                'host' => $host,
                'x-forwarded-proto' => $scheme,
                'user-agent' => 'Bref warm-up',
            ],
            'requestContext' => [
                'domainName' => $host,
                'http' => ['method' => 'GET', 'path' => $path, 'protocol' => 'HTTP/1.1', 'sourceIp' => '127.0.0.1'],
                'requestId' => 'bref-warmup',
            ],
            'isBase64Encoded' => false,
        ]);
        $context = new Context('bref-warmup', (int) (microtime(true) * 1000) + $timeoutMs, '', '');

        try {
            $request = $this->eventToFastCgiRequest($event, $context);
            $request->setCustomVar('HTTP_X_BREF_WARMUP', '1');
            $socketId = $this->client->sendAsyncRequest($this->connection, $request);
            $this->client->readResponse($socketId, $timeoutMs);
        } catch (Throwable $e) {
            printf("Bref warm-up GET %s failed after %d ms, Bref will restart PHP-FPM: %s %s\n", $uri, (int) ((hrtime(true) - $start) / 1e6), get_class($e), $e->getMessage());
            // The script may still be running in the only worker of PHP-FPM
            $this->stop();
            $this->start();
        }
    }

    /**
     * Proxy the API Gateway event to PHP-FPM and write its response: the status and headers first, then
     * the body as PHP-FPM sends it.
     *
     * The client gets the response as soon as PHP-FPM ends it, e.g. when the script calls
     * fastcgi_finish_request() to keep working after its response: this method returns when the script finishes.
     *
     * @throws FastCgiCommunicationFailed
     * @throws Timeout
     * @throws Exception
     */
    public function handleRequest(HttpRequestEvent $event, Context $context, HttpResponseWriter $responseWriter): void
    {
        // PHP-FPM may still be sending the previous response, or running its script
        if ($this->previousResponseLeftUnread) {
            echo "The previous response was not entirely read from PHP-FPM. Bref will restart PHP-FPM now.\n";
            $this->stop();
            $this->start();
            $this->previousResponseLeftUnread = false;
        }

        $request = $this->eventToFastCgiRequest($event, $context);

        // PHP-FPM sends its output packet by packet: the status and headers first, then the body.
        // Each packet is written as it comes.
        $outputBeforeBody = '';
        $request->addPassThroughCallbacks(function (string $output) use (&$outputBeforeBody, $responseWriter): void {
            try {
                $bodyStillWanted = $this->writeOutput($output, $outputBeforeBody, $responseWriter);
            } catch (Throwable $writeError) {
                // Thrown again after the read: in here, it would be reported as a failure of PHP-FPM
                throw new StopReadingResponse(previous: $writeError);
            }
            if (! $bodyStillWanted) {
                throw new StopReadingResponse;
            }
        });

        try {
            // Returns when PHP-FPM ends the response
            $this->readResponse($request, $context);
        } catch (StopReadingResponse $stop) {
            $this->previousResponseLeftUnread = true;
            $writeError = $stop->getPrevious();
            if ($writeError) {
                throw $writeError;
            }
            // The rest of the body is not wanted, e.g. the response is too big or the Lambda timeout is close:
            // end the invocation now, with the error that says why
            $responseWriter->end();

            return;
        }

        if (! $responseWriter->started()) {
            // PHP-FPM sends no output when it fails to start the request, such as running out of memory parsing the body
            if ($outputBeforeBody === '') {
                throw new FastCgiCommunicationFailed('PHP-FPM failed to start the request, the PHP-FPM logs contain the error');
            }
            // The output ended with the headers
            $this->startResponse($outputBeforeBody, $responseWriter);
        }
        $this->ensureStillRunning();
        $responseWriter->end();

        $this->waitUntilIdle($context);
    }

    /**
     * Write a packet of the output of PHP-FPM: the response starts once the headers are complete.
     *
     * @return bool False when the rest of the body is not wanted.
     */
    private function writeOutput(string $output, string &$outputBeforeBody, HttpResponseWriter $responseWriter): bool
    {
        if ($responseWriter->started()) {
            return $responseWriter->write($output);
        }

        $outputBeforeBody .= $output;
        $headersAreComplete = preg_match('#\r?\n\r?\n#', $outputBeforeBody) === 1;
        if (! $headersAreComplete) {
            return true;
        }

        return $this->startResponse($outputBeforeBody, $responseWriter);
    }

    /**
     * @param string $output The output of PHP-FPM up to the end of the headers, and the start of the body
     *                       that came with them.
     * @return bool False when the rest of the body is not wanted.
     */
    private function startResponse(string $output, HttpResponseWriter $responseWriter): bool
    {
        $response = new Response($output, '', 0);

        $headers = array_change_key_case($response->getHeaders(), CASE_LOWER);
        // The status code is returned separately, it is not an HTTP header
        unset($headers['status']);

        $responseWriter->start($response->getStatusCode(), $headers);

        return $responseWriter->write($response->getBody());
    }

    /**
     * Wait for the script of the last request to finish (it can run after its response, see handleRequest()).
     *
     * PHP-FPM has a single worker: it answers a request for an empty script once the previous script has finished.
     * Without this, the script would keep running after the invocation, frozen by Lambda until the next one.
     */
    private function waitUntilIdle(Context $context): void
    {
        // Like the request: until 1 second before the Lambda timeout
        $timeoutDelayInMs = max(1000, $context->getRemainingTimeInMillis() - 1000);
        try {
            $socketId = $this->client->sendAsyncRequest($this->connection, new FastCgiRequest('GET', __DIR__ . '/idle.php', ''));
            $this->client->readResponse($socketId, $timeoutDelayInMs);
        } catch (Throwable $e) {
            echo "{$context->getAwsRequestId()} The PHP script was still running after its response when the Lambda invocation was about to time out. Bref will now restart PHP-FPM. Original exception message: " . $e::class . " {$e->getMessage()}\n";
            $this->stop();
            $this->start();
        }
    }

    /**
     * Blocks until PHP-FPM ends the response: its output is given packet by packet to the callbacks
     * of the request.
     *
     * @throws FastCgiCommunicationFailed
     * @throws Timeout
     * @throws StopReadingResponse
     */
    private function readResponse(FastCgiRequest $request, Context $context): void
    {
        // The script will timeout 1 second before the remaining time
        // to allow some time for Bref/PHP-FPM to recover and cleanup
        $margin = 1000;
        $timeoutDelayInMs = max(1000, $context->getRemainingTimeInMillis() - $margin);

        try {
            $socketId = $this->client->sendAsyncRequest($this->connection, $request);

            $this->client->readResponse($socketId, $timeoutDelayInMs);
        } catch (TimedoutException) {
            $invocationId = $context->getAwsRequestId();
            echo "$invocationId The PHP script timed out. Bref will now restart PHP-FPM to start from a clean slate and flush the PHP logs. "
                . 'Timeouts can happen for example when trying to connect to a remote API or database, if this happens continuously check for those. '
                . "If you are using a RDS database, read this: https://bref.sh/docs/environment/database#vpc-databases-private-network\n";

            /**
             * Restart FPM so that the blocked script is 100% terminated and that its logs are flushed to stderr.
             *
             * - "why restart FPM?": if we don't, the previous request continues to execute on the next request
             * - "why not send a SIGUSR2 signal to FPM?": that was a promising approach because SIGUSR2
             *   causes FPM to cleanly stop the FPM worker that is stuck in a timeout/waiting state.
             *   It also causes all worker logs buffered by FPM to be written to stderr (great!).
             *   This takes a bit of time (a few ms), but it's faster than rebooting FPM entirely.
             *   However, the downside is that it doesn't "kill" the previous request execution:
             *   it merely stops the execution of the line of code that is waiting (e.g. "sleep()",
             *   "file_get_contents()", ...) and continues to the next line. That's super weird!
             *   So SIGUSR2 isn't a great solution in the end.
             */
            $this->stop();
            $this->start();

            // Throw an exception so that:
            // - this is reported as a Lambda execution error ("error rate" metrics are accurate)
            // - the CloudWatch logs correctly reflect that an execution error occurred
            // - the 500 response is the same as if an exception happened in Bref
            throw new Timeout($timeoutDelayInMs, $context->getAwsRequestId());
        } catch (StopReadingResponse $e) {
            throw $e;
        } catch (Throwable $e) {
            printf(
                "Error communicating with PHP-FPM to read the HTTP response. Bref will restart PHP-FPM now. Original exception message: %s %s\n",
                $e::class,
                $e->getMessage()
            );

            // Restart PHP-FPM: in some cases PHP-FPM is borked, that's the only way we can recover
            $this->stop();
            $this->start();

            throw new FastCgiCommunicationFailed;
        }
    }

    /**
     * @throws Exception If the PHP-FPM process is not running anymore.
     */
    private function ensureStillRunning(): void
    {
        if (! $this->isFpmRunning()) {
            throw new Exception('PHP-FPM has stopped for an unknown reason');
        }
    }

    /**
     * @throws Exception
     */
    private function waitUntilReady(): void
    {
        // No time limit: a crash is detected below, and Lambda limits the time it takes (the init phase, or the invocation
        // when PHP-FPM restarts). Applications with `opcache.preload` can take several seconds to start with little CPU.
        while (! $this->isReady()) {
            usleep(5000); // 5ms

            // If the process has crashed we can stop immediately
            if (! $this->isFpmRunning()) {
                // The output of FPM is in the stderr of the Lambda process
                throw new Exception('PHP-FPM failed to start');
            }
        }
    }

    private function isReady(): bool
    {
        clearstatcache(false, self::SOCKET);

        return file_exists(self::SOCKET);
    }

    private function eventToFastCgiRequest(HttpRequestEvent $event, Context $context): FastCgiRequest
    {
        $request = new FastCgiRequest($event->getMethod(), $this->handler, $event->getBody());
        $request->setRequestUri($event->getUri());
        $request->setRemoteAddress('127.0.0.1');
        $request->setRemotePort($event->getRemotePort());
        $request->setServerAddress('127.0.0.1');
        $request->setServerName($event->getServerName());
        $request->setServerProtocol($event->getProtocol());
        $request->setServerPort($event->getServerPort());
        $request->setCustomVar('PATH_INFO', $event->getPath());
        $request->setCustomVar('QUERY_STRING', $event->getQueryString());
        $request->setCustomVar('LAMBDA_INVOCATION_CONTEXT', json_encode($context, JSON_THROW_ON_ERROR));
        // Same variables as in the other runtimes, see LambdaRuntime::processNextEvent()
        $request->setCustomVar('LAMBDA_REQUEST_ID', $context->getAwsRequestId());
        $request->setCustomVar('_X_AMZN_TRACE_ID', $context->getTraceId());
        $request->setCustomVar('LAMBDA_REQUEST_CONTEXT', json_encode($event->getRequestContext(), JSON_THROW_ON_ERROR));

        if ($event->isHttps()) {
            $request->setCustomVar('HTTPS', 'on');
        }

        // REMOTE_ADDR stays 127.0.0.1: applications list it in their trusted proxies
        $clientIp = $event->getClientIp();
        if ($clientIp !== null) {
            $request->setCustomVar('BREF_CLIENT_IP', $clientIp);
        }

        $contentType = $event->getContentType();
        if ($contentType) {
            $request->setContentType($contentType);
        }
        foreach ($event->getHeaders() as $header => $values) {
            foreach ($values as $value) {
                $key = 'HTTP_' . strtoupper(str_replace('-', '_', (string) $header));
                $request->setCustomVar($key, $value);
            }
        }

        return $request;
    }

    /**
     * This method makes sure to kill any existing PHP-FPM process.
     *
     * @throws Exception
     */
    private function killExistingFpm(): void
    {
        // Never seen this happen but just in case
        if (! file_exists(self::PID_FILE)) {
            unlink(self::SOCKET);
            return;
        }

        $pid = (int) file_get_contents(self::PID_FILE);

        // Never seen this happen but just in case
        if ($pid <= 0) {
            echo "PHP-FPM's PID file contained an invalid PID, assuming PHP-FPM isn't running.\n";
            unlink(self::SOCKET);
            unlink(self::PID_FILE);
            return;
        }

        // Check if the process is running
        if (posix_getpgid($pid) === false) {
            // PHP-FPM is not running anymore, we can cleanup
            unlink(self::SOCKET);
            unlink(self::PID_FILE);
            return;
        }

        // The PID could be reused by our new process: let's not kill ourselves
        // See https://github.com/brefphp/bref/pull/645
        if ($pid === posix_getpid()) {
            unlink(self::SOCKET);
            unlink(self::PID_FILE);
            return;
        }

        echo "PHP-FPM seems to be running already. This might be because Lambda stopped the bootstrap process but didn't leave us an opportunity to stop PHP-FPM (did Lambda timeout?). Stopping PHP-FPM now to restart from a blank slate.\n";

        // The previous PHP-FPM process is running, let's try to kill it properly
        $result = posix_kill($pid, self::SIGTERM);
        if ($result === false) {
            echo "PHP-FPM's PID file contained a PID that doesn't exist, assuming PHP-FPM isn't running.\n";
            unlink(self::SOCKET);
            unlink(self::PID_FILE);
            return;
        }
        $this->waitUntilStopped($pid);
        unlink(self::SOCKET);
        unlink(self::PID_FILE);
    }

    /**
     * Wait until PHP-FPM has stopped.
     *
     * @throws Exception
     */
    private function waitUntilStopped(int $pid): void
    {
        $wait = 5000; // 5ms
        $timeout = 1000000; // 1 sec
        $elapsed = 0;
        while (posix_getpgid($pid) !== false) {
            usleep($wait);
            $elapsed += $wait;
            if ($elapsed > $timeout) {
                throw new Exception('Timeout while waiting for PHP-FPM to stop');
            }
        }
    }

    public function stopFpm(float $timeout): void
    {
        if (! $this->fpm) {
            return;
        }

        $timeoutMicro = microtime(true) + $timeout;
        if ($this->isFpmRunning()) {
            $pid = proc_get_status($this->fpm)['pid'];
            // SIGTERM
            @posix_kill($pid, 15);
            do {
                usleep(1000);
                // @phpstan-ignore-next-line
            } while ($this->isFpmRunning() && microtime(true) < $timeoutMicro);

            // @phpstan-ignore-next-line
            if ($this->isFpmRunning()) {
                // SIGKILL
                @posix_kill($pid, 9);
                usleep(1000);
            }
        }

        proc_close($this->fpm);
        $this->fpm = null;
    }

    private function isFpmRunning(): bool
    {
        return $this->fpm && proc_get_status($this->fpm)['running'];
    }
}
