<?php declare(strict_types=1);

namespace Bref\Test\Event\Http;

use Bref\Context\Context;
use Bref\Event\Http\HttpRequestEvent;
use Bref\Event\Http\Psr7Bridge;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Symfony\Component\Process\Process;

use function assert;

class Psr7BridgeTest extends CommonHttpTest
{
    private ServerRequestInterface $request;

    public function test I can create a response from a PSR7 response()
    {
        $psr7Response = new Response(404, [
            'Content-Type' => 'application/json',
        ], json_encode(['foo' => 'bar'], JSON_THROW_ON_ERROR));

        $response = Psr7Bridge::convertResponse($psr7Response);
        self::assertSame([
            'isBase64Encoded' => false,
            'statusCode' => 404,
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'body' => json_encode(['foo' => 'bar'], JSON_THROW_ON_ERROR),
        ], $response->toApiGatewayFormat());
    }

    public function test HTTPS is set for HTTPS requests()
    {
        $https = Psr7Bridge::convertRequest(new HttpRequestEvent([
            'httpMethod' => 'GET',
            'headers' => ['X-Forwarded-Proto' => 'https'],
        ]), Context::fake());
        self::assertSame('on', $https->getServerParams()['HTTPS']);

        $http = Psr7Bridge::convertRequest(new HttpRequestEvent([
            'httpMethod' => 'GET',
            'headers' => ['X-Forwarded-Proto' => 'http'],
        ]), Context::fake());
        self::assertArrayNotHasKey('HTTPS', $http->getServerParams());
    }

    /**
     * @dataProvider provideUrisRejectedByParseUrl
     */
    public function test URIs that parse_url rejects are supported(string $path, string $queryString)
    {
        $event = new HttpRequestEvent([
            'version' => '2.0',
            'requestContext' => ['http' => ['method' => 'GET']],
            'rawPath' => $path,
            'rawQueryString' => $queryString,
        ]);
        $request = Psr7Bridge::convertRequest($event, Context::fake());

        self::assertSame($path, $request->getUri()->getPath());
        self::assertSame($queryString, $request->getUri()->getQuery());
    }

    public static function provideUrisRejectedByParseUrl(): iterable
    {
        yield ['/something/bla:1', ''];
        yield ['/:28017', ''];
        yield ['/something/bla:1', 'foo=bar'];
    }

    public function test cookie params from multiple cookie headers()
    {
        $event = new HttpRequestEvent([
            'version' => '1.0',
            'httpMethod' => 'GET',
            'multiValueHeaders' => [
                'Cookie' => ['a=1; b=2', 'c=3'],
            ],
        ]);
        $request = Psr7Bridge::convertRequest($event, Context::fake());

        self::assertSame(['a' => '1', 'b' => '2', 'c' => '3'], $request->getCookieParams());
    }

    public function test falsy server params are not dropped()
    {
        $event = new HttpRequestEvent([
            'httpMethod' => 'GET',
            'headers' => [
                'Content-Length' => '0',
                'Authorization' => 'Basic ' . base64_encode('user:'),
            ],
        ]);
        $request = Psr7Bridge::convertRequest($event, Context::fake());

        $serverParams = $request->getServerParams();
        self::assertSame('0', $serverParams['CONTENT_LENGTH']);
        self::assertSame('user', $serverParams['PHP_AUTH_USER']);
        self::assertSame('', $serverParams['PHP_AUTH_PW']);
    }

    /**
     * @dataProvider provide API Gateway versions
     */
    public function test POST request with multipart file uploads in indexed arrays(int $version)
    {
        $this->fromFixture(__DIR__ . "/Fixture/ag-v$version-body-form-multipart-files-indexed-arrays.json");

        $this->assertParsedBody([
            'documents' => [
                ['title' => 'Report'],
            ],
        ]);
        $documents = $this->request->getUploadedFiles()['documents'];
        self::assertSame([0], array_keys($documents));
        self::assertSame(['file', 'preview'], array_keys($documents[0]));
        self::assertSame('report.txt', $documents[0]['file']->getClientFilename());
        self::assertSame("Report text\n", $documents[0]['file']->getStream()->getContents());
        self::assertSame('notes.txt', $documents[0]['preview']->getClientFilename());
        self::assertSame("Notes text\n", $documents[0]['preview']->getStream()->getContents());
    }

