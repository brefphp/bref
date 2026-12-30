<?php declare(strict_types=1);

namespace Bref\Runtime;

use Bref\Bref;
use Bref\Context\Context;
use Bref\Context\ContextBuilder;
use Bref\Event\Handler;
use Bref\Event\Http\HttpHandler;
use Bref\Event\Http\HttpRequestEvent;
use Bref\Event\Http\HttpResponseWriter;
use Bref\Event\Http\Psr15Handler;
use CurlHandle;
use Exception;
use JsonException;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Throwable;

/**
 * Client for the AWS Lambda runtime API.
 *
 * This allows to interact with the API and:
 *
 * - fetch events to process
 * - signal errors
 * - send invocation responses
 *
 * It is intentionally dependency-free to keep cold starts as low as possible.
 *
 * Usage example:
 *
 *     $lambdaRuntime = LambdaRuntime::fromEnvironmentVariable();
 *     $lambdaRuntime->processNextEvent(function ($event) {
 *         return <response>;
 *     });
 *
 * @internal
 */
final class LambdaRuntime
{
    /**
     * Error messages can contain invalid UTF-8 (e.g. a database error quoting the data): reporting
     * the error must never fail because of it, else the original error would be lost.
     */
    private const ERROR_JSON_FLAGS = JSON_INVALID_UTF8_SUBSTITUTE;

    private ?CurlHandle $curlHandleNext = null;
    private ?CurlHandle $curlHandleResult = null;
    private readonly string $apiUrl;
    private readonly Invoker $invoker;
    private readonly string $runtime;
    /** Sends the response of the current invocation. */
    private ?ResponseSender $responseSender = null;

    public static function fromEnvironmentVariable(string $runtime): self
    {
        return new self((string) getenv('AWS_LAMBDA_RUNTIME_API'), $runtime);
    }

    public function __construct(string $apiUrl, string $runtime)
    {
        if ($apiUrl === '') {
            die('At the moment lambdas can only be executed in an Lambda environment');
        }

        $this->apiUrl = $apiUrl;
        $this->invoker = new Invoker;
        $this->runtime = $runtime;
    }

    public function __destruct()
    {
        $this->closeCurlHandleNext();
        $this->closeCurlHandleResult();
    }

    /**
     * Process the next event.
     *
     * @param Handler|RequestHandlerInterface|callable $handler If it is a callable, it takes two parameters, an $event parameter (mixed) and a $context parameter (Context) and must return anything serializable to JSON.
     *
     * Example:
     *
     *     $lambdaRuntime->processNextEvent(function ($event, Context $context) {
     *         return 'Hello ' . $event['name'] . '. We have ' . $context->getRemainingTimeInMillis()/1000 . ' seconds left';
     *     });
     * @return bool true if event was successfully handled
     * @throws Exception
     */
    public function processNextEvent(Handler | RequestHandlerInterface | callable $handler): bool
    {
        [$event, $context] = $this->waitNextInvocation();

        // Expose the context in an environment variable
        $this->setEnv('LAMBDA_INVOCATION_CONTEXT', json_encode($context, JSON_THROW_ON_ERROR));
        // These are used for logging/tracing purposes
        $this->setEnv('LAMBDA_REQUEST_ID', $context->getAwsRequestId());
        $this->setEnv('_X_AMZN_TRACE_ID', $context->getTraceId());

        $this->responseSender = null;
        try {
            ColdStartTracker::invocationStarted();

            Bref::events()->beforeInvoke($handler, $event, $context);

            $this->ping();

            $httpHandler = $handler instanceof RequestHandlerInterface ? new Psr15Handler($handler) : $handler;
            if ($httpHandler instanceof HttpHandler) {
                // HTTP handlers do not return a result: they write the HTTP response
                $result = null;
                $this->writeHttpResponse($httpHandler, $event, $context);
            } else {
                $result = $this->invoker->invoke($handler, $event, $context);
                $this->sendResponse($context, $result);
            }
        } catch (Throwable $e) {
            $this->signalFailure($context->getAwsRequestId(), $e, $event);

            try {
                Bref::events()->afterInvoke($handler, $event, $context, null, $e);
            } catch (Throwable $e) {
                $this->logError($e, $context->getAwsRequestId());
            }

            return false;
        }

        // Any error in the afterInvoke hook happens after the response has been sent,
        // we can no longer mark the invocation as failed. Instead we log the error.
        try {
            Bref::events()->afterInvoke($handler, $event, $context, $result);
        } catch (Throwable $e) {
            $this->logError($e, $context->getAwsRequestId());

            return false;
        }

        return true;
    }

