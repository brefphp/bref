<?php declare(strict_types=1);

namespace Bref\Test\Event\Http;

use Bref\Event\Http\HttpResponseWriter;
use Bref\Runtime\InMemoryResponseStream;
use Bref\Test\Fixture\CallbackResponseStream;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class HttpResponseWriterTest extends TestCase
{
    private const EVENT_V2 = ['version' => '2.0', 'requestContext' => ['http' => ['method' => 'GET']]];

    public function test streamed responses are sent as they are written(): void
    {
        $lambdaResponse = new InMemoryResponseStream;
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: true);

        $writer->start(404, ['content-type' => 'text/plain', 'set-cookie' => ['a=1', 'b=2']]);
        // The status and headers are sent with the first byte of the body
        $this->assertCount(0, $lambdaResponse->chunks);
        $writer->write('Not ');
        $this->assertCount(2, $lambdaResponse->chunks);
        $writer->write('found');

        $this->assertSame([
            '{"cookies":["a=1","b=2"],"statusCode":404,"headers":{"Content-Type":"text\/plain"}}' . str_repeat("\0", 8),
            'Not ',
            'found',
        ], $lambdaResponse->chunks);
        $this->assertFalse($lambdaResponse->ended);
    }

    public function test buffered responses are sent at the end in the format of the invoker(): void
    {
        $lambdaResponse = new InMemoryResponseStream;
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: false);
        $writer->start(404, ['content-type' => 'text/plain']);
        $writer->write('Not ');
        $writer->write('found');
        // Sent at the end, at once
        $this->assertCount(0, $lambdaResponse->chunks);
        $writer->end();

        $this->assertCount(1, $lambdaResponse->chunks);
        $this->assertTrue($lambdaResponse->ended);
        $response = json_decode($lambdaResponse->contents(), true);
        $this->assertSame(404, $response['statusCode']);
        $this->assertSame(['Content-Type' => 'text/plain'], $response['headers']);
        $this->assertSame('Not found', $response['body']);

        $lambdaResponse = new InMemoryResponseStream;
        $writer = new HttpResponseWriter($lambdaResponse, ['httpMethod' => 'GET', 'multiValueHeaders' => []], streamed: false);
        $writer->start(404, ['content-type' => 'text/plain']);
        $writer->end();
        $this->assertSame(['Content-Type' => ['text/plain']], json_decode($lambdaResponse->contents(), true)['multiValueHeaders']);
    }

    public function test a whole response can be written at once(): void
    {
        $lambdaResponse = new InMemoryResponseStream;
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: true);

        $writer->respond('Not found', ['content-type' => 'text/plain'], 404);

        $this->assertSame([
            '{"cookies":[],"statusCode":404,"headers":{"Content-Type":"text\/plain"}}' . str_repeat("\0", 8),
            'Not found',
        ], $lambdaResponse->chunks);
        $this->assertTrue($lambdaResponse->ended);
    }

    public function test write tells when the rest is not wanted(): void
    {
        $lambdaResponse = new CallbackResponseStream(fn (string $chunk) => ! str_contains($chunk, 'stop'));
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: true);
        $writer->start(200, []);

        $this->assertTrue($writer->write('Hello'));
        $this->assertFalse($writer->write('stop'));
    }

    public function test output is captured as it is produced(): void
    {
        $sent = [];
        $lambdaResponse = new CallbackResponseStream(function (string $chunk) use (&$sent) {
            $sent[] = $chunk;
        });
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: true);
        $writer->start(200, []);

        $writer->capture(function () use (&$sent) {
            echo 'Hello';
            $sent[] = 'between';
            // Nested buffers, like templates do
            ob_start();
            echo ' world';
            ob_end_flush();
        });

        $this->assertSame(['Hello', 'between', ' world'], array_slice($sent, 1));
    }

    public function test the output buffers are restored after capturing(): void
    {
        $level = ob_get_level();
        $lambdaResponse = new InMemoryResponseStream;
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: false);
        $writer->start(200, []);

        $writer->capture(function () {
            echo 'Hello';
            // Left open: closed with the capture, else it would swallow the next outputs
            ob_start();
            echo ' world';
        });

        $this->assertSame($level, ob_get_level());
        $writer->end();
        $this->assertSame('Hello', json_decode($lambdaResponse->contents(), true)['body']);
    }

    public function test the status and headers are written once(): void
    {
        $writer = new HttpResponseWriter(new InMemoryResponseStream, self::EVENT_V2, streamed: false);
        $writer->start(200, []);

        $this->expectException(LogicException::class);
        $writer->start(500, []);
    }

    public function test the body is written after the status and headers(): void
    {
        $writer = new HttpResponseWriter(new InMemoryResponseStream, self::EVENT_V2, streamed: false);

        $this->expectException(LogicException::class);
        $writer->write('Hello');
    }

    public function test the response ends once(): void
    {
        $log = [];
        $lambdaResponse = new CallbackResponseStream(function (string $chunk) use (&$log) {
            $log[] = $chunk;
        }, function () use (&$log) {
            $log[] = 'end';
        });
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: true);
        $writer->start(200, []);
        $writer->write('Hello');

        $writer->end();
        $writer->end();

        // Ended once, then nothing more is sent
        $this->assertFalse($writer->write('Too late'));
        $this->assertSame(['Hello', 'end'], array_slice($log, 1));
    }

    public function test a failure to end the response is thrown again by the next end(): void
    {
        $lambdaResponse = new CallbackResponseStream(fn () => true, fn () => throw new RuntimeException('The response is too big'));

        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: true);
        $writer->start(200, []);

        // E.g. a framework that catches the errors of the handler
        try {
            $writer->end();
            $this->fail('end() must throw');
        } catch (RuntimeException) {
        }

        // The runtime ends the response after the handler: it must get the failure
        $this->expectExceptionMessage('The response is too big');
        $writer->end();
    }

    public function test output cannot be captured before the response starts(): void
    {
        $writer = new HttpResponseWriter(new InMemoryResponseStream, self::EVENT_V2, streamed: true);

        try {
            $writer->capture(function () {
                echo 'Hello';
            });
            $this->fail('capture() must throw');
        } catch (LogicException) {
        }

        // Thrown before the output is produced: it is not printed
        $this->expectOutputString('');
    }

    public function test a buffered response can be forgotten to write another one(): void
    {
        $lambdaResponse = new InMemoryResponseStream;
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: false);
        $writer->start(200, ['content-type' => 'text/plain', 'x-custom' => 'value']);
        $writer->write('Hello');

        // E.g. the application failed while it produced the body: nothing was sent
        $this->assertTrue($writer->reset());
        $this->assertFalse($writer->started());
        $writer->respond('Error page', ['content-type' => 'text/html'], 500);

        $response = json_decode($lambdaResponse->contents(), true);
        $this->assertSame(500, $response['statusCode']);
        $this->assertSame(['Content-Type' => 'text/html'], $response['headers']);
        $this->assertSame('Error page', $response['body']);
    }

    public function test a response that was sent cannot be forgotten(): void
    {
        $lambdaResponse = new InMemoryResponseStream;
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: true);
        // Nothing to forget
        $this->assertTrue($writer->reset());
        $writer->start(200, ['content-type' => 'text/plain']);
        $writer->write('Hello');

        // The status and headers were sent
        $this->assertFalse($writer->reset());
        $this->assertTrue($writer->started());
        $writer->write(' world');
        $this->assertSame('Hello world', implode('', array_slice($lambdaResponse->chunks, 1)));

        $buffered = new HttpResponseWriter(new InMemoryResponseStream, self::EVENT_V2, streamed: false);
        $buffered->respond('Hello');
        // The response has ended
        $this->assertFalse($buffered->reset());
    }

    public function test a response cannot end before it starts(): void
    {
        $writer = new HttpResponseWriter(new InMemoryResponseStream, self::EVENT_V2, streamed: false);

        $this->expectExceptionMessage('The HTTP handler did not write any response');
        $writer->end();
    }

    public function test a streamed response can be forgotten until its body starts(): void
    {
        $lambdaResponse = new InMemoryResponseStream;
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: true);
        $writer->start(200, ['content-type' => 'text/plain']);
        $writer->write('');

        // E.g. a streamed response that failed before writing anything: the client gets the error page
        $this->assertTrue($writer->reset());
        $writer->respond('Error page', ['content-type' => 'text/html'], 500);

        $this->assertSame([
            '{"cookies":[],"statusCode":500,"headers":{"Content-Type":"text\\/html"}}' . str_repeat("\0", 8),
            'Error page',
        ], $lambdaResponse->chunks);
    }

    public function test a streamed response without a body sends its status when it ends(): void
    {
        $lambdaResponse = new InMemoryResponseStream;
        $writer = new HttpResponseWriter($lambdaResponse, self::EVENT_V2, streamed: true);
        $writer->start(204, []);
        $writer->end();

        $this->assertSame(['{"cookies":[],"statusCode":204,"headers":{}}' . str_repeat("\0", 8)], $lambdaResponse->chunks);
        $this->assertTrue($lambdaResponse->ended);
    }
}
