<?php declare(strict_types=1);

namespace Bref\Test\FpmRuntime;

use Bref\Context\Context;
use Bref\Event\Http\HttpRequestEvent;
use Bref\Event\Http\HttpResponseWriter;
use Bref\FpmRuntime\FastCgi\FastCgiCommunicationFailed;
use Bref\FpmRuntime\FastCgi\Timeout;
use Bref\FpmRuntime\FpmHandler;
use Bref\Test\Fixture\CallbackResponseStream;
use Bref\Test\HttpRequestProxyTest;
// phpcs:ignore SlevomatCodingStandard.Namespaces.UnusedUses.UnusedUse -- the coding standard does not read attributes yet
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class FpmHandlerTest extends TestCase implements HttpRequestProxyTest
{
    private ?FpmHandler $fpm = null;
    private Context $fakeContext;

    public function setUp(): void
    {
        parent::setUp();

        ob_start();
        $this->fakeContext = new Context('abc', time(), 'abc', 'abc');
    }

    public function tearDown(): void
    {
        $this->fpm->stop();
        ob_end_clean();
    }

    public static function provide API Gateway versions(): array
    {
        return [
            'v1' => [1],
            'v2' => [2],
        ];
    }

    #[DataProvider('provide API Gateway versions')]
    public function test simple request(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'path' => '/hello',
            'requestContext' => [
                'protocol' => 'HTTP/1.1',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/hello',
                'PHP_SELF' => '/hello',
                'PATH_INFO' => '/hello',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => '',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '{"protocol":"HTTP\/1.1"}',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with query string(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'path' => '/hello',
            'queryStringParameters' => [
                'foo' => 'bar',
                'bim' => 'baz',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [
                'foo' => 'bar',
                'bim' => 'baz',
            ],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'foo' => 'bar',
                'bim' => 'baz',
            ],
            '$_SERVER' => [
                'REQUEST_URI' => '/hello?foo=bar&bim=baz',
                'PHP_SELF' => '/hello',
                'PATH_INFO' => '/hello',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => 'foo=bar&bim=baz',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with multivalues query string have basic support(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'path' => '/hello',
            // See https://aws.amazon.com/blogs/compute/support-for-multi-value-parameters-in-amazon-api-gateway/
            'multiValueQueryStringParameters' => [
                'foo[]' => ['bar', 'baz'],
                'cards[]' => ['birthday'],
                'colors[][]' => ['red', 'blue'],
                'shapes[a][]' => ['square', 'triangle'],
                'myvar' => ['abc'],
            ],
            'queryStringParameters' => [
                'foo[]' => 'baz', // the 2nd value is preserved only by API Gateway
                'cards[]' => 'birthday',
                'colors[][]' => 'red',
                'shapes[a][]' => 'square',
                'myvar' => 'abc',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [
                'foo' => ['bar', 'baz'],
                'cards' => ['birthday'],
                'colors' => [['red'], ['blue']],
                'shapes' => ['a' => ['square', 'triangle']],
                'myvar' => 'abc',
            ],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'foo' => ['bar', 'baz'],
                'cards' => ['birthday'],
                'colors' => [['red'], ['blue']],
                'shapes' => ['a' => ['square', 'triangle']],
                'myvar' => 'abc',
            ],
            '$_SERVER' => [
                'REQUEST_URI' => '/hello?foo%5B0%5D=bar&foo%5B1%5D=baz&cards%5B0%5D=birthday&colors%5B0%5D%5B0%5D=red&colors%5B1%5D%5B0%5D=blue&shapes%5Ba%5D%5B0%5D=square&shapes%5Ba%5D%5B1%5D=triangle&myvar=abc',
                'PHP_SELF' => '/hello',
                'PATH_INFO' => '/hello',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => 'foo%5B0%5D=bar&foo%5B1%5D=baz&cards%5B0%5D=birthday&colors%5B0%5D%5B0%5D=red&colors%5B1%5D%5B0%5D=blue&shapes%5Ba%5D%5B0%5D=square&shapes%5Ba%5D%5B1%5D=triangle&myvar=abc',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    public function test request with requestContext array support()
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'path' => '/hello',
            'requestContext' => [
                'foo' => 'baz',
                'baz' => 'far',
                'data' => [
                    'recurse1' => 1,
                    'recurse2' => 2,
                ],
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/hello',
                'PHP_SELF' => '/hello',
                'PATH_INFO' => '/hello',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => '',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '{"foo":"baz","baz":"far","data":{"recurse1":1,"recurse2":2}}',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with arrays in query string(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'queryStringParameters' => [
                'vars[val1]' => 'foo',
                'vars[val2][]' => 'bar',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [
                'vars' => [
                    'val1' => 'foo',
                    'val2' => ['bar'],
                ],
            ],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'vars' => [
                    'val1' => 'foo',
                    'val2' => ['bar'],
                ],
            ],
            '$_SERVER' => [
                'REQUEST_URI' => '/?vars%5Bval1%5D=foo&vars%5Bval2%5D%5B%5D=bar',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => 'vars%5Bval1%5D=foo&vars%5Bval2%5D%5B%5D=bar',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with custom header(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'path' => '/',
            'headers' => [
                'X-My-Header' => 'Hello world',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => '',
                'HTTP_X_MY_HEADER' => 'Hello world',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    public function test HTTPS is set for HTTPS requests()
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'path' => '/',
            'headers' => [
                'X-Forwarded-Proto' => 'https',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => '',
                'HTTP_X_FORWARDED_PROTO' => 'https',
                'HTTPS' => 'on',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with numeric header(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'path' => '/',
            'headers' => [
                '12345' => 'Hello world',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => '',
                'HTTP_12345' => 'Hello world',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with custom multi header(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'path' => '/',
            'headers' => [
                'X-My-Header' => 'Hello world',
            ],
            'multiValueHeaders' => [
                'X-My-Header' => ['Hello world'],
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => '',
                'HTTP_X_MY_HEADER' => 'Hello world',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with raw body(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'POST',
            'headers' => [
                'Content-Type' => 'application/json',
                'Content-Length' => mb_strlen(json_encode('Hello world!')),
            ],
            'body' => json_encode('Hello world!'),
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'CONTENT_LENGTH' => '14',
                'CONTENT_TYPE' => 'application/json',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'POST',
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'application/json',
                'HTTP_CONTENT_LENGTH' => '14',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '"Hello world!"',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with form data(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'POST',
            'body' => 'foo=bar&bim=baz',
            'headers' => [
                'Content-Length' => mb_strlen('foo=bar&bim=baz'),
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [
                'foo' => 'bar',
                'bim' => 'baz',
            ],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'foo' => 'bar',
                'bim' => 'baz',
            ],
            '$_SERVER' => [
                'CONTENT_LENGTH' => '15',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'POST',
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'HTTP_CONTENT_LENGTH' => '15',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => 'foo=bar&bim=baz',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with form data and content type(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'POST',
            'body' => 'foo=bar&bim=baz',
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [
                'foo' => 'bar',
                'bim' => 'baz',
            ],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'foo' => 'bar',
                'bim' => 'baz',
            ],
            '$_SERVER' => [
                'CONTENT_LENGTH' => '15',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded;charset=UTF-8',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'POST',
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'application/x-www-form-urlencoded;charset=UTF-8',
                'HTTP_CONTENT_LENGTH' => '15',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => 'foo=bar&bim=baz',
        ]);
    }

    public static function provideHttpMethodsWithRequestBodySupport(): array
    {
        return [
            'POST v1' => [
                'version' => 1,
                'method' => 'POST',
            ],
            'POST v2' => [
                'version' => 2,
                'method' => 'POST',
            ],
            'PUT v1' => [
                'version' => 1,
                'method' => 'PUT',
            ],
            'PUT v2' => [
                'version' => 2,
                'method' => 'PUT',
            ],
            'PATCH v1' => [
                'version' => 1,
                'method' => 'PATCH',
            ],
            'PATCH v2' => [
                'version' => 2,
                'method' => 'PATCH',
            ],
        ];
    }

    /**
     * @see https://github.com/brefphp/bref/issues/162
     */
    #[DataProvider('provideHttpMethodsWithRequestBodySupport')]
    public function test request with body and no content length(int $version, string $method)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => $method,
            'headers' => [
                'Content-Type' => 'application/json',
                // The Content-Length header is purposefully omitted
            ],
            'body' => json_encode('Hello world!'),
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'CONTENT_LENGTH' => '14',
                'CONTENT_TYPE' => 'application/json',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => $method,
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'application/json',
                'HTTP_CONTENT_LENGTH' => '14',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '"Hello world!"',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request supports utf8 characters in body(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'POST',
            'headers' => [
                'Content-Type' => 'text/plain; charset=UTF-8',
                // The Content-Length header is purposefully omitted
            ],
            // Use a multibyte string
            'body' => 'Hello 🌍',
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'CONTENT_LENGTH' => '10',
                'CONTENT_TYPE' => 'text/plain; charset=UTF-8',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'POST',
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'text/plain; charset=UTF-8',
                'HTTP_CONTENT_LENGTH' => '10',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => 'Hello 🌍',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test the content type header is not case sensitive(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'POST',
            'headers' => [
                // content-type instead of Content-Type
                'content-type' => 'application/json',
                'content-length' => mb_strlen('{}'),
            ],
            'body' => '{}',
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'CONTENT_LENGTH' => '2',
                'CONTENT_TYPE' => 'application/json',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'POST',
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'application/json',
                'HTTP_CONTENT_LENGTH' => '2',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '{}',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with multipart form data(int $version)
    {
        $body = "--testBoundary\r
Content-Disposition: form-data; name=\"foo\"\r
\r
bar\r
--testBoundary\r
Content-Disposition: form-data; name=\"bim\"\r
\r
baz\r
--testBoundary--\r
";
        $event = [
            'version' => '1.0',
            'httpMethod' => 'POST',
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=testBoundary',
                'Content-Length' => mb_strlen($body),
            ],
            'body' => $body,
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [
                'foo' => 'bar',
                'bim' => 'baz',
            ],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'foo' => 'bar',
                'bim' => 'baz',
            ],
            '$_SERVER' => [
                'CONTENT_LENGTH' => '152',
                'CONTENT_TYPE' => 'multipart/form-data; boundary=testBoundary',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'POST',
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'multipart/form-data; boundary=testBoundary',
                'HTTP_CONTENT_LENGTH' => '152',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with multipart form data containing arrays(int $version)
    {
        $body = "--testBoundary\r
Content-Disposition: form-data; name=\"delete[categories][]\"\r
\r
123\r
--testBoundary\r
Content-Disposition: form-data; name=\"delete[categories][]\"\r
\r
456\r
--testBoundary--\r
";
        $event = [
            'version' => '1.0',
            'httpMethod' => 'POST',
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=testBoundary',
                'Content-Length' => mb_strlen($body),
            ],
            'body' => $body,
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [
                'delete' => [
                    'categories' => [
                        '123',
                        '456',
                    ],
                ],
            ],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'delete' => [
                    'categories' => [
                        '123',
                        '456',
                    ],
                ],
            ],
            '$_SERVER' => [
                'CONTENT_LENGTH' => '186',
                'CONTENT_TYPE' => 'multipart/form-data; boundary=testBoundary',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'POST',
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'multipart/form-data; boundary=testBoundary',
                'HTTP_CONTENT_LENGTH' => '186',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with multipart form data containing indexed arrays(int $version)
    {
        $body = "--testBoundary\r
Content-Disposition: form-data; name=\"users[0][id]\"\r
\r
1\r
--testBoundary\r
Content-Disposition: form-data; name=\"users[0][name]\"\r
\r
Ada\r
--testBoundary\r
Content-Disposition: form-data; name=\"users[1][id]\"\r
\r
2\r
--testBoundary\r
Content-Disposition: form-data; name=\"users[1][name]\"\r
\r
Grace\r
--testBoundary\r
Content-Disposition: form-data; name=\"ids[5]\"\r
\r
a\r
--testBoundary\r
Content-Disposition: form-data; name=\"ids[9]\"\r
\r
b\r
--testBoundary--\r
";
        $event = [
            'version' => '1.0',
            'httpMethod' => 'POST',
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=testBoundary',
                'Content-Length' => mb_strlen($body),
            ],
            'body' => $body,
        ];
        $expectedPost = [
            'users' => [
                ['id' => '1', 'name' => 'Ada'],
                ['id' => '2', 'name' => 'Grace'],
            ],
            'ids' => [
                5 => 'a',
                9 => 'b',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => $expectedPost,
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => $expectedPost,
            '$_SERVER' => [
                'CONTENT_LENGTH' => '460',
                'CONTENT_TYPE' => 'multipart/form-data; boundary=testBoundary',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'POST',
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'multipart/form-data; boundary=testBoundary',
                'HTTP_CONTENT_LENGTH' => '460',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with cookies(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'headers' => [
                'Cookie' => 'tz=Europe%2FParis; four=two; theme=light',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [
                'tz' => 'Europe/Paris',
                'four' => 'two',
                'theme' => 'light',
            ],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => '',
                'HTTP_COOKIE' => 'tz=Europe%2FParis; four=two; theme=light',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with invalid cookies(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'headers' => [
                'Cookie' => 'foo',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [
                'foo' => '',
            ],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => '',
                'HTTP_COOKIE' => 'foo',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with multipart file uploads(int $version)
    {
        $body = "--testBoundary\r
Content-Disposition: form-data; name=\"foo\"; filename=\"lorem.txt\"\r
Content-Type: text/plain\r
\r
Lorem ipsum dolor sit amet,
consectetur adipiscing elit.
\r
--testBoundary\r
Content-Disposition: form-data; name=\"bar\"; filename=\"cars.csv\"\r
\r
Year,Make,Model
1997,Ford,E350
2000,Mercury,Cougar
\r
--testBoundary--\r
";
        $event = [
            'version' => '1.0',
            'httpMethod' => 'POST',
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=testBoundary',
                'Content-Length' => mb_strlen($body),
            ],
            'body' => $body,
        ];

        $expectedGlobalVariables = [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [
                'foo' => [
                    'name' => 'lorem.txt',
                    'type' => 'text/plain',
                    'error' => 0,
                    'size' => 57,
                    'content' => "Lorem ipsum dolor sit amet,\nconsectetur adipiscing elit.\n",
                    'full_path' => 'lorem.txt',
                ],
                'bar' => [
                    'name' => 'cars.csv',
                    'type' => '',
                    'error' => 0,
                    'size' => 51,
                    'content' => "Year,Make,Model\n1997,Ford,E350\n2000,Mercury,Cougar\n",
                    'full_path' => 'cars.csv',
                ],
            ],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'CONTENT_LENGTH' => '323',
                'CONTENT_TYPE' => 'multipart/form-data; boundary=testBoundary',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'POST',
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'multipart/form-data; boundary=testBoundary',
                'HTTP_CONTENT_LENGTH' => '323',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ];

        $this->assertGlobalVariables($event, $expectedGlobalVariables);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with base64 encoded body(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'POST',
            'isBase64Encoded' => true,
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Content-Length' => mb_strlen('foo=bar'),
            ],
            'body' => base64_encode('foo=bar'),
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [
                'foo' => 'bar',
            ],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'foo' => 'bar',
            ],
            '$_SERVER' => [
                'CONTENT_LENGTH' => '7',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'POST',
                'QUERY_STRING' => '',
                'HTTP_CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'HTTP_CONTENT_LENGTH' => '7',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => 'foo=bar',
        ]);
    }

    public function test HTTP_HOST header()
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'headers' => [
                'Host' => 'www.example.com',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => '',
                'SERVER_NAME' => 'www.example.com',
                'HTTP_HOST' => 'www.example.com',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test PUT request(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'PUT',
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'PUT',
                'QUERY_STRING' => '',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test PATCH request(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'PATCH',
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'PATCH',
                'QUERY_STRING' => '',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test DELETE request(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'DELETE',
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'DELETE',
                'QUERY_STRING' => '',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test OPTIONS request(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'OPTIONS',
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'OPTIONS',
                'QUERY_STRING' => '',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with basic auth(int $version)
    {
        $event = [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'headers' => [
                'Authorization' => 'Basic ZmFrZTpzZWNyZXQ=',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [],
            '$_SERVER' => [
                'REQUEST_URI' => '/',
                'PHP_SELF' => '/',
                'PATH_INFO' => '/',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => '',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
                'HTTP_AUTHORIZATION' => 'Basic ZmFrZTpzZWNyZXQ=',
                // PHP-FPM automatically adds these variables
                'PHP_AUTH_USER' => 'fake',
                'PHP_AUTH_PW' => 'secret',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    #[DataProvider('provideStatusCodes')]
    public function test response with status code(int $expectedStatusCode)
    {
        $statusCode = $this->get('status-code.php', [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'queryStringParameters' => [
                'code' => $expectedStatusCode,
            ],
        ])['statusCode'];

        self::assertEquals($expectedStatusCode, $statusCode);
    }

    public static function provideStatusCodes(): array
    {
        return [[200], [301], [302], [400], [401], [403], [404], [500], [504]];
    }

    public function test response with headers()
    {
        $response = $this->get('response-headers.php', [
            'version' => '1.0',
            'httpMethod' => 'GET',
        ]);

        self::assertStringStartsWith('PHP/', $response['headers']['X-Powered-By'] ?? '');
        unset($response['headers']['X-Powered-By']);
        self::assertEquals([
            'Content-Type' => 'application/json',
            'X-Multivalue' => 'bar',
        ], $response['headers']);
    }

    public function test response with multivalue headers()
    {
        $response = $this->get('response-headers.php', [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'multiValueHeaders' => [],
        ]);

        self::assertStringStartsWith('PHP/', $response['multiValueHeaders']['X-Powered-By'][0] ?? '');
        unset($response['multiValueHeaders']['X-Powered-By']);
        self::assertEquals([
            'Content-Type' => ['application/json'],
            'X-Multivalue' => ['foo', 'bar'],
        ], $response['multiValueHeaders']);
    }

    public function test response with cookies()
    {
        $cookieHeader = $this->get('cookies.php')['headers']['Set-Cookie'];

        // Depending on the PHP version the date formatting is slightly different
        $cookieHeader = str_replace('12 Jan 2018', '12-Jan-2018', $cookieHeader);

        self::assertEquals('MyCookie=MyValue; expires=Fri, 12-Jan-2018 08:32:03 GMT; Max-Age=0; path=/hello/; domain=example.com; secure; HttpOnly', $cookieHeader);
    }

    public function test response with multiple cookies with multiheader()
    {
        $cookieHeader = $this->get('cookies.php', [
            'version' => '1.0',
            'httpMethod' => 'GET',
            'multiValueHeaders' => [],
        ])['multiValueHeaders']['Set-Cookie'];

        // Depending on the PHP version the date formatting is slightly different
        $cookieHeader[0] = str_replace('12 Jan 2018', '12-Jan-2018', $cookieHeader[0]);
        $cookieHeader[1] = str_replace('12 Jan 2018', '12-Jan-2018', $cookieHeader[1]);

        self::assertEquals('MyCookie=FirstValue; expires=Fri, 12-Jan-2018 08:32:03 GMT; Max-Age=0; path=/hello/; domain=example.com; secure; HttpOnly', $cookieHeader[0]);
        self::assertEquals('MyCookie=MyValue; expires=Fri, 12-Jan-2018 08:32:03 GMT; Max-Age=0; path=/hello/; domain=example.com; secure; HttpOnly', $cookieHeader[1]);
    }

    public function test response with error_log()
    {
        $response = $this->get('error.php');

        self::assertStringStartsWith('PHP/', $response['headers']['X-Powered-By'] ?? '');
        unset($response['headers']['X-Powered-By']);
        self::assertEquals([
            'Content-Type' => 'text/html; charset=UTF-8',
        ], $response['headers']);
    }

    /**
     * Checks that a timeout cause by the PHP-FPM limit (not the Lambda limit) can be recovered from
     */
    public function test FPM timeouts are recovered from()
    {
        $this->fpm = new FpmHandler(__DIR__ . '/fixtures/timeout.php', __DIR__ . '/fixtures/php-fpm.conf');
        $this->fpm->start();

        try {
            $this->handle([
                'version' => '1.0',
                'httpMethod' => 'GET',
            ], $this->fakeContext);
            $this->fail('No exception was thrown');
        } catch (Timeout) {
            // A single line starting with the request ID: Lambda turns each line into a separate log event
            self::assertMatchesRegularExpression('/^abc The PHP script timed out\. [^\n]+\n$/', ob_get_contents());

            // PHP-FPM should work after that
            $statusCode = $this->handle([
                'version' => '1.0',
                'httpMethod' => 'GET',
                'queryStringParameters' => [
                    'timeout' => 0,
                ],
            ], $this->fakeContext)['statusCode'];
            self::assertEquals(200, $statusCode);
        }
    }

    public function test a warmup request is sent to the application()
    {
        @unlink('/tmp/bref-warmup-test.json');
        $this->fpm = new FpmHandler(__DIR__ . '/fixtures/warmup.php', __DIR__ . '/fixtures/php-fpm.conf');
        $this->fpm->start();

        $this->fpm->warmUp('/login?foo=bar');

        self::assertSame([
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/login?foo=bar',
            'QUERY_STRING' => 'foo=bar',
            'HTTP_X_BREF_WARMUP' => '1',
            'HTTPS' => 'on',
            'HTTP_HOST' => 'localhost',
        ], json_decode(file_get_contents('/tmp/bref-warmup-test.json'), true));
    }

    public function test clients cannot send the warmup header()
    {
        @unlink('/tmp/bref-warmup-test.json');
        $this->fpm = new FpmHandler(__DIR__ . '/fixtures/warmup.php', __DIR__ . '/fixtures/php-fpm.conf');
        $this->fpm->start();

        $this->handle([
            'version' => '1.0',
            'httpMethod' => 'GET',
            'path' => '/login',
            'headers' => ['X-Bref-Warmup' => '1'],
        ], $this->fakeContext);

        $request = json_decode(file_get_contents('/tmp/bref-warmup-test.json'), true);
        self::assertSame('/login', $request['REQUEST_URI']);
        self::assertNull($request['HTTP_X_BREF_WARMUP']);
    }

    public function test a warmup request can target a domain()
    {
        @unlink('/tmp/bref-warmup-test.json');
        $this->fpm = new FpmHandler(__DIR__ . '/fixtures/warmup.php', __DIR__ . '/fixtures/php-fpm.conf');
        $this->fpm->start();

        $this->fpm->warmUp('https://app.example.com/login');

        $request = json_decode(file_get_contents('/tmp/bref-warmup-test.json'), true);
        self::assertSame('/login', $request['REQUEST_URI']);
        self::assertSame('app.example.com', $request['HTTP_HOST']);
        self::assertSame('on', $request['HTTPS']);
    }

    public function test a warmup request that times out restarts PHP_FPM()
    {
        $this->fpm = new FpmHandler(__DIR__ . '/fixtures/timeout.php', __DIR__ . '/fixtures/php-fpm.conf');
        $this->fpm->start();

        $this->fpm->warmUp('/?timeout=10', 500);

        self::assertStringStartsWith('Bref warm-up GET /?timeout=10 failed after ', ob_get_contents());
        // PHP-FPM answers the next request
        $statusCode = $this->handle([
            'version' => '1.0',
            'httpMethod' => 'GET',
            'queryStringParameters' => ['timeout' => 0],
        ], new Context('abc', (int) (microtime(true) * 1000) + 5000, 'abc', 'abc'))['statusCode'];
        self::assertEquals(200, $statusCode);
    }

    public function test an invalid warmup URI is ignored()
    {
        $this->fpm = new FpmHandler(__DIR__ . '/fixtures/request.php', __DIR__ . '/fixtures/php-fpm.conf');
        $this->fpm->start();

        $this->fpm->warmUp('login');
        $this->fpm->warmUp('//example.com/login');
        $this->fpm->warmUp('ftp://example.com/login');

        self::assertSame(
            "Bref warm-up: the URI must be a path starting with `/` or an absolute http(s) URI, got `login`\n"
            . "Bref warm-up: the URI must be a path starting with `/` or an absolute http(s) URI, got `//example.com/login`\n"
            . "Bref warm-up: the URI must be a path starting with `/` or an absolute http(s) URI, got `ftp://example.com/login`\n",
            ob_get_contents()
        );
    }

    /**
     * See https://github.com/brefphp/bref/issues/862
     */
    public function test worker logs are still written in case of a timeout()
    {
        $this->fpm = new FpmHandler(__DIR__ . '/fixtures/timeout.php', __DIR__ . '/fixtures/php-fpm.conf');
        $this->fpm->start();

        try {
            $this->handle([
                'version' => '1.0',
                'httpMethod' => 'GET',
            ], new Context('abc', time(), 'abc', 'abc'));
            $this->fail('No exception was thrown');
        } catch (Timeout) {
            $this->markTestSkipped('We can no longer test this since proc_open skips output buffering, we cannot capture the logs');
//            $logs = ob_get_contents();
//            self::assertStringContainsString('This is a log message', $logs);
        }
    }

    public function test requests that FPM fails to start are reported as errors()
    {
        $this->fpm = new FpmHandler(__DIR__ . '/fixtures/request.php', __DIR__ . '/fixtures/php-fpm-low-memory.conf');
        $this->fpm->start();

        try {
            $this->handle([
                'version' => '1.0',
                'httpMethod' => 'POST',
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'body' => implode('&', array_map(fn (int $i) => "a{$i}[]=1", range(1, 50000))),
            ], $this->fakeContext);
            $this->fail('No exception was thrown');
        } catch (FastCgiCommunicationFailed $e) {
            self::assertSame('PHP-FPM failed to start the request, the PHP-FPM logs contain the error', $e->getMessage());

            // PHP-FPM should work after that
            $statusCode = $this->handle([
                'version' => '1.0',
                'httpMethod' => 'GET',
            ], $this->fakeContext)['statusCode'];
            self::assertEquals(200, $statusCode);
        }
    }

    /**
     * @see https://github.com/brefphp/bref/issues/316
     */
    public function test large response()
    {
        // Repeat the test 5 times because some errors are random
        for ($i = 0; $i < 5; $i++) {
            $response = $this->get('large-response.php');

            self::assertStringEqualsFile(__DIR__ . '/fixtures/big-json.json', $response['body']);
        }
    }

    public function test warmer events do not invoke the application()
    {
        // Run `timeout.php` to make sure that the handler is not really executed.
        // If it was, then PHP-FPM would timeout (and error).
        $this->fpm = new FpmHandler(__DIR__ . '/fixtures/timeout.php', __DIR__ . '/fixtures/php-fpm.conf');
        $this->fpm->start();

        $result = $this->handle([
            'warmer' => true,
        ], $this->fakeContext);
        self::assertSame(200, $result['statusCode']);
        self::assertSame('Lambda is warm', $result['body']);
    }

    /**
     * @see https://github.com/brefphp/bref/issues/1369
     */
    public function test large logs()
    {
        $response = $this->get('large-logs.php');

        self::assertSame('Hello, world!', $response['body']);
    }

    public function test the body is streamed while the script runs()
    {
        $this->startFpm(__DIR__ . '/fixtures/streamed.php');
        $file = sys_get_temp_dir() . '/bref-test-' . uniqid();
        $event = new HttpRequestEvent([
            'version' => '1.0',
            'httpMethod' => 'GET',
            'queryStringParameters' => ['file' => $file],
        ]);
        $context = new Context('abc', (time() + 30) * 1000, 'abc', 'abc');

        $chunks = [];
        $lambdaResponse = new CallbackResponseStream(function (string $chunk) use (&$chunks, $file) {
            $chunks[] = $chunk;
            // The script only sends the rest once the first chunk is received
            if ($chunk === 'first') {
                touch($file);
            }
        });
        $this->fpm->handleRequest($event, $context, new HttpResponseWriter($lambdaResponse, null, streamed: true));
        unlink($file);

        // The status and headers, then the body chunk by chunk
        self::assertSame(['first', 'second'], array_slice($chunks, 1));
    }

    public function test a timeout after the first bytes is thrown while reading the body()
    {
        $this->startFpm(__DIR__ . '/fixtures/streamed.php');
        $event = new HttpRequestEvent([
            'version' => '1.0',
            'httpMethod' => 'GET',
            // The script waits for a file that never comes, after its first output
            'queryStringParameters' => ['file' => '/nonexistent'],
        ]);
        $chunks = [];
        $lambdaResponse = new CallbackResponseStream(function (string $chunk) use (&$chunks) {
            $chunks[] = $chunk;
        });

        try {
            $this->fpm->handleRequest($event, $this->fakeContext, new HttpResponseWriter($lambdaResponse, null, streamed: true));
            $this->fail('No exception was thrown');
        } catch (Timeout) {
            self::assertSame(['first'], array_slice($chunks, 1));
        }

        // PHP-FPM was restarted
        $response = $this->handle(['version' => '1.0', 'httpMethod' => 'GET', 'queryStringParameters' => ['file' => __FILE__]], $this->fakeContext);
        self::assertSame('firstsecond', $response['body']);
    }

    public function test a response not read to its end does not break the next one()
    {
        $this->startFpm(__DIR__ . '/fixtures/large-response.php');
        $event = new HttpRequestEvent(['version' => '1.0', 'httpMethod' => 'GET']);

        // Like the Runtime API refusing a response: nothing is wanted after its first write
        $writes = 0;
        $lambdaResponse = new CallbackResponseStream(function () use (&$writes) {
            $writes++;
            return false;
        });
        $this->fpm->handleRequest($event, $this->fakeContext, new HttpResponseWriter($lambdaResponse, null, streamed: true));

        // The rest of the body was not read: the status and headers were refused with the first chunk
        self::assertSame(1, $writes);

        // PHP-FPM may still be sending it: it is restarted
        $response = $this->handle(['version' => '1.0', 'httpMethod' => 'GET'], $this->fakeContext);
        self::assertStringEqualsFile(__DIR__ . '/fixtures/big-json.json', $response['body']);
        self::assertStringContainsString('The previous response was not entirely read from PHP-FPM', ob_get_contents());
    }

    public function test an error while starting the response is thrown as is()
    {
        $this->startFpm(__DIR__ . '/fixtures/streaming.php');
        $event = new HttpRequestEvent(['version' => '1.0', 'httpMethod' => 'GET']);
        // The status and headers cannot be sent
        $lambdaResponse = new CallbackResponseStream(fn () => throw new RuntimeException('Cannot start the response'));

        try {
            $this->fpm->handleRequest($event, $this->fakeContext, new HttpResponseWriter($lambdaResponse, null, streamed: true));
            $this->fail('No exception was thrown');
        } catch (RuntimeException $e) {
            self::assertSame('Cannot start the response', $e->getMessage());
        }

        // It is not a failure of PHP-FPM: it is not restarted
        self::assertStringNotContainsString('Bref will restart PHP-FPM', ob_get_contents());
    }

    public function test a streamed Function URL response keeps its status and headers and sends chunks as they are flushed()
    {
        $this->startFpm(__DIR__ . '/fixtures/streaming.php');
        $event = $this->functionUrlEvent();

        $chunks = [];
        $times = [];
        $lambdaResponse = new CallbackResponseStream(function (string $chunk) use (&$chunks, &$times) {
            $chunks[] = $chunk;
            $times[] = microtime(true);
        });
        // The runtime streams the responses to Function URLs in `RESPONSE_STREAM` mode (see LambdaRuntimeTest)
        $this->fpm->writeResponse($event, $this->fakeContext, new HttpResponseWriter($lambdaResponse, $event, streamed: true));

        // The status code and headers first
        $metadata = json_decode(substr($chunks[0], 0, -8), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(201, $metadata['statusCode']);
        self::assertSame('streamed-value', $metadata['headers']['X-Custom-Header']);
        self::assertSame('text/plain;charset=UTF-8', $metadata['headers']['Content-Type']);
        // Then the body, chunk by chunk as the script flushes them (200 ms apart)
        self::assertSame(['chunk-1', 'chunk-2', 'chunk-3'], array_slice($chunks, 1));
        self::assertGreaterThan(0.3, end($times) - $times[1]);
    }

    public function test the same response is buffered without response streaming()
    {
        $this->startFpm(__DIR__ . '/fixtures/streaming.php');

        $response = $this->handle($this->functionUrlEvent(), $this->fakeContext);

        self::assertSame(201, $response['statusCode']);
        self::assertSame('chunk-1chunk-2chunk-3', $response['body']);
        self::assertSame('streamed-value', $response['headers']['X-Custom-Header']);
    }

    private function functionUrlEvent(): array
    {
        return [
            'version' => '2.0',
            'rawPath' => '/',
            'rawQueryString' => '',
            'headers' => ['host' => 'abc.lambda-url.eu-west-3.on.aws'],
            'requestContext' => [
                'domainName' => 'abc.lambda-url.eu-west-3.on.aws',
                'http' => ['method' => 'GET', 'path' => '/', 'protocol' => 'HTTP/1.1', 'sourceIp' => '1.2.3.4'],
            ],
            'isBase64Encoded' => false,
        ];
    }

    public function test the response is sent before the work after fastcgi finish request()
    {
        $this->startFpm(__DIR__ . '/fixtures/finish-request.php');
        $file = sys_get_temp_dir() . '/bref-test-' . uniqid();
        $context = new Context('abc', (time() + 30) * 1000, 'abc', 'abc');

        $body = '';
        $doneWhenSent = null;
        $event = ['version' => '1.0', 'httpMethod' => 'GET', 'queryStringParameters' => ['file' => $file]];
        $lambdaResponse = new CallbackResponseStream(function (string $chunk) use (&$body) {
            $body .= $chunk;
        }, function () use ($file, &$doneWhenSent) {
            $doneWhenSent = file_exists($file);
        });
        $this->fpm->writeResponse($event, $context, new HttpResponseWriter($lambdaResponse, $event, streamed: false));

        // The client gets the response before the work that follows, the next invocation starts after it
        self::assertSame('Response', json_decode($body, true)['body']);
        self::assertFalse($doneWhenSent);
        self::assertFileExists($file);
        unlink($file);
    }

    public function test work after the response is stopped before the Lambda timeout()
    {
        $this->startFpm(__DIR__ . '/fixtures/finish-request.php');
        $file = sys_get_temp_dir() . '/bref-test-' . uniqid();

        // The work after the response lasts longer than the invocation (1 second left)
        $response = $this->handle(['version' => '1.0', 'httpMethod' => 'GET', 'queryStringParameters' => ['file' => $file, 'ms' => 3000]], $this->fakeContext);

        self::assertSame('Response', $response['body']);
        self::assertStringContainsString('The PHP script was still running after its response', ob_get_contents());
        // PHP-FPM was restarted: the script never finished
        self::assertFileDoesNotExist($file);
        $response = $this->handle(['version' => '1.0', 'httpMethod' => 'GET', 'queryStringParameters' => ['file' => $file, 'ms' => 0]], $this->fakeContext);
        self::assertSame('Response', $response['body']);
        unlink($file);
    }

    private function assertGlobalVariables(array $event, array $expectedGlobalVariables): void
    {
        $this->startFpm(__DIR__ . '/fixtures/request.php');
        $response = $this->handle($event, $this->fakeContext);

        $response = json_decode($response['body'], true);

        // Test global variables that cannot be hardcoded
        self::assertNotEmpty($response['$_SERVER']['HOME']);
        unset($response['$_SERVER']['HOME']);
        self::assertEqualsWithDelta(microtime(true), $response['$_SERVER']['REQUEST_TIME_FLOAT'], 5, '');
        unset($response['$_SERVER']['REQUEST_TIME_FLOAT']);
        self::assertEqualsWithDelta(time(), $response['$_SERVER']['REQUEST_TIME'], 5, '');
        unset($response['$_SERVER']['REQUEST_TIME']);

        // Test global variables that never change (simplifies all the tests)
        $response = $this->assertCommonServerVariables($response, $expectedGlobalVariables);

        self::assertEquals($expectedGlobalVariables, $response);
    }

    private function assertCommonServerVariables(array $response, array $expectedGlobalVariables): array
    {
        $expectedCommonVariables = [
            'USER' => get_current_user(),
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_NAME' => 'localhost',
            'SERVER_ADDR' => '127.0.0.1',
            'SERVER_PORT' => '80',
            'REMOTE_PORT' => '80',
            'REMOTE_ADDR' => '127.0.0.1',
            'SERVER_SOFTWARE' => 'bref',
            'SCRIPT_FILENAME' => __DIR__ . '/fixtures/request.php',
            'GATEWAY_INTERFACE' => 'FastCGI/1.0',
            'FCGI_ROLE' => 'RESPONDER',
            'LAMBDA_REQUEST_ID' => 'abc',
            '_X_AMZN_TRACE_ID' => 'abc',
        ];

        // Allow to override some keys
        $overriddenKeys = array_intersect_key($expectedGlobalVariables['$_SERVER'], $expectedCommonVariables);
        $expectedCommonVariables = array_merge($expectedCommonVariables, $overriddenKeys);
        self::assertEquals($expectedCommonVariables, array_intersect_key($response['$_SERVER'], $expectedCommonVariables));

        $keysToRemove = array_keys(array_diff_key($expectedCommonVariables, $overriddenKeys));
        foreach ($keysToRemove as $keyToRemove) {
            unset($response['$_SERVER'][$keyToRemove]);
        }

        return $response;
    }

    private function get(string $file, ?array $event = null): array
    {
        $this->startFpm(__DIR__ . '/fixtures/' . $file);

        return $this->handle($event ?? [
            'version' => '1.0',
            'httpMethod' => 'GET',
        ], $this->fakeContext);
    }

    private function startFpm(string $handler): void
    {
        if ($this->fpm) {
            $this->fpm->stop();
        }
        $this->fpm = new FpmHandler($handler, __DIR__ . '/fixtures/php-fpm.conf');
        $this->fpm->start();
    }

    public function test the client IP is exposed in the server variables()
    {
        $response = $this->get('request.php', [
            'version' => '2.0',
            'headers' => ['x-forwarded-for' => '1.2.3.4'],
            'requestContext' => ['http' => ['method' => 'GET', 'sourceIp' => '203.0.113.10']],
        ]);
        $server = json_decode($response['body'], true)['$_SERVER'];

        self::assertSame('203.0.113.10', $server['BREF_CLIENT_IP']);
        self::assertSame('127.0.0.1', $server['REMOTE_ADDR']);
    }

    public function test request with encoded data()
    {
        $event = [
            'version' => '2.0',
            'httpMethod' => 'GET',
            'path' => '/hello',
            'rawPath' => '/hello',
            'rawQueryString' => 'a=%3c%3d%3d%20%20foo+bar++%3d%3d%3e&b=%23%23%23Hello+World%23%23%23',
            'queryStringParameters' => [
                'a' => '<==  foo bar  ==>',
                'b' => '###Hello World###',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [
                'a' => '<==  foo bar  ==>',
                'b' => '###Hello World###',
            ],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'a' => '<==  foo bar  ==>',
                'b' => '###Hello World###',
            ],
            '$_SERVER' => [
                'REQUEST_URI' => '/hello?a=%3c%3d%3d%20%20foo+bar++%3d%3d%3e&b=%23%23%23Hello+World%23%23%23',
                'PHP_SELF' => '/hello',
                'PATH_INFO' => '/hello',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => 'a=%3c%3d%3d%20%20foo+bar++%3d%3d%3e&b=%23%23%23Hello+World%23%23%23',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    public function test request with single quotes()
    {
        $event = [
            'version' => '2.0',
            'httpMethod' => 'GET',
            'path' => '/hello',
            'rawPath' => '/hello',
            'rawQueryString' => 'firstname=Billy&surname=O%27Reilly',
            'queryStringParameters' => [
                'firstname' => 'Billy',
                'surname' => 'O\'Reilly',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [
                'firstname' => 'Billy',
                'surname' => 'O\'Reilly',
            ],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'firstname' => 'Billy',
                'surname' => 'O\'Reilly',
            ],
            '$_SERVER' => [
                'REQUEST_URI' => '/hello?firstname=Billy&surname=O%27Reilly',
                'PHP_SELF' => '/hello',
                'PATH_INFO' => '/hello',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => 'firstname=Billy&surname=O%27Reilly',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    public function test the query string reaches PHP as it was sent()
    {
        $event = [
            'version' => '2.0',
            'httpMethod' => 'GET',
            'path' => '/hello',
            'rawPath' => '/hello',
            // A URL that was not encoded, and a key without brackets sent twice
            'rawQueryString' => 'location=https://example.com/w/1?tk=a&pwd=b&foo=1&foo=2',
        ];
        $this->assertGlobalVariables($event, [
            // Parsed by PHP, like on any server: the URL is split on its `&`, the last `foo` wins
            '$_GET' => [
                'location' => 'https://example.com/w/1?tk=a',
                'pwd' => 'b',
                'foo' => '2',
            ],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'location' => 'https://example.com/w/1?tk=a',
                'pwd' => 'b',
                'foo' => '2',
            ],
            '$_SERVER' => [
                'REQUEST_URI' => '/hello?location=https://example.com/w/1?tk=a&pwd=b&foo=1&foo=2',
                'PHP_SELF' => '/hello',
                'PATH_INFO' => '/hello',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => 'location=https://example.com/w/1?tk=a&pwd=b&foo=1&foo=2',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    public function test request with backslash characters()
    {
        $event = [
            'version' => '2.0',
            'httpMethod' => 'GET',
            'path' => '/hello',
            'rawPath' => '/hello',
            'rawQueryString' => 'sum=10%5c2%3d5',
            'queryStringParameters' => [
                'sum' => '10\\2=5',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [
                'sum' => '10\\2=5',
            ],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'sum' => '10\\2=5',
            ],
            '$_SERVER' => [
                'REQUEST_URI' => '/hello?sum=10%5c2%3d5',
                'PHP_SELF' => '/hello',
                'PATH_INFO' => '/hello',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => 'sum=10%5c2%3d5',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    public function test request with null characters()
    {
        $event = [
            'version' => '2.0',
            'httpMethod' => 'GET',
            'path' => '/hello',
            'rawPath' => '/hello',
            'rawQueryString' => 'str=A%20string%20with%20containing%20%00%00%00%20nulls',
            'queryStringParameters' => [
                'str' => "A string with containing \0\0\0 nulls",
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [
                'str' => "A string with containing \0\0\0 nulls",
            ],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'str' => "A string with containing \0\0\0 nulls",
            ],
            '$_SERVER' => [
                'REQUEST_URI' => '/hello?str=A%20string%20with%20containing%20%00%00%00%20nulls',
                'PHP_SELF' => '/hello',
                'PATH_INFO' => '/hello',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => 'str=A%20string%20with%20containing%20%00%00%00%20nulls',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    public function test request with badly formed string()
    {
        $event = [
            'version' => '2.0',
            'httpMethod' => 'GET',
            'path' => '/hello',
            'rawPath' => '/hello',
            'rawQueryString' => 'arr[1=sid&arr[4][2=fred',
            'queryStringParameters' => [
                'arr[1' => 'sid',
                'arr[4][2' => 'fred',
            ],
        ];
        $this->assertGlobalVariables($event, [
            '$_GET' => [
                'arr_1' => 'sid',
                'arr' => [
                    '4' => 'fred',
                ],
            ],
            '$_POST' => [],
            '$_FILES' => [],
            '$_COOKIE' => [],
            '$_REQUEST' => [
                'arr_1' => 'sid',
                'arr' => [
                    '4' => 'fred',
                ],
            ],
            '$_SERVER' => [
                'REQUEST_URI' => '/hello?arr[1=sid&arr[4][2=fred',
                'PHP_SELF' => '/hello',
                'PATH_INFO' => '/hello',
                'REQUEST_METHOD' => 'GET',
                'QUERY_STRING' => 'arr[1=sid&arr[4][2=fred',
                'CONTENT_LENGTH' => '0',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'LAMBDA_INVOCATION_CONTEXT' => json_encode($this->fakeContext),
                'LAMBDA_REQUEST_CONTEXT' => '[]',
            ],
            'HTTP_RAW_BODY' => '',
        ]);
    }

    /**
     * The response of the handler, in the format of buffered invokers.
     */
    private function handle(array $event, Context $context): array
    {
        return $this->fpm->handle($event, $context);
    }
}
