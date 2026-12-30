<?php declare(strict_types=1);

namespace Bref\Event\Http;

use Bref\Context\Context;
use LogicException;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use Nyholm\Psr7\Uri;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Riverline\MultiPartParser\LimitExceededException;
use Riverline\MultiPartParser\Part;
use Riverline\MultiPartParser\StreamedPart;
use RuntimeException;

use function str_starts_with;

/**
 * Bridges PSR-7 requests and responses with API Gateway or ALB event/response formats.
 */
final class Psr7Bridge
{
    private const UPLOADED_FILES_PREFIX = 'bref_upload_';

    /**
     * Create a PSR-7 server request from an AWS Lambda HTTP event.
     */
    public static function convertRequest(HttpRequestEvent $event, Context $context): ServerRequestInterface
    {
        $headers = $event->getHeaders();

        [$files, $parsedBody] = self::parseBodyAndUploadedFiles($event, $context->getAwsRequestId());
        [$user, $password] = $event->getBasicAuthCredentials();

        $server = array_filter([
            'CONTENT_LENGTH' => $headers['content-length'][0] ?? null,
            'CONTENT_TYPE' => $event->getContentType(),
            'DOCUMENT_ROOT' => getcwd(),
            'QUERY_STRING' => $event->getQueryString(),
            'REQUEST_METHOD' => $event->getMethod(),
            'SERVER_NAME' => $event->getServerName(),
            'SERVER_PORT' => $event->getServerPort(),
            'SERVER_PROTOCOL' => $event->getProtocol(),
            'PATH_INFO' => $event->getPath(),
            'HTTP_HOST' => $headers['host'] ?? null,
            'REMOTE_ADDR' => $event->getSourceIp(),
            'REMOTE_PORT' => $event->getRemotePort(),
            'BREF_CLIENT_IP' => $event->getClientIp(),
            'REQUEST_TIME' => time(),
            'REQUEST_TIME_FLOAT' => microtime(true),
            'REQUEST_URI' => $event->getUri(),
            'PHP_AUTH_USER' => $user,
            'PHP_AUTH_PW' => $password,
            'HTTPS' => $event->isHttps() ? 'on' : null,
        ], fn ($value) => $value !== null);

        foreach ($headers as $name => $values) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', (string) $name))] = $values[0];
        }

        /**
         * Nyholm/psr7 does not rewind body streams, we do it manually
         * so that users can fetch the content of the body directly.
         */
        $bodyStream = Stream::create($event->getBody());
        $bodyStream->rewind();

        /**
         * The URI is built from its parts because Nyholm/psr7 parses URI strings
         * with `parse_url()`, which rejects valid paths like `/foo:123`.
         */
        $uri = (new Uri)->withPath($event->getPath())->withQuery($event->getQueryString());

        $request = new ServerRequest(
            $event->getMethod(),
            $uri,
            $event->getHeaders(),
            $bodyStream,
            $event->getProtocolVersion(),
            $server
        );

        foreach ($event->getPathParameters() as $key => $value) {
            $request = $request->withAttribute($key, $value);
        }

