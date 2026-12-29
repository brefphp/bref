<?php declare(strict_types=1);

namespace Bref\Test\Runtime;

use Bref\Bref;
use Bref\Context\Context;
use Bref\Event\EventBridge\EventBridgeEvent;
use Bref\Event\EventBridge\EventBridgeHandler;
use Bref\Event\Handler;
use Bref\Event\Http\HttpRequestEvent;
use Bref\Event\S3\S3Event;
use Bref\Event\S3\S3Handler;
use Bref\Event\Sns\SnsEvent;
use Bref\Event\Sns\SnsHandler;
use Bref\Event\Sqs\SqsEvent;
use Bref\Event\Sqs\SqsHandler;
use Bref\Listener\BrefEventSubscriber;
use Bref\Runtime\LambdaRuntime;
use Bref\Runtime\ResponseTooBig;
use Bref\Test\RuntimeTestCase;
use Bref\Test\Server;
use Exception;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Tests the communication between `LambdaRuntime` and the Lambda Runtime HTTP API.
 *
 * The API is mocked using a fake HTTP server.
 */
class LambdaRuntimeTest extends RuntimeTestCase
{
    private LambdaRuntime $runtime;

    protected function setUp(): void
    {
        parent::setUp();

        Bref::reset();

        $this->runtime = new LambdaRuntime('localhost:8126', 'phpunit');
    }

    public function test basic behavior()
    {
        $this->givenAnEvent(['Hello' => 'world!']);

        $output = $this->runtime->processNextEvent(function () {
            return ['hello' => 'world'];
        });

        $this->assertTrue($output);
        $this->assertInvocationResult(['hello' => 'world']);
    }

    public function test handler receives context()
    {
        $this->givenAnEvent(['Hello' => 'world!']);

        $this->runtime->processNextEvent(function (array $event, Context $context) {
            return ['hello' => 'world', 'received-function-arn' => $context->getInvokedFunctionArn()];
        });

        $this->assertInvocationResult([
            'hello' => 'world',
            'received-function-arn' => 'test-function-name',
        ]);
    }

    public function test exceptions in the handler result in an invocation error()
    {
        $this->givenAnEvent(['Hello' => 'world!']);

        $errorLine = __LINE__ + 2;
        $output = $this->runtime->processNextEvent(function () {
            throw new RuntimeException('This is an exception');
        });

        $this->assertFalse($output);
        $this->assertInvocationErrorResult('RuntimeException', 'This is an exception');
        $this->assertErrorInLogs('RuntimeException', 'This is an exception', ['file' => __FILE__, 'line' => $errorLine]);
    }

    public function test nested exceptions in the handler result in an invocation error()
    {
        $this->givenAnEvent(['Hello' => 'world!']);

        $originalLine = __LINE__ + 1;
        $original = new Exception('The original exception.');
        $previousLine = __LINE__ + 1;
        $previous = new RuntimeException('The previous exception.', 0, $original);
        $errorLine = __LINE__ + 2;
        $this->runtime->processNextEvent(function () use ($previous) {
            throw new RuntimeException('This is an exception', 0, $previous);
        });

        $this->assertInvocationErrorResult('RuntimeException', 'This is an exception');
        $this->assertErrorInLogs('RuntimeException', 'This is an exception', ['file' => __FILE__, 'line' => $errorLine]);
        $this->assertPreviousErrorsInLogs([
            [
                'errorClass' => 'RuntimeException',
                'errorMessage' => 'The previous exception.',
                'errorLocation' => ['file' => __FILE__, 'line' => $previousLine],
            ],
            [
                'errorClass' => 'Exception',
                'errorMessage' => 'The original exception.',
                'errorLocation' => ['file' => __FILE__, 'line' => $originalLine],
            ],
        ]);
    }

    public function test an error is thrown if the runtime API returns a wrong response()
    {
        $this->expectExceptionMessageMatches('/Failed to fetch next Lambda invocation: The requested URL returned error: 404/');
        Server::enqueue([
            new Response( // lambda event
                404, // 404 instead of 200
                [
                    'lambda-runtime-aws-request-id' => '1',
                ],
                '{ "Hello": "world!"}'
            ),
        ]);

        $this->runtime->processNextEvent(function ($event) {
        });
    }

