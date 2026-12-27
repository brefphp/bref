<?php declare(strict_types=1);

namespace Bref\Test\Event\Http;

use Bref\Test\HttpRequestProxyTest;
// phpcs:ignore SlevomatCodingStandard.Namespaces.UnusedUses.UnusedUse -- the coding standard does not read attributes yet
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

abstract class CommonHttpTest extends TestCase implements HttpRequestProxyTest
{
    public static function provide API Gateway versions(): array
    {
        return [
            'v1' => [1],
            'v2' => [2],
        ];
    }

    public function test request with no version fallbacks to v1(): void
    {
        $this->fromFixture(__DIR__ . '/Fixture/ag-no-version.json');

        $this->assertBody('');
        $this->assertContentType(null);
        $this->assertHeaders([
            'accept' => ['*/*'],
            'accept-encoding' => ['gzip, deflate'],
            'cache-control' => ['no-cache'],
            'host' => ['example.org'],
            'user-agent' => ['PostmanRuntime/7.20.1'],
            'x-amzn-trace-id' => ['Root=1-ffffffff-ffffffffffffffffffffffff'],
            'x-forwarded-for' => ['1.1.1.1'],
            'x-forwarded-port' => ['443'],
            'x-forwarded-proto' => ['https'],
        ]);
        $this->assertMethod('GET');
        $this->assertUri('/path');
        $this->assertSourceIp('1.1.1.1');
    }

    #[DataProvider('provide API Gateway versions')]
    public function test simple request(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-simple.json");

        $this->assertBody('');
        $this->assertContentType(null);
        $this->assertCookies([]);
        $this->assertHeaders([
            'accept' => ['*/*'],
            'accept-encoding' => ['gzip, deflate'],
            'cache-control' => ['no-cache'],
            'host' => ['example.org'],
            'user-agent' => ['PostmanRuntime/7.20.1'],
            'x-amzn-trace-id' => ['Root=1-ffffffff-ffffffffffffffffffffffff'],
            'x-forwarded-for' => ['1.1.1.1'],
            'x-forwarded-port' => ['443'],
            'x-forwarded-proto' => ['https'],
        ]);
        $this->assertMethod('GET');
        $this->assertPath('/path');
        $this->assertProtocol('HTTP/1.1');
        $this->assertProtocolVersion('1.1');
        $this->assertQueryParameters([]);
        $this->assertQueryString('');
        $this->assertRemotePort(443);
        $this->assertServerName('example.org');
        $this->assertServerPort(443);
        $this->assertUri('/path');
        $this->assertHasMultiHeader(false);
        $this->assertSourceIp('1.1.1.1');
    }