        return $request->withUploadedFiles($files)
            ->withCookieParams($event->getCookies())
            ->withQueryParams($event->getQueryParameters())
            ->withParsedBody($parsedBody)
            ->withAttribute('lambda-event', $event)
            ->withAttribute('lambda-context', $context);
    }

    /**
     * Create a ALB/API Gateway response from a PSR-7 response.
     */
    public static function convertResponse(ResponseInterface $response): HttpResponse
    {
        $response->getBody()->rewind();
        $body = $response->getBody()->getContents();

        return new HttpResponse($body, $response->getHeaders(), $response->getStatusCode());
    }

    /**
     * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>|null} The uploaded files (UploadedFile instances, nested like the form keys) and the parsed body
     */
    private static function parseBodyAndUploadedFiles(HttpRequestEvent $event, string $awsRequestId): array
    {
        $contentType = $event->getContentType();
        if ($contentType === null || ! self::canHaveFormData($event)) {
            return [[], null];
        }

        if (str_starts_with($contentType, 'application/x-www-form-urlencoded')) {
            $parsedBody = [];
            // PHP keeps null bytes in $_POST, but parse_str() stops at the first one (and throws since PHP 8.6)
            parse_str(str_replace("\0", '%00', $event->getBody()), $parsedBody);
            return [[], $parsedBody];
        }

        try {
            return self::parseMultipartBody($contentType, $event->getBody(), $awsRequestId);
        } catch (LimitExceededException) {
            // PHP keeps the parts under the limit, the parser cannot: the whole body is ignored
            $maxParts = self::maxMultipartBodyParts();
            echo "$awsRequestId\tWARNING\tMultipart body parts limit exceeded $maxParts. To increase the limit change max_multipart_body_parts in php.ini.\n";
            return [[], null];
        } catch (LogicException) {
            // The parser throws on malformed bodies (empty form, missing boundary, truncated body…)
            // PHP ignores these instead of failing the request, so we do the same
            return [[], null];
        }
    }

    private static function canHaveFormData(HttpRequestEvent $event): bool
    {
        if ($event->getMethod() === 'POST') {
            return true;
        }

        // PHP only fills $_POST and $_FILES for POST requests, but PSR-7 lets us parse the body of other methods.
        // These are the methods Symfony (and Laravel) parses on a traditional server.
        if (! in_array($event->getMethod(), ['PUT', 'PATCH', 'DELETE', 'QUERY'], true)) {
            return false;
        }

        // HttpRequestEvent defaults to a form content type when the header is missing.
        // The body of these requests is often not a form (e.g. a raw file), so we need the actual header.
        $rawEvent = $event->toArray();
        $headers = array_change_key_case($rawEvent['multiValueHeaders'] ?? $rawEvent['headers'] ?? [], CASE_LOWER);

        if (! isset($headers['content-type'])) {
            return false;
        }

        $mediaType = rtrim(explode(';', (string) $event->getContentType())[0]);

        return in_array($mediaType, ['application/x-www-form-urlencoded', 'multipart/form-data'], true);
    }

    /**
     * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>|null} The uploaded files (UploadedFile instances, nested like the form keys) and the parsed body
     */
    private static function parseMultipartBody(string $contentType, string $body, string $awsRequestId): array
    {
        // Use PHP's limit on the number of parts, not the parser's (1000 parts), which ignored larger forms
        // even with a higher `max_input_vars`
        StreamedPart::setMaxParts(self::maxMultipartBodyParts());
        $document = new Part("Content-type: $contentType\r\n\r\n" . $body);
        if (! $document->isMultiPart()) {
            return [[], null];
        }
        // Like PHP, the fields over `max_input_vars` and the files over `max_file_uploads` are ignored, with a warning.
        // parse_str() would ignore the fields too, but with a warning that the application's error handler
        // could turn into an exception.
        $maxInputVars = (int) ini_get('max_input_vars');
        $maxFileUploads = (int) ini_get('max_file_uploads');
        $fileUploadsEnabled = (bool) ini_get('file_uploads');
        $fields = [];
        $fileFields = [];
        $uploadedFiles = [];
        $fileUploads = 0;
        $ignoredFields = 0;
        $ignoredFiles = 0;
        foreach ($document->getParts() as $part) {
            $name = $part->getName();
            // PHP ignores parts without a name, so we do the same
            if ($name === null) {
                continue;
            }
            if ($part->isFile()) {
                // Like PHP, the files are ignored when uploads are disabled
                if (! $fileUploadsEnabled) {
                    continue;
                }
                if ($part->getFileName() === '' && $part->getBody() === '') {
                    // Like PHP, empty file inputs (no file selected) do not count toward `max_file_uploads`,
                    // have no temporary file, and are reported as UPLOAD_ERR_NO_FILE
                    $uploadedFile = new UploadedFile('', 0, UPLOAD_ERR_NO_FILE, '', '');
                } else {
                    if ($fileUploads >= $maxFileUploads) {
                        $ignoredFiles++;
                        continue;
                    }
                    $fileUploads++;
                    $tmpPath = tempnam(sys_get_temp_dir(), self::UPLOADED_FILES_PREFIX);
                    if ($tmpPath === false) {
                        throw new RuntimeException('Unable to create a temporary directory');
                    }
                    file_put_contents($tmpPath, $part->getBody());
                    $uploadedFile = new UploadedFile($tmpPath, filesize($tmpPath), UPLOAD_ERR_OK, $part->getFileName(), $part->getMimeType());
                }
                // The value stands for the file until the keys are parsed below
                $fileFields[] = urlencode($name) . '=' . count($uploadedFiles);
                $uploadedFiles[] = $uploadedFile;
            } elseif (count($fields) >= $maxInputVars) {
                $ignoredFields++;
            } else {
                $fields[] = urlencode($name) . '=' . urlencode($part->getBody());
            }
        }
        if ($ignoredFields > 0) {
            echo "$awsRequestId\tWARNING\tInput variables exceeded $maxInputVars. To increase the limit change max_input_vars in php.ini.\n";
        }
        if ($ignoredFiles > 0) {
            echo "$awsRequestId\tWARNING\tMaximum number of allowable file uploads has been exceeded ($maxFileUploads). To increase the limit change max_file_uploads in php.ini.\n";
        }

        // All the keys are parsed in one go, in order, with parse_str: the same way PHP does natively.
        // Parsing them one at a time and merging the results with array_merge_recursive renumbered integer keys:
        // "users[0][id]" and "users[0][name]" ended up in two different array items.
        $parsedBody = null;
        if ($fields !== []) {
            $parsedBody = [];
            parse_str(implode('&', $fields), $parsedBody);
        }
        $files = [];
        if ($fileFields !== []) {
            parse_str(implode('&', $fileFields), $files);
            array_walk_recursive($files, function (&$value) use ($uploadedFiles): void {
                $value = $uploadedFiles[(int) $value];
            });
        }
        return [$files, $parsedBody];
    }

    private static function maxMultipartBodyParts(): int
    {
        $maxParts = ini_get('max_multipart_body_parts');
        // The default, -1, means `max_input_vars` + `max_file_uploads` (the setting does not exist before PHP 8.2.3)
        if ($maxParts === false || (int) $maxParts < 0) {
            return (int) ini_get('max_input_vars') + (int) ini_get('max_file_uploads');
        }

        return (int) $maxParts;
    }

    /**
     * Cleanup previously uploaded files.
     */
    public static function cleanupUploadedFiles(): void
    {
        // tempnam() adds 6 random characters to the prefix before PHP 8.4, and 19 since
        $tmpFiles = glob(sys_get_temp_dir() . '/' . self::UPLOADED_FILES_PREFIX . '*');

        if ($tmpFiles !== false) {
            foreach ($tmpFiles as $file) {
                if (is_file($file)) {
                    // Silence warnings, we don't want to crash the whole runtime
                    @unlink($file);
                }
            }
        }
    }
}