    /**
     * @testWith ["PUT"]
     *           ["PATCH"]
     *           ["DELETE"]
     *           ["QUERY"]
     */
    public function test form data is parsed for other methods with a body(string $method)
    {
        $request = Psr7Bridge::convertRequest(new HttpRequestEvent([
            'httpMethod' => $method,
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => 'foo=bar&bim[]=baz',
        ]), Context::fake());

        self::assertSame(['foo' => 'bar', 'bim' => ['baz']], $request->getParsedBody());
        self::assertSame('foo=bar&bim[]=baz', $request->getBody()->getContents());
    }

    /**
     * @testWith ["PUT"]
     *           ["PATCH"]
     *           ["DELETE"]
     *           ["QUERY"]
     */
    public function test multipart fields and files are parsed for other methods with a body(string $method)
    {
        $request = Psr7Bridge::convertRequest(new HttpRequestEvent([
            'httpMethod' => $method,
            'headers' => ['Content-Type' => 'multipart/form-data; boundary=testBoundary'],
            'body' => "--testBoundary\r\nContent-Disposition: form-data; name=\"foo\"\r\n\r\nbar\r\n"
                . "--testBoundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.txt\"\r\n\r\nabc\r\n"
                . "--testBoundary--\r\n",
        ]), Context::fake());

        self::assertSame(['foo' => 'bar'], $request->getParsedBody());
        $file = $request->getUploadedFiles()['file'];
        self::assertSame('a.txt', $file->getClientFilename());
        self::assertSame('abc', $file->getStream()->getContents());
    }

    /**
     * @testWith ["PUT", null]
     *           ["PATCH", null]
     *           ["DELETE", null]
     *           ["QUERY", null]
     *           ["PUT", "application/json"]
     *           ["PUT", "multipart/mixed; boundary=testBoundary"]
     */
    public function test the body is not parsed without a form content type for other methods(string $method, ?string $contentType)
    {
        $body = "--testBoundary\r\nContent-Disposition: form-data; name=\"foo\"\r\n\r\nbar\r\n--testBoundary--\r\n";
        $request = Psr7Bridge::convertRequest(new HttpRequestEvent([
            'httpMethod' => $method,
            'headers' => $contentType === null ? [] : ['Content-Type' => $contentType],
            'body' => $body,
        ]), Context::fake());

        self::assertNull($request->getParsedBody());
        self::assertSame($body, $request->getBody()->getContents());
    }

    /**
     * @testWith ["POST"]
     *           ["PUT"]
     */
    public function test null bytes in form data are kept like PHP does(string $method)
    {
        $request = Psr7Bridge::convertRequest(new HttpRequestEvent([
            'httpMethod' => $method,
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => "a=1&b=x\0y&c=2",
        ]), Context::fake());

        self::assertSame(['a' => '1', 'b' => "x\0y", 'c' => '2'], $request->getParsedBody());
        self::assertSame("a=1&b=x\0y&c=2", $request->getBody()->getContents());
    }

    /**
     * @dataProvider provideMalformedMultipartBodies
     */
    public function test malformed multipart bodies are ignored like PHP does(string $contentType, string $body)
    {
        $event = new HttpRequestEvent([
            'httpMethod' => 'POST',
            'headers' => [
                'Content-Type' => $contentType,
            ],
            'body' => $body,
        ]);
        $request = Psr7Bridge::convertRequest($event, Context::fake());

        self::assertNull($request->getParsedBody());
        self::assertSame([], $request->getUploadedFiles());
        self::assertSame($body, $request->getBody()->getContents());
    }