    /**
     * Wait for the next lambda invocation and retrieve its data.
     *
     * This call is blocking because the Lambda runtime API is blocking.
     *
     * @return array{0: mixed, 1: Context}
     *
     * @see https://docs.aws.amazon.com/lambda/latest/dg/runtimes-api.html#runtimes-api-next
     */
    private function waitNextInvocation(): array
    {
        if ($this->curlHandleNext === null) {
            $this->curlHandleNext = curl_init("http://$this->apiUrl/2018-06-01/runtime/invocation/next");
            curl_setopt($this->curlHandleNext, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($this->curlHandleNext, CURLOPT_FAILONERROR, true);
            // Set a custom user agent so that AWS can estimate Bref usage in custom runtimes
            $phpVersion = substr(PHP_VERSION, 0, strpos(PHP_VERSION, '.', 2));
            curl_setopt($this->curlHandleNext, CURLOPT_USERAGENT, "bref/$this->runtime/$phpVersion");
        }

        // Retrieve invocation ID
        $contextBuilder = new ContextBuilder;
        curl_setopt($this->curlHandleNext, CURLOPT_HEADERFUNCTION, function ($ch, $header) use ($contextBuilder) {
            if (! preg_match('/:\s*/', $header)) {
                return strlen($header);
            }
            [$name, $value] = preg_split('/:\s*/', $header, 2);
            $name = strtolower($name);
            $value = trim($value, " \t\r\n");
            if ($name === 'lambda-runtime-aws-request-id') {
                $contextBuilder->setAwsRequestId($value);
            }
            if ($name === 'lambda-runtime-deadline-ms') {
                $contextBuilder->setDeadlineMs(intval($value));
            }
            if ($name === 'lambda-runtime-invoked-function-arn') {
                $contextBuilder->setInvokedFunctionArn($value);
            }
            if ($name === 'lambda-runtime-trace-id') {
                $contextBuilder->setTraceId($value);
            }

            return strlen($header);
        });

        // Retrieve body
        $body = '';
        curl_setopt($this->curlHandleNext, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$body) {
            $body .= $chunk;

            return strlen($chunk);
        });

        curl_exec($this->curlHandleNext);
        if (curl_errno($this->curlHandleNext) > 0) {
            $message = curl_error($this->curlHandleNext);
            $this->closeCurlHandleNext();
            throw new Exception('Failed to fetch next Lambda invocation: ' . $message);
        }
        if ($body === '') {
            throw new Exception('Empty Lambda runtime API response');
        }

        $context = $contextBuilder->buildContext();

        if ($context->getAwsRequestId() === '') {
            throw new Exception('Failed to determine the Lambda invocation ID');
        }

        $event = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        return [$event, $context];
    }

    /**
     * Every response is sent with the streaming mode of the Runtime API, whatever invokes the function:
     * invokers that do not stream (API Gateway, ALB, SQS, the Invoke API...) receive it buffered.
     */
    private function sendResponse(Context $context, mixed $result): void
    {
        $result = $result instanceof InvocationResult ? $result : InvocationResult::json($result);

        $this->responseSender = new ResponseSender($this->apiUrl, $context->getAwsRequestId(), $result->contentType, $context);
        try {
            if ($result->failuresInTrailer) {
                $this->responseSender->start();
            }
            // The result can end the response early: the rest of its code runs before the next invocation
            $result->writeTo($this->responseSender);
            $this->responseSender->end();
        } catch (Throwable $e) {
            // Too late for the error endpoint if the response has started: the error goes in its trailers
            $this->responseSender->abort($e);
            throw $e;
        }
    }