    public function test v1 stage prefix is not included in the URL(): void
    {
        $this->fromFixture(__DIR__ . '/Fixture/ag-v1-stage-prefix.json');

        $this->assertPath('/path');
        $this->assertUri('/path');
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with query string(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-query-string.json");

        $this->assertPath('/path');
        $this->assertQueryParameters(['foo' => 'bar', 'baz.bar' => 'foo']);
        $this->assertQueryString('foo=bar&baz.bar=foo');
        $this->assertUri('/path?foo=bar&baz.bar=foo');
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with multivalues query string have basic support(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-query-string-multivalue.json");

        $this->assertQueryParameters([
            'foo' => ['bar', 'baz'],
            'cards' => ['birthday'],
            'colors' => [['red'], ['blue']],
            'shapes' => ['a' => ['square', 'triangle']],
            'myvar' => 'abc',
            'foo.bar' => ['baz'],
            'array' => ['one', 'two'],
        ]);
        if ($version === 2) {
            // Untouched, like nginx and Apache give it to PHP
            $this->assertQueryString('foo[]=bar&foo[]=baz&cards[]=birthday&colors[][]=red&colors[][]=blue&shapes[a][]=square&shapes[a][]=triangle&myvar=abc&foo.bar[]=baz&array=one&array=two');
            $this->assertUri('/path?foo[]=bar&foo[]=baz&cards[]=birthday&colors[][]=red&colors[][]=blue&shapes[a][]=square&shapes[a][]=triangle&myvar=abc&foo.bar[]=baz&array=one&array=two');
        } else {
            $this->assertQueryString('foo%5B0%5D=bar&foo%5B1%5D=baz&cards%5B0%5D=birthday&colors%5B0%5D%5B0%5D=red&colors%5B1%5D%5B0%5D=blue&shapes%5Ba%5D%5B0%5D=square&shapes%5Ba%5D%5B1%5D=triangle&myvar=abc&foo.bar%5B0%5D=baz&array%5B0%5D=one&array%5B1%5D=two');
            $this->assertUri('/path?foo%5B0%5D=bar&foo%5B1%5D=baz&cards%5B0%5D=birthday&colors%5B0%5D%5B0%5D=red&colors%5B1%5D%5B0%5D=blue&shapes%5Ba%5D%5B0%5D=square&shapes%5Ba%5D%5B1%5D=triangle&myvar=abc&foo.bar%5B0%5D=baz&array%5B0%5D=one&array%5B1%5D=two');
        }
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with arrays in query string(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-query-string-arrays.json");

        $this->assertQueryParameters([
            'vars' => [
                'val1' => 'foo',
                'val2' => ['bar'],
            ],
            'foo.bar' => ['baz'],
        ]);
        if ($version === 2) {
            // Untouched, like nginx and Apache give it to PHP
            $this->assertQueryString('vars[val1]=foo&vars[val2][]=bar&foo.bar[]=baz');
            $this->assertUri('/path?vars[val1]=foo&vars[val2][]=bar&foo.bar[]=baz');
        } else {
            $this->assertQueryString('vars%5Bval1%5D=foo&vars%5Bval2%5D%5B%5D=bar&foo.bar%5B%5D=baz');
            $this->assertUri('/path?vars%5Bval1%5D=foo&vars%5Bval2%5D%5B%5D=bar&foo.bar%5B%5D=baz');
        }
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with custom header(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-header-custom.json");
        $this->assertHeader('x-my-header', ['Hello world']);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with custom multi header(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-header-custom-multivalue.json");
        if ($version === 2) {
            // In v2, multi-value headers are joined by a comma
            // See https://docs.aws.amazon.com/apigateway/latest/developerguide/http-api-develop-integrations-lambda.html
            $this->assertHeader('x-my-header', ['Hello world,Hello john']);
        } else {
            $this->assertHeader('x-my-header', ['Hello world', 'Hello john']);
            $this->assertHasMultiHeader(true);
        }
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with numeric header(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-header-numeric.json");
        $this->assertHeader('12345', ['Hello world']);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with numeric multi header(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-header-numeric-multivalue.json");
        if ($version === 2) {
            // In v2, multi-value headers are joined by a comma
            // See https://docs.aws.amazon.com/apigateway/latest/developerguide/http-api-develop-integrations-lambda.html
            $this->assertHeader('12345', ['Hello world,Hello john']);
        } else {
            $this->assertHeader('12345', ['Hello world', 'Hello john']);
            $this->assertHasMultiHeader(true);
        }
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with raw body(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-json.json");

        $this->assertMethod('PUT');
        $this->assertContentType('application/json');
        $this->assertHeader('content-length', [13]);
        $this->assertBody('{"foo":"bar"}');
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with form data(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-form.json");

        $this->assertMethod('POST');
        $this->assertContentType('application/x-www-form-urlencoded');
        $this->assertHeader('content-length', [15]);
        $this->assertBody('foo=bar&bim=baz');
        $this->assertParsedBody([
            'foo' => 'bar',
            'bim' => 'baz',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with form data and content type(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-form-content-type.json");

        $this->assertContentType('application/x-www-form-urlencoded;charset=UTF-8');
        $this->assertParsedBody([
            'foo' => 'bar',
            'bim' => 'baz',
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
    public function test request with body and no content length(int $version, string $method): void
    {
        // These requests do not have a Content-Length header on purpose
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-missing-content-length-$method.json");

        $this->assertMethod($method);
        // We check the header is added automatically
        $this->assertHeader('content-length', [13]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request supports utf8 characters in body(int $version): void
    {
        // These requests have a multibyte body: 'Hello 🌍'
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-utf8.json");

        $this->assertBody('Hello 🌍');
        // We check the header is added automatically and takes multibyte into account
        $this->assertHeader('content-length', [10]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test the content type header is not case sensitive(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-content-type-lower-case.json");

        $this->assertContentType('application/json');
        $this->assertHeader('content-length', [13]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with multipart form data(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-form-multipart.json");

        $this->assertContentType('multipart/form-data; boundary=testBoundary');
        $this->assertHeader('content-length', [152]);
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
        $this->assertBody($body);
        $this->assertParsedBody([
            'foo' => 'bar',
            'bim' => 'baz',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with multipart form data containing arrays(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-form-multipart-arrays.json");

        $this->assertContentType('multipart/form-data; boundary=testBoundary');
        $this->assertHeader('content-length', [186]);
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
        $this->assertBody($body);
        $this->assertParsedBody([
            'delete' => [
                'categories' => [
                    '123',
                    '456',
                ],
            ],
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with multipart form data containing indexed arrays(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-form-multipart-indexed-arrays.json");

        $this->assertContentType('multipart/form-data; boundary=testBoundary');
        $this->assertParsedBody([
            'users' => [
                ['id' => '1', 'name' => 'Ada'],
                ['id' => '2', 'name' => 'Grace'],
            ],
            'ids' => [
                5 => 'a',
                9 => 'b',
            ],
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with malformed multipart form data(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-form-multipart-arrays-malformed.json");

        $this->assertContentType('multipart/form-data; boundary=testBoundary');
        $body = "--testBoundary\r
Content-Disposition: form-data; name=\"key0[key1][key2][\"\r
\r
123\r
--testBoundary--\r
";
        $this->assertBody($body);
        $this->assertParsedBody(['key0' => ['key1' => ['key2' => '123']]]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with multipart file uploads(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-form-multipart-files.json");

        $this->assertContentType('multipart/form-data; boundary=testBoundary');
        $this->assertHeader('content-length', [323]);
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
        $this->assertBody($body);
        $this->assertParsedBody(null);
        $this->assertUploadedFile(
            'foo',
            'lorem.txt',
            'text/plain',
            0,
            57,
            "Lorem ipsum dolor sit amet,\nconsectetur adipiscing elit.\n"
        );
        $this->assertUploadedFile(
            'bar',
            'cars.csv',
            'application/octet-stream',
            0,
            51,
            "Year,Make,Model\n1997,Ford,E350\n2000,Mercury,Cougar\n"
        );
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with cookies(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-cookies.json");

        $this->assertCookies([
            'tz' => 'Europe/Paris',
            'four' => 'two + 2',
            'theme' => 'light',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with invalid cookies(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-cookies-invalid.json");

        // See https://stackoverflow.com/a/61695783/245552
        $this->assertCookies([], 'foo');
    }

    #[DataProvider('provide API Gateway versions')]
    public function test POST request with base64 encoded body(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-base64.json");

        $this->assertMethod('POST');
        $this->assertContentType('application/x-www-form-urlencoded');
        $this->assertHeader('content-length', [7]);
        $this->assertBody('foo=bar');
        $this->assertParsedBody([
            'foo' => 'bar',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test PUT request(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-method-PUT.json");
        $this->assertMethod('PUT');
    }

    #[DataProvider('provide API Gateway versions')]
    public function test PATCH request(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-method-PATCH.json");
        $this->assertMethod('PATCH');
    }

    #[DataProvider('provide API Gateway versions')]
    public function test DELETE request(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-method-DELETE.json");
        $this->assertMethod('DELETE');
    }

    #[DataProvider('provide API Gateway versions')]
    public function test OPTIONS request(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-method-OPTIONS.json");
        $this->assertMethod('OPTIONS');
    }

    #[DataProvider('provide API Gateway versions')]
    public function test path parameters(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-path-parameters.json");
        $this->assertPathParameters([
            'bar' => 'abc',
            'baz' => 'def',
        ]);
    }

    #[DataProvider('provide API Gateway versions')]
    public function test request with basic auth(int $version): void
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-header-basic-auth.json");

        $this->assertBasicAuthUser('fake');
        $this->assertBasicAuthPassword('secret');
    }

    abstract protected function fromFixture(string $file): void;

    abstract protected function assertBody(string $expected): void;

    abstract protected function assertContentType(?string $expected): void;

    abstract protected function assertCookies(array $expected, string |null $expectedHeader = null): void;

    abstract protected function assertHeaders(array $expected): void;

    abstract protected function assertHeader(string $header, array $expectedValue): void;

    abstract protected function assertMethod(string $expected): void;

    abstract protected function assertPath(string $expected): void;

    abstract protected function assertQueryString(string $expected): void;

    abstract protected function assertQueryParameters(array $expected): void;

    abstract protected function assertProtocol(string $expected): void;

    abstract protected function assertProtocolVersion(string $expected): void;

    abstract protected function assertRemotePort(int $expected): void;

    abstract protected function assertServerName(string $expected): void;

    abstract protected function assertServerPort(int $expected): void;

    abstract protected function assertUri(string $expected): void;

    abstract protected function assertHasMultiHeader(bool $expected): void;

    abstract protected function assertParsedBody(array | null $expected): void;

    abstract protected function assertSourceIp(string $expected): void;

    abstract protected function assertBasicAuthUser(string $expected): void;

    abstract protected function assertBasicAuthPassword(string $expected): void;

    abstract protected function assertUploadedFile(
        string $key,
        string $filename,
        string $mimeType,
        int $error,
        int $size,
        string $content
    ): void;

    abstract protected function assertPathParameters(array $expected): void;
}