    public function test an error is thrown if the invocation id is missing()
    {
        $this->expectExceptionMessage('Failed to determine the Lambda invocation ID');
        Server::enqueue([
            new Response( // lambda event
                200,
                [], // Missing `lambda-runtime-aws-request-id`
                '{ "Hello": "world!"}'
            ),
        ]);

        $this->runtime->processNextEvent(function () {
        });
    }

    public function test an error is thrown if the invocation body is empty()
    {
        $this->expectExceptionMessage('Empty Lambda runtime API response');
        Server::enqueue([
            new Response( // lambda event
                200,
                [
                    'lambda-runtime-aws-request-id' => '1',
                ]
            ),
        ]);

        $this->runtime->processNextEvent(function () {
        });
    }

    public function test a wrong response from the runtime API turns the invocation into an error()
    {
        Server::enqueue([
            new Response( // lambda event
                200,
                [
                    'lambda-runtime-aws-request-id' => '1',
                ],
                '{ "Hello": "world!"}'
            ),
            new Response(
                400, // The Lambda API returns a 400 instead of a 200
                [],
                // The Lambda API returns a JSON response with "errorMessage" and "errorType"
                '{
                    "errorMessage": "Fake exception message.",
                    "errorType": "FakeException"
                }',
            ),
            new Response(200),
        ]);

        $this->runtime->processNextEvent(function ($event) {
            return $event;
        });
        $requests = Server::received();
        $this->assertCount(3, $requests);

        [$eventRequest, $eventFailureResponse, $eventFailureLog] = $requests;
        $this->assertSame('GET', $eventRequest->getMethod());
        $this->assertSame('http://localhost:8126/2018-06-01/runtime/invocation/next', $eventRequest->getUri()->__toString());
        $this->assertSame('POST', $eventFailureResponse->getMethod());
        $this->assertSame('http://localhost:8126/2018-06-01/runtime/invocation/1/response', $eventFailureResponse->getUri()->__toString());
        $this->assertSame('POST', $eventFailureLog->getMethod());
        $this->assertSame('http://localhost:8126/2018-06-01/runtime/invocation/1/error', $eventFailureLog->getUri()->__toString());

        // Check the lambda result contains the error message
        $error = json_decode((string) $eventFailureLog->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Error 400 while calling the Lambda runtime API: FakeException: Fake exception message.', $error['errorMessage']);

        $this->assertErrorInLogs('Exception', 'Error 400 while calling the Lambda runtime API: FakeException: Fake exception message.');
    }

    /**
     * Special test for 413 because we want to show a specific error message (it might be hitting the 6MB limit)
     * and we want to skip reporting the error to the Lambda API.
     */
    public function test a 413 response from the runtime API throws a clear error()
    {
        Server::enqueue([
            new Response( // lambda event
                200,
                [
                    'lambda-runtime-aws-request-id' => '1',
                ],
                '{ "Hello": "world!"}'
            ),
            new Response(
                413, // The Lambda API returns a 403 instead of a 200
                [],
                '{
                    "errorMessage": "Exceeded maximum allowed payload size (6291556 bytes).",
                    "errorType": "RequestEntityTooLarge"
                }',
            ),
        ]);

        $this->runtime->processNextEvent(function ($event) {
            return $event;
        });
        $requests = Server::received();
        $this->assertCount(2, $requests);

        [$eventRequest, $eventFailureResponse] = $requests;
        $this->assertSame('GET', $eventRequest->getMethod());
        $this->assertSame('http://localhost:8126/2018-06-01/runtime/invocation/next', $eventRequest->getUri()->__toString());
        $this->assertSame('POST', $eventFailureResponse->getMethod());
        $this->assertSame('http://localhost:8126/2018-06-01/runtime/invocation/1/response', $eventFailureResponse->getUri()->__toString());