    /**
     * The HTTP handler writes its response in a writer: streamed or buffered, depending on what invoked
     * the function.
     */
    private function writeHttpResponse(HttpHandler $handler, mixed $event, Context $context): void
    {
        $requestId = $context->getAwsRequestId();

        // Streamed Function URLs and REST APIs send the response to the client as it is written
        $streamed = HttpRequestEvent::isStreamed($event);
        $contentType = $streamed ? HttpResponseWriter::STREAMED_CONTENT_TYPE : 'application/json';

        $this->responseSender = new ResponseSender($this->apiUrl, $requestId, $contentType, $context);
        $responseWriter = new HttpResponseWriter($this->responseSender, $event, $streamed, $requestId);

        try {
            // The handler can end the response early: the rest of its code runs before the next invocation
            $handler->writeResponse($event, $context, $responseWriter);
            $responseWriter->end();
        } catch (Throwable $e) {
            // Too late for the error endpoint if the response has started: the error goes in its trailers
            $this->responseSender->abort($e);
            throw $e;
        }
    }

    /**
     * @see https://docs.aws.amazon.com/lambda/latest/dg/runtimes-api.html#runtimes-api-invokeerror
     */
    private function signalFailure(string $invocationId, Throwable $error, mixed $event): void
    {
        $this->logError($error, $invocationId);

        // Once the response has started, the Runtime API refuses errors (InvalidStateTransition)
        if ($this->responseSender?->started()) {
            return;
        }

        // A streamed Function URL would show the error, stack trace included, as the body of a 200 response.
        // Errors before the handler (e.g. in beforeInvoke) end here too.
        if (HttpRequestEvent::isStreamed($event)) {
            $this->responseSender = new ResponseSender($this->apiUrl, $invocationId, HttpResponseWriter::STREAMED_CONTENT_TYPE);
            $responseWriter = new HttpResponseWriter($this->responseSender, $event, streamed: true);
            $responseWriter->start(500, ['content-type' => 'text/plain']);
            $responseWriter->write('Internal Server Error');
            $this->responseSender->end($error);

            return;
        }

        $url = "http://$this->apiUrl/2018-06-01/runtime/invocation/$invocationId/error";
        $this->postJson($url, [
            'errorType' => $error::class,
            'errorMessage' => $error->getMessage(),
            'stackTrace' => explode(PHP_EOL, $error->getTraceAsString()),
        ], jsonFlags: self::ERROR_JSON_FLAGS);
    }

    /**
     * Abort the lambda and signal to the runtime API that we failed to initialize this instance.
     *
     * @see https://docs.aws.amazon.com/lambda/latest/dg/runtimes-api.html#runtimes-api-initerror
     *
     * @phpstan-param 'Runtime.NoSuchHandler'|'Runtime.UnknownReason' $lambdaInitializationReason
     * @phpstan-return never-returns
     */
    public function failInitialization(
        string|Throwable $error,
        string $lambdaInitializationReason = 'Runtime.UnknownReason',
    ): void {
        // Log the exception in CloudWatch
        if ($error instanceof Throwable) {
            $traceAsArray = explode(PHP_EOL, $error->getTraceAsString());
            $data = [
                'errorMessage' => $error->getMessage(),
                'errorType' => $error::class,
                // Only in the logs: Function URLs in RESPONSE_STREAM mode show the init error to the client
                'stackTrace' => [],
            ];
            printf(
                "Fatal error: %s in %s:%d\n %s\n",
                $error::class . ': ' . $error->getMessage(),
                $error->getFile(),
                $error->getLine(),
                json_encode([
                    'message' => $error->getMessage(),
                    'type' => $error::class,
                    'stackTrace' => $traceAsArray,
                ], JSON_THROW_ON_ERROR | self::ERROR_JSON_FLAGS),
            );
        } else {
            $data = [
                'errorMessage' => $error,
                'errorType' => 'Internal',
                'stackTrace' => [],
            ];
            echo "Fatal error: $error\n";
        }

        echo "The function failed to start. AWS Lambda will restart the process, do not be surprised if you see the error message twice.\n";

        $url = "http://$this->apiUrl/2018-06-01/runtime/init/error";
        $this->postJson($url, $data, [
            "Lambda-Runtime-Function-Error-Type: $lambdaInitializationReason",
        ], self::ERROR_JSON_FLAGS);

        exit(1);
    }