    public function test multipart parts without a name are ignored like PHP does()
    {
        $event = new HttpRequestEvent([
            'httpMethod' => 'POST',
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=testBoundary',
            ],
            'body' => "--testBoundary\r\nContent-Disposition: form-data\r\n\r\nignored\r\n"
                . "--testBoundary\r\nContent-Disposition: form-data; filename=\"ignored.txt\"\r\n\r\nignored\r\n"
                . "--testBoundary\r\n\r\nignored\r\n"
                . "--testBoundary\r\nContent-Disposition: form-data; name=\"foo\"\r\n\r\nbar\r\n"
                . "--testBoundary--\r\n",
        ]);
        $request = Psr7Bridge::convertRequest($event, Context::fake());

        self::assertSame(['foo' => 'bar'], $request->getParsedBody());
        self::assertSame([], $request->getUploadedFiles());
    }

    /**
     * @dataProvider provideMultipartFields
     */
    public function test multipart fields are parsed like PHP does(array $parts, array $expected)
    {
        $request = self::multipartRequest($parts);

        self::assertSame($expected, $request->getParsedBody());
        self::assertSame([], $request->getUploadedFiles());
    }

    public function test multipart files keep their integer keys()
    {
        $request = self::multipartRequest([
            ['documents[0][file]', 'Report text', 'report.txt'],
            ['documents[0][preview]', 'Report preview', 'report.png'],
            ['documents[1][file]', 'Notes text', 'notes.txt'],
            ['ids[5]', 'Five', 'five.txt'],
            ['ids[9]', 'Nine', 'nine.txt'],
        ]);

        self::assertNull($request->getParsedBody());
        self::assertSame([
            'documents' => [
                ['file' => 'report.txt', 'preview' => 'report.png'],
                ['file' => 'notes.txt'],
            ],
            'ids' => [5 => 'five.txt', 9 => 'nine.txt'],
        ], self::clientFilenames($request->getUploadedFiles()));
        self::assertSame('Report preview', $request->getUploadedFiles()['documents'][0]['preview']->getStream()->getContents());
    }

    public function test multipart files are appended with empty brackets()
    {
        $request = self::multipartRequest([
            ['photos[]', 'First', 'first.jpg'],
            ['photos[]', 'Second', 'second.jpg'],
            ['albums[][cover]', 'Cover', 'cover.jpg'],
            ['albums[][cover]', 'Other cover', 'other.jpg'],
        ]);

        self::assertSame([
            'photos' => ['first.jpg', 'second.jpg'],
            'albums' => [['cover' => 'cover.jpg'], ['cover' => 'other.jpg']],
        ], self::clientFilenames($request->getUploadedFiles()));
    }

    public function test a repeated multipart file key keeps the last file like PHP does()
    {
        $request = self::multipartRequest([
            ['avatar', 'First', 'first.jpg'],
            ['avatar', 'Second', 'second.jpg'],
        ]);

        self::assertSame(['avatar' => 'second.jpg'], self::clientFilenames($request->getUploadedFiles()));
        self::assertSame('Second', $request->getUploadedFiles()['avatar']->getStream()->getContents());
    }

    public function test multipart fields and files with the same keys are parsed separately()
    {
        $request = self::multipartRequest([
            ['documents[0][title]', 'Report'],
            ['documents[0][file]', 'Report text', 'report.txt'],
            ['documents[1][title]', 'Notes'],
            ['documents[1][file]', 'Notes text', 'notes.txt'],
        ]);

        self::assertSame([
            'documents' => [
                ['title' => 'Report'],
                ['title' => 'Notes'],
            ],
        ], $request->getParsedBody());
        self::assertSame([
            'documents' => [
                ['file' => 'report.txt'],
                ['file' => 'notes.txt'],
            ],
        ], self::clientFilenames($request->getUploadedFiles()));
    }

    public function test multipart fields over max_input_vars are ignored like PHP does()
    {
        $parts = array_map(fn (int $i) => ["field$i", 'value'], range(1, 1001));

        [$request, $output] = self::withOutput(fn () => self::multipartRequest($parts));

        self::assertCount(1000, $request->getParsedBody());
        self::assertArrayHasKey('field1000', $request->getParsedBody());
        self::assertArrayNotHasKey('field1001', $request->getParsedBody());
        self::assertStringContainsString('Input variables exceeded 1000. To increase the limit change max_input_vars in php.ini.', $output);
    }

    public function test multipart files over max_file_uploads are ignored like PHP does()
    {
        $parts = array_map(fn (int $i) => ["file$i", 'content', "$i.txt"], range(1, 21));

        [$request, $output] = self::withOutput(fn () => self::multipartRequest($parts));

        self::assertCount(20, $request->getUploadedFiles());
        self::assertArrayHasKey('file20', $request->getUploadedFiles());
        self::assertArrayNotHasKey('file21', $request->getUploadedFiles());
        self::assertStringContainsString('Maximum number of allowable file uploads has been exceeded (20). To increase the limit change max_file_uploads in php.ini.', $output);
    }

    public function test multipart bodies over the parts limit are ignored()
    {
        // PHP's default limit: max_input_vars + max_file_uploads parts
        $parts = array_map(fn (int $i) => ["field$i", 'value'], range(1, 1021));

        [$request, $output] = self::withOutput(fn () => self::multipartRequest($parts));

        self::assertNull($request->getParsedBody());
        self::assertStringContainsString('Multipart body parts limit exceeded 1020. To increase the limit change max_multipart_body_parts in php.ini.', $output);
    }

    public function test empty file inputs do not count toward max_file_uploads like PHP does()
    {
        $parts = array_map(fn (int $i) => ["empty$i", '', ''], range(1, 21));
        $parts[] = ['file', 'content', 'file.txt'];

        [$request, $output] = self::withOutput(fn () => self::multipartRequest($parts));

        self::assertCount(22, $request->getUploadedFiles());
        self::assertSame('content', $request->getUploadedFiles()['file']->getStream()->getContents());
        self::assertSame('', $output);
    }

    public function test empty file inputs are reported as UPLOAD_ERR_NO_FILE like PHP does()
    {
        $tmpFilesBefore = glob(sys_get_temp_dir() . '/bref_upload_*') ?: [];

        $request = self::multipartRequest([
            ['no_file', '', ''],
            ['empty', '', 'empty.txt'],
            // The multipart parser trims this name to an empty string
            ['blank_name', 'content', ' '],
        ]);

        $uploadedFiles = $request->getUploadedFiles();
        self::assertSame(UPLOAD_ERR_NO_FILE, $uploadedFiles['no_file']->getError());
        self::assertSame(0, $uploadedFiles['no_file']->getSize());
        self::assertSame('', $uploadedFiles['no_file']->getClientFilename());
        self::assertSame('', $uploadedFiles['no_file']->getClientMediaType());

        self::assertSame(UPLOAD_ERR_OK, $uploadedFiles['empty']->getError());
        self::assertSame(0, $uploadedFiles['empty']->getSize());
        self::assertSame('empty.txt', $uploadedFiles['empty']->getClientFilename());
        self::assertSame('', $uploadedFiles['empty']->getStream()->getContents());

        self::assertSame(UPLOAD_ERR_OK, $uploadedFiles['blank_name']->getError());
        self::assertSame('content', $uploadedFiles['blank_name']->getStream()->getContents());

        self::assertCount(2, array_diff(glob(sys_get_temp_dir() . '/bref_upload_*') ?: [], $tmpFilesBefore));
    }

    public function test the multipart parts limit follows max_multipart_body_parts()
    {
        // `max_multipart_body_parts` can only be set in php.ini, so the request is converted in another PHP process
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $body = '';
            foreach ($argv as $i => $name) {
                if ($i > 0) {
                    $body .= "--testBoundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\nvalue\r\n";
                }
            }
            $request = Bref\Event\Http\Psr7Bridge::convertRequest(new Bref\Event\Http\HttpRequestEvent([
                'httpMethod' => 'POST',
                'headers' => ['Content-Type' => 'multipart/form-data; boundary=testBoundary'],
                'body' => $body . "--testBoundary--\r\n",
            ]), Bref\Context\Context::fake());
            echo json_encode($request->getParsedBody());
            PHP;
        $convert = function (string ...$names) use ($code): string {
            $process = new Process([PHP_BINARY, '-d', 'max_multipart_body_parts=3', '-r', $code, '--', ...$names], dirname(__DIR__, 3));
            $process->mustRun();
            return $process->getOutput();
        };

        self::assertSame('{"a":"value","b":"value","c":"value"}', $convert('a', 'b', 'c'));
        $output = $convert('a', 'b', 'c', 'd');
        self::assertStringContainsString('Multipart body parts limit exceeded 3. To increase the limit change max_multipart_body_parts in php.ini.', $output);
        self::assertStringEndsWith('null', $output);
    }

    public function test files are ignored when file_uploads is disabled like PHP does()
    {
        // `file_uploads` can only be set in php.ini, so the request is converted in another PHP process
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $request = Bref\Event\Http\Psr7Bridge::convertRequest(new Bref\Event\Http\HttpRequestEvent([
                'httpMethod' => 'POST',
                'headers' => ['Content-Type' => 'multipart/form-data; boundary=testBoundary'],
                'body' => "--testBoundary\r\nContent-Disposition: form-data; name=\"foo\"\r\n\r\nbar\r\n"
                    . "--testBoundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"file.txt\"\r\n\r\ncontent\r\n"
                    . "--testBoundary--\r\n",
            ]), Bref\Context\Context::fake());
            echo json_encode([$request->getParsedBody(), count($request->getUploadedFiles())]);
            PHP;
        $process = new Process([PHP_BINARY, '-d', 'file_uploads=0', '-r', $code], dirname(__DIR__, 3));
        $process->mustRun();

        self::assertSame('[{"foo":"bar"},0]', $process->getOutput());
    }

    public function test the client IP is in the server parameters()
    {
        $request = Psr7Bridge::convertRequest(new HttpRequestEvent([
            'version' => '2.0',
            'headers' => ['x-forwarded-for' => '1.2.3.4'],
            'requestContext' => ['http' => ['method' => 'GET', 'sourceIp' => '203.0.113.10']],
        ]), Context::fake());

        self::assertSame('203.0.113.10', $request->getServerParams()['BREF_CLIENT_IP']);
    }

    public function test uploaded files are deleted by the cleanup()
    {
        $event = new HttpRequestEvent([
            'httpMethod' => 'POST',
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=testBoundary',
            ],
            'body' => "--testBoundary\r\nContent-Disposition: form-data; name=\"foo\"; filename=\"foo.txt\"\r\n\r\nbar\r\n--testBoundary--\r\n",
        ]);
        $request = Psr7Bridge::convertRequest($event, Context::fake());
        $file = $request->getUploadedFiles()['foo']->getStream()->getMetadata('uri');
        self::assertFileExists($file);

        Psr7Bridge::cleanupUploadedFiles();

        self::assertFileDoesNotExist($file);
    }

    public static function provideMalformedMultipartBodies(): array
    {
        return [
            // Sent by browsers for a FormData with no fields
            'empty form' => ['multipart/form-data; boundary=testBoundary', "--testBoundary--\r\n"],
            'empty body' => ['multipart/form-data; boundary=testBoundary', ''],
            'no closing boundary' => ['multipart/form-data; boundary=testBoundary', "--testBoundary\r\nContent-Disposition: form-data; name=\"foo\"\r\n\r\nbar\r\n"],
            'no boundary in the content type' => ['multipart/form-data', "--testBoundary\r\nContent-Disposition: form-data; name=\"foo\"\r\n\r\nbar\r\n--testBoundary--\r\n"],
            'nested multipart/mixed part' => ['multipart/form-data; boundary=testBoundary', "--testBoundary\r\nContent-Disposition: form-data; name=\"foo\"\r\nContent-Type: multipart/mixed; boundary=nested\r\n\r\n--nested\r\nContent-Disposition: file; filename=\"foo.txt\"\r\n\r\nbar\r\n--nested--\r\n\r\n--testBoundary--\r\n"],
        ];
    }

    public static function provideMultipartFields(): array
    {
        return [
            'plain fields' => [
                [['foo', 'bar'], ['baz', 'qux']],
                ['foo' => 'bar', 'baz' => 'qux'],
            ],
            'list of objects' => [
                [['users[0][id]', '1'], ['users[0][name]', 'Ada'], ['users[1][id]', '2'], ['users[1][name]', 'Grace']],
                ['users' => [['id' => '1', 'name' => 'Ada'], ['id' => '2', 'name' => 'Grace']]],
            ],
            'explicit integer keys' => [
                [['ids[5]', 'a'], ['ids[9]', 'b']],
                ['ids' => [5 => 'a', 9 => 'b']],
            ],
            'empty brackets append' => [
                [['tags[]', 'a'], ['tags[]', 'b']],
                ['tags' => ['a', 'b']],
            ],
            'empty brackets after an integer key' => [
                [['tags[]', 'a'], ['tags[5]', 'b'], ['tags[]', 'c']],
                ['tags' => [0 => 'a', 5 => 'b', 6 => 'c']],
            ],
            'empty brackets create a new object each time' => [
                [['items[][id]', '1'], ['items[][id]', '2']],
                ['items' => [['id' => '1'], ['id' => '2']]],
            ],
            'nested string keys' => [
                [['user[address][city]', 'Sydney'], ['user[name]', 'Ada'], ['user[address][zip]', '2000']],
                ['user' => ['address' => ['city' => 'Sydney', 'zip' => '2000'], 'name' => 'Ada']],
            ],
            'repeated key keeps the last value' => [
                [['color', 'red'], ['color', 'blue']],
                ['color' => 'blue'],
            ],
            'repeated nested key keeps the last value' => [
                [['user[name]', 'Ada'], ['user[name]', 'Grace']],
                ['user' => ['name' => 'Grace']],
            ],
            'array replaces a previous value with the same name' => [
                [['tags', 'a'], ['tags[]', 'b']],
                ['tags' => ['b']],
            ],
            'dots and spaces in names become underscores' => [
                [['user.name', 'Ada'], ['first name', 'Grace'], ['user[first.name]', 'Lin']],
                ['user_name' => 'Ada', 'first_name' => 'Grace', 'user' => ['first.name' => 'Lin']],
            ],
            'unclosed bracket' => [
                [['user[name', 'Ada']],
                ['user_name' => 'Ada'],
            ],
            'integer name' => [
                [['0', 'a'], ['1', 'b']],
                [0 => 'a', 1 => 'b'],
            ],
            'special characters' => [
                [['q', "a&b=c+d %20 é\nline"], ['a&b', '1'], ['c=d', '2'], ['e+f', '3'], ['g%20h', '4']],
                ['q' => "a&b=c+d %20 é\nline", 'a&b' => '1', 'c=d' => '2', 'e+f' => '3', 'g%20h' => '4'],
            ],
            'empty value' => [
                [['foo', '']],
                ['foo' => ''],
            ],
        ];
    }

    /**
     * @param list<array{0: string, 1: string, 2?: string}> $parts The name, the value and, for a file, the file name of each part
     */
    private static function multipartRequest(array $parts): ServerRequestInterface
    {
        $body = '';
        foreach ($parts as $part) {
            $disposition = "form-data; name=\"$part[0]\"";
            if (isset($part[2])) {
                $disposition .= "; filename=\"$part[2]\"";
            }
            $body .= "--testBoundary\r\nContent-Disposition: $disposition\r\n\r\n$part[1]\r\n";
        }
        $event = new HttpRequestEvent([
            'httpMethod' => 'POST',
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=testBoundary',
            ],
            'body' => $body . "--testBoundary--\r\n",
        ]);

        return Psr7Bridge::convertRequest($event, Context::fake());
    }

    /**
     * @return array{0: mixed, 1: string} The result of the callback and what it printed
     */
    private static function withOutput(callable $callback): array
    {
        ob_start();
        try {
            $result = $callback();
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$result, $output];
    }

    /**
     * Replace each uploaded file with its file name, to compare the structure of the uploaded files.
     */
    private static function clientFilenames(array $uploadedFiles): array
    {
        array_walk_recursive($uploadedFiles, function (&$file): void {
            assert($file instanceof UploadedFileInterface);
            $file = $file->getClientFilename();
        });

        return $uploadedFiles;
    }

    protected function fromFixture(string $file): void
    {
        $event = new HttpRequestEvent(json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
        $this->request = Psr7Bridge::convertRequest($event, Context::fake());
    }

    protected function assertBody(string $expected): void
    {
        $this->assertEquals($expected, $this->request->getBody()->getContents());
    }

    protected function assertContentType(?string $expected): void
    {
        $this->assertEquals($expected, $this->request->getHeaderLine('Content-Type'));
    }

    protected function assertCookies(array $expected, string |null $expectedHeader = null): void
    {
        $this->assertEquals($expected, $this->request->getCookieParams());
    }

    protected function assertHeaders(array $expected): void
    {
        $this->assertEquals($expected, $this->request->getHeaders());
    }

    protected function assertMethod(string $expected): void
    {
        $this->assertEquals($expected, $this->request->getMethod());
        $this->assertEquals($expected, $this->request->getServerParams()['REQUEST_METHOD']);
    }

    protected function assertPath(string $expected): void
    {
        $this->assertEquals($expected, $this->request->getUri()->getPath());
    }

    protected function assertQueryString(string $expected): void
    {
        $this->assertEquals($expected, $this->request->getUri()->getQuery());
        $this->assertEquals($expected, $this->request->getServerParams()['QUERY_STRING'] ?? '');
    }

    protected function assertQueryParameters(array $expected): void
    {
        $this->assertEquals($expected, $this->request->getQueryParams());
    }

    protected function assertProtocol(string $expected): void
    {
        $this->assertEquals($expected, 'HTTP/' . $this->request->getProtocolVersion());
        $this->assertEquals($expected, $this->request->getServerParams()['SERVER_PROTOCOL']);
    }

    protected function assertProtocolVersion(string $expected): void
    {
        $this->assertEquals($expected, $this->request->getProtocolVersion());
    }

    protected function assertHeader(string $header, array $expectedValue): void
    {
        $this->assertTrue($this->request->hasHeader($header));
        $this->assertEquals($expectedValue, $this->request->getHeader($header));
    }

    protected function assertRemotePort(int $expected): void
    {
        // Nothing to do
    }

    protected function assertServerName(string $expected): void
    {
        // Nothing to do
    }

    protected function assertServerPort(int $expected): void
    {
        // Nothing to do
    }

    protected function assertUri(string $expected): void
    {
        $this->assertEquals($expected, (string) $this->request->getUri());
        $this->assertEquals($expected, $this->request->getServerParams()['REQUEST_URI']);
    }

    protected function assertHasMultiHeader(bool $expected): void
    {
        // Not applicable here
    }

    protected function assertParsedBody(array | null $expected): void
    {
        $this->assertEquals($expected, $this->request->getParsedBody());
    }

    protected function assertUploadedFile(
        string $key,
        string $filename,
        string $mimeType,
        int $error,
        int $size,
        string $content
    ): void {
        $uploadedFiles = $this->request->getUploadedFiles();
        $uploadedFile = $uploadedFiles[$key];
        assert($uploadedFile instanceof UploadedFileInterface);
        $this->assertEquals($filename, $uploadedFile->getClientFilename());
        $this->assertEquals($mimeType, $uploadedFile->getClientMediaType());
        $this->assertEquals($error, $uploadedFile->getError());
        $this->assertEquals($size, $uploadedFile->getSize());
        $this->assertEquals($content, $uploadedFile->getStream()->getContents());
    }

    protected function assertPathParameters(array $expected): void
    {
        $parameters = $this->request->getAttributes();
        unset($parameters['lambda-event'], $parameters['lambda-context']);
        $this->assertEquals($expected, $parameters);
    }

    protected function assertSourceIp(string $expected): void
    {
        $this->assertEquals($expected, $this->request->getServerParams()['REMOTE_ADDR']);
    }

    protected function assertBasicAuthUser(string $expected): void
    {
        $this->assertEquals($expected, $this->request->getServerParams()['PHP_AUTH_USER']);
    }

    protected function assertBasicAuthPassword(string $expected): void
    {
        $this->assertEquals($expected, $this->request->getServerParams()['PHP_AUTH_PW']);
    }
}