        $this->assertErrorInLogs(ResponseTooBig::class, 'The Lambda response is too big and above the limit');
    }

    public function test function results that cannot be encoded are reported as invocation errors()
    {
        $this->givenAnEvent(['hello' => 'world!']);

        $this->runtime->processNextEvent(function () {
            return "\xB1\x31";
        });

        $message = <<<ERROR
The Lambda response cannot be encoded to JSON.
This error usually happens when you try to return binary content. If you are writing an HTTP application and you want to return a binary HTTP response (like an image, a PDF, etc.), please read this guide: https://bref.sh/docs/runtimes/http.html#binary-requests-and-responses
Here is the original JSON error: 'Malformed UTF-8 characters, possibly incorrectly encoded'
ERROR;
        $this->assertInvocationErrorResult('Exception', $message);
        $this->assertErrorInLogs('Exception', $message);
    }

    public function test exceptions with invalid UTF8 in their message are reported as invocation errors()
    {
        $this->givenAnEvent(['hello' => 'world!']);

        $previousLine = __LINE__ + 1;
        $previous = new Exception("Previous: \xB1\x31");
        $errorLine = __LINE__ + 2;
        $output = $this->runtime->processNextEvent(function () use ($previous) {
            throw new RuntimeException("Invalid UTF-8: \xB1\x31", 0, $previous);
        });

        $this->assertFalse($output);
        $this->assertInvocationErrorResult('RuntimeException', "Invalid UTF-8: \u{FFFD}1");
        $this->assertErrorInLogs('RuntimeException', "Invalid UTF-8: \u{FFFD}1", ['file' => __FILE__, 'line' => $errorLine]);
        $this->assertPreviousErrorsInLogs([
            [
                'errorClass' => 'Exception',
                'errorMessage' => "Previous: \u{FFFD}1",
                'errorLocation' => ['file' => __FILE__, 'line' => $previousLine],
            ],
        ]);
    }

    public function test generic event handler()
    {
        $handler = new class() implements Handler {
            public function handle(mixed $event, Context $context): mixed
            {
                return $event;
            }
        };

        $this->givenAnEvent(['foo' => 'bar']);

        $this->runtime->processNextEvent($handler);

        $this->assertInvocationResult(['foo' => 'bar']);
    }

    public function test SQS event handler()
    {
        $handler = new class() extends SqsHandler {
            public SqsEvent $event;
            public function handleSqs(SqsEvent $event, Context $context): void
            {
                $this->event = $event;
            }
        };

        $eventData = json_decode(file_get_contents(__DIR__ . '/../Event/Sqs/sqs.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->givenAnEvent($eventData);

        $this->runtime->processNextEvent($handler);

        $this->assertEquals(new SqsEvent($eventData), $handler->event);
    }

    public function test SNS event handler()
    {
        $handler = new class() extends SnsHandler {
            public SnsEvent $event;
            public function handleSns(SnsEvent $event, Context $context): void
            {
                $this->event = $event;
            }
        };

        $eventData = json_decode(file_get_contents(__DIR__ . '/../Event/Sns/sns.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->givenAnEvent($eventData);

        $this->runtime->processNextEvent($handler);

        $this->assertEquals(new SnsEvent($eventData), $handler->event);
    }

    public function test S3 event handler()
    {
        $handler = new class() extends S3Handler {
            public S3Event $event;
            public function handleS3(S3Event $event, Context $context): void
            {
                $this->event = $event;
            }
        };

        $eventData = json_decode(file_get_contents(__DIR__ . '/../Event/S3/s3.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->givenAnEvent($eventData);

        $this->runtime->processNextEvent($handler);

        $this->assertEquals(new S3Event($eventData), $handler->event);
    }

    public function test PSR15 event handler()
    {
        $handler = new class() implements RequestHandlerInterface {
            public ServerRequestInterface $request;
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->request = $request;
                return new Response(200, [
                    'Content-Type' => 'text/html',
                ], 'Hello world!');
            }
        };

        $eventData = json_decode(file_get_contents(__DIR__ . '/../Event/Http/Fixture/ag-v1-simple.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->givenAnEvent($eventData);

        $this->runtime->processNextEvent($handler);

        $this->assertEquals('GET', $handler->request->getMethod());
        $this->assertEquals('/path', (string) $handler->request->getUri());
        $this->assertInstanceOf(HttpRequestEvent::class, $handler->request->getAttribute('lambda-event'));
        $this->assertInstanceOf(Context::class, $handler->request->getAttribute('lambda-context'));
        $this->assertInvocationResult([
            'isBase64Encoded' => false,
            'statusCode' => 200,
            'headers' => [
                'Content-Type' => 'text/html',
            ],
            'body' => 'Hello world!',
        ]);
    }

    public function test EventBridge event handler()
    {
        $handler = new class() extends EventBridgeHandler {
            public EventBridgeEvent $event;
            public function handleEventBridge(EventBridgeEvent $event, Context $context): void
            {
                $this->event = $event;
            }
        };

        $eventData = json_decode(file_get_contents(__DIR__ . '/../Event/EventBridge/eventbridge.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->givenAnEvent($eventData);

        $this->runtime->processNextEvent($handler);

        $this->assertEquals(new EventBridgeEvent($eventData), $handler->event);
    }

    public function test exceptions in beforeInvoke result in an invocation error()
    {
        Bref::events()->subscribe(new class extends BrefEventSubscriber {
            public function beforeInvoke(mixed ...$params): void
            {
                throw new Exception('This is an exception in beforeInvoke');
            }
        });

        $this->givenAnEvent([]);

        $output = $this->runtime->processNextEvent(fn () => []);

        $this->assertFalse($output);
        $this->assertInvocationErrorResult('Exception', 'This is an exception in beforeInvoke');
        $this->assertErrorInLogs('Exception', 'This is an exception in beforeInvoke');
    }

    /**
     * Once we reported to Lambda that the execution was successful, we should not report a failure.
     * So any exception in `afterInvoke` should not be reported as a failure.
     */
    public function test a failure in afterInvoke after a success does not signal a failure()
    {
        Bref::events()->subscribe(new class extends BrefEventSubscriber {
            public function afterInvoke(mixed ...$params): void
            {
                throw new Exception('This is an exception in afterInvoke');
            }
        });

        $this->givenAnEvent([]);
        $output = $this->runtime->processNextEvent(fn () => []);

        $this->assertFalse($output);
        $this->assertErrorInLogs('Exception', 'This is an exception in afterInvoke');
        $requests = Server::received();
        // Only the event request and the success response should be sent, no error should be sent
        $this->assertCount(2, $requests);
        [$eventRequest, $eventSuccessResponse] = $requests;
        $this->assertSame('GET', $eventRequest->getMethod());
        $this->assertSame('http://localhost:8126/2018-06-01/runtime/invocation/next', $eventRequest->getUri()->__toString());
        $this->assertSame('POST', $eventSuccessResponse->getMethod());
        $this->assertSame('http://localhost:8126/2018-06-01/runtime/invocation/1/response', $eventSuccessResponse->getUri()->__toString());
    }

    public function test a failure in afterInvoke after a failure does not crash the runtime()
    {
        $afterInvokeErrorLine = __LINE__ + 4;
        Bref::events()->subscribe(new class extends BrefEventSubscriber {
            public function afterInvoke(mixed ...$params): void
            {
                throw new Exception('This is an exception in afterInvoke');
            }
        });

        $this->givenAnEvent([]);
        $invocationErrorLine = __LINE__ + 1;
        $output = $this->runtime->processNextEvent(fn () => throw new Exception('Invocation error'));

        $this->assertFalse($output);
        // The error response was already sent, it contains the handler error
        $this->assertInvocationErrorResult('Exception', 'Invocation error');
        // The logs should contain both the handler error and the afterInvoke error
        $invocationErrorLocation = json_encode(['file' => __FILE__, 'line' => $invocationErrorLine], JSON_THROW_ON_ERROR);
        $afterInvokeErrorLocation = json_encode(['file' => __FILE__, 'line' => $afterInvokeErrorLine], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString(
            'Invoke Error	{"errorType":"Exception","errorMessage":"Invocation error","errorLocation":' . $invocationErrorLocation . ',"stack":',
            $this->output(),
        );
        $this->assertStringContainsString(
            'Invoke Error	{"errorType":"Exception","errorMessage":"This is an exception in afterInvoke","errorLocation":' . $afterInvokeErrorLocation . ',"stack":',
            $this->output(),
        );
    }

    public function test request id env variables()
    {
        $this->givenAnEvent([]);

        $this->runtime->processNextEvent(function () use (&$requestId, &$traceId) {
            $requestId = getenv('LAMBDA_REQUEST_ID');
            $traceId = getenv('_X_AMZN_TRACE_ID');
            return ['hello' => 'world'];
        });

        $this->assertSame('1', $requestId);
        $this->assertSame('Root=1-67891233-abcdef012345678912345678', $traceId);
    }
}