    /**
     * @param string[] $headers
     * @throws Exception
     */
    private function postJson(string $url, mixed $data, array $headers = [], int $jsonFlags = 0): void
    {
        $jsonData = InvocationResult::encodeJson($data, $jsonFlags);

        if ($this->curlHandleResult === null) {
            $this->curlHandleResult = curl_init();
            curl_setopt($this->curlHandleResult, CURLOPT_CUSTOMREQUEST, 'POST');
            curl_setopt($this->curlHandleResult, CURLOPT_RETURNTRANSFER, true);
        }

        curl_setopt($this->curlHandleResult, CURLOPT_URL, $url);
        curl_setopt($this->curlHandleResult, CURLOPT_POSTFIELDS, $jsonData);
        curl_setopt($this->curlHandleResult, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($jsonData),
            ...$headers,
        ]);

        $body = curl_exec($this->curlHandleResult);
        if (curl_errno($this->curlHandleResult) > 0) {
            $message = curl_error($this->curlHandleResult);
            // Re-open the connection in case of failure to start from a clean state
            $this->closeCurlHandleResult();
            throw new Exception('Error while calling the Lambda runtime API: ' . $message);
        }

        $statusCode = curl_getinfo($this->curlHandleResult, CURLINFO_HTTP_CODE);
        if ($statusCode >= 400) {
            // Re-open the connection in case of failure to start from a clean state
            $this->closeCurlHandleResult();

            try {
                $error = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                $errorMessage = "{$error['errorType']}: {$error['errorMessage']}";
            } catch (JsonException) {
                // In case we didn't get any JSON
                $errorMessage = 'unknown error';
            }

            throw new Exception("Error $statusCode while calling the Lambda runtime API: $errorMessage");
        }
    }

    private function closeCurlHandleNext(): void
    {
        if ($this->curlHandleNext !== null) {
            $this->curlHandleNext = null;
        }
    }

    private function closeCurlHandleResult(): void
    {
        if ($this->curlHandleResult !== null) {
            $this->curlHandleResult = null;
        }
    }

    /**
     * Ping a Bref server with a statsd request.
     *
     * WHY?
     * This ping is used to estimate the number of Bref invocations running in production.
     * Such statistic can be useful in many ways:
     * - so that potential Bref users know how much it is used in production
     * - to communicate to AWS how much Bref is used, and help them consider PHP as a native runtime
     *
     * WHAT?
     * The data sent in the ping is anonymous.
     * It does not contain any identifiable data about anything (the project, users, etc.).
     * The only data it contains is: "A Bref invocation happened using a specific runtime (function, fpm or console)".
     * You can verify that by checking the content of the message in the function.
     *
     * HOW?
     * The data is sent via the statsd protocol, over UDP.
     * Unlike TCP, UDP does not check that the message correctly arrived to the server.
     * It doesn't even establish a connection. That means that UDP is extremely fast:
     * the data is sent over the network and the code moves on to the next line.
     * When actually sending data, the overhead of that ping takes about 150 micro-seconds.
     * However, this function actually sends data every 100 invocation, because we don't
     * need to measure *all* invocations. We only need an approximation.
     * That means that 99% of the time, no data is sent, and the function takes 30 micro-seconds.
     * If we average all executions, the overhead of that ping is about 31 micro-seconds.
     * Given that it is much much less than even 1 millisecond, we consider that overhead
     * negligible.
     *
     * CAN I DISABLE IT?
     * Yes, set the `BREF_PING_DISABLE` environment variable to `1`.
     *
     * About the statsd server and protocol: https://github.com/statsd/statsd
     * About UDP: https://en.wikipedia.org/wiki/User_Datagram_Protocol
     */
    private function ping(): void
    {
        if ($_SERVER['BREF_PING_DISABLE'] ?? false) {
            return;
        }

        // Support cases where the sockets extension is not installed
        if (! function_exists('socket_create')) {
            return;
        }

        // Only run the code in 1% of requests
        // We don't need to collect all invocations, only to get an approximation
        /** @noinspection RandomApiMigrationInspection */
        if (rand(0, 99) > 0) {
            return;
        }

        $isColdStart = ColdStartTracker::currentInvocationIsUserFacingColdStart() ? '1' : '0';
        $isWarmInvocation = $isColdStart === '0' ? '1' : '0';

        /**
         * Here is the content sent to the Bref analytics server.
         * It signals an invocation happened on which runtime and whether it was a cold start.
         * Nothing else is sent.
         *
         * `Invocations_100` is used to signal that 1 ping equals 100 invocations.
         * We could use statsd sample rate system like this:
         * `Invocations:1|c|@0.01`
         * but this doesn't seem to be compatible with the bridge that forwards
         * the metric into CloudWatch.
         *
         * See https://github.com/statsd/statsd/blob/master/docs/metric_types.md for more information.
         */
        // `Layer_` is the historical name of the metric, kept to continue the existing series
        $message = "Invocations_100:1|c\nLayer_{$this->runtime}_100:1|c\nCold_100:$isColdStart|c\nWarm_100:$isWarmInvocation|c";

        $sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        // This IP address is the Bref server.
        // If this server is down or unreachable, there should be no difference in overhead
        // or execution time.
        socket_sendto($sock, $message, strlen($message), 0, '3.219.198.164', 8125);
        socket_close($sock);
    }

    private function setEnv(string $name, string $value): void
    {
        $_SERVER[$name] = $_ENV[$name] = $value;
        if (! putenv("$name=$value")) {
            throw new RuntimeException("Failed to set environment variable $name");
        }
    }

    /**
     * Log the exception in CloudWatch
     * We aim to use the same log format as what we can see when throwing an exception in the NodeJS runtime
     *
     * @see https://github.com/brefphp/bref/pull/579
     */
    private function logError(Throwable $error, string $invocationId): void
    {
        $stackTraceAsArray = explode(PHP_EOL, $error->getTraceAsString());
        $errorFormatted = [
            'errorType' => $error::class,
            'errorMessage' => $error->getMessage(),
            'errorLocation' => ['file' => $error->getFile(), 'line' => $error->getLine()],
            'stack' => $stackTraceAsArray,
        ];

        if ($error->getPrevious() !== null) {
            $previousError = $error;
            $previousErrors = [];
            do {
                $previousError = $previousError->getPrevious();
                $previousErrors[] = [
                    'errorType' => $previousError::class,
                    'errorMessage' => $previousError->getMessage(),
                    'errorLocation' => ['file' => $previousError->getFile(), 'line' => $previousError->getLine()],
                    'stack' => explode(PHP_EOL, $previousError->getTraceAsString()),
                ];
            } while ($previousError->getPrevious() !== null);

            $errorFormatted['previous'] = $previousErrors;
        }

        /** @noinspection JsonEncodingApiUsageInspection */
        echo $invocationId . "\tInvoke Error\t" . json_encode($errorFormatted, self::ERROR_JSON_FLAGS) . PHP_EOL;
    }
}
