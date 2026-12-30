<?php declare(strict_types=1);

namespace Bref\Event\Http;

use Bref\Event\InvalidLambdaEvent;
use Bref\Event\LambdaEvent;
use Crwlr\QueryString\Query;
use InvalidArgumentException;

use function str_contains;
use function str_starts_with;

/**
 * Represents a Lambda event that comes from a HTTP request.
 *
 * The event can come from API Gateway or ALB (Application Load Balancer).
 *
 * See the following for details on the JSON payloads for HTTP APIs;
 * https://docs.aws.amazon.com/apigateway/latest/developerguide/http-api-develop-integrations-lambda.html#http-api-develop-integrations-lambda.proxy-format
 */
final class HttpRequestEvent implements LambdaEvent
{
    private array $event;
    private string $method;
    private array $headers;
    private readonly string $queryString;
    private readonly float $payloadVersion;

    public function __construct(mixed $event)
    {
        // version 1.0 of the HTTP payload
        if (isset($event['httpMethod'])) {
            $this->method = strtoupper($event['httpMethod']);
        } elseif (isset($event['requestContext']['http']['method'])) {
            // version 2.0 - https://docs.aws.amazon.com/apigateway/latest/developerguide/http-api-develop-integrations-lambda.html#http-api-develop-integrations-lambda.proxy-format
            $this->method = strtoupper($event['requestContext']['http']['method']);
        } else {
            throw new InvalidLambdaEvent('API Gateway or ALB', $event);
        }

        $this->payloadVersion = (float) ($event['version'] ?? '1.0');
        $this->event = $event;
        $this->queryString = $this->extractQueryString();
        $this->headers = $this->extractHeaders();
    }

    /**
     * The GET request that Bref sends to the application during the cold start (`BREF_WARMUP_URI`). It has
     * the header `X-Bref-Warmup: 1`, which is removed from the requests of clients.
     *
     * `$uri` is a path (`/login?foo=bar`, the request has the host `localhost`) or an absolute URI
     * (`https://example.com/login`), for applications that depend on the domain.
     *
     * @throws InvalidArgumentException
     *
     * @internal
     */
    public static function warmUp(string $uri): self
    {
        $parts = parse_url($uri);
        $isPath = str_starts_with($uri, '/') && ! str_starts_with($uri, '//');
        $isAbsolute = isset($parts['scheme'], $parts['host']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true);
        if ($parts === false || (! $isPath && ! $isAbsolute)) {
            throw new InvalidArgumentException("the URI must be a path starting with `/` or an absolute http(s) URI, got `$uri`");
        }
        $host = $isAbsolute ? $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') : 'localhost';
        $scheme = $isAbsolute ? strtolower($parts['scheme']) : 'https';
        $path = $parts['path'] ?? '/';

        $event = new self([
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
        // Added after the headers are extracted, which removes it
        $event->headers['x-bref-warmup'] = ['1'];

        return $event;
    }

    public function toArray(): array
    {
        return $this->event;
    }

    public function getBody(): string
    {
        $requestBody = $this->event['body'] ?? '';
        if ($this->event['isBase64Encoded'] ?? false) {
            $requestBody = base64_decode($requestBody);
        }
        return $requestBody;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function hasMultiHeader(): bool
    {
        if ($this->isFormatV2()) {
            return false;
        }

        return isset($this->event['multiValueHeaders']);
    }

    public function getProtocol(): string
    {
        return $this->event['requestContext']['protocol'] ?? 'HTTP/1.1';
    }

    public function getProtocolVersion(): string
    {
        return ltrim($this->getProtocol(), 'HTTP/');
    }

    public function getContentType(): ?string
    {
        return $this->headers['content-type'][0] ?? null;
    }

    public function getRemotePort(): int
    {
        return (int) ($this->headers['x-forwarded-port'][0] ?? 80);
    }

    /**
     * @return array{string, string}|array{null, null}
     */
    public function getBasicAuthCredentials(): array
    {
        $authorizationHeader = trim($this->headers['authorization'][0] ?? '', " \t");

        if (! str_starts_with($authorizationHeader, 'Basic ')) {
            return [null, null];
        }

        $auth = base64_decode(trim(explode(' ', $authorizationHeader)[1], " \t"), true);

        if ($auth === false || ! str_contains($auth, ':')) {
            return [null, null];
        }

        return explode(':', $auth, 2);
    }

    /**
     * API Gateway, Function URLs and load balancers set X-Forwarded-Proto: clients can't choose its value.
     */
    public function isHttps(): bool
    {
        return ($this->headers['x-forwarded-proto'][0] ?? null) === 'https';
    }

    public function getServerPort(): int
    {
        return (int) ($this->headers['x-forwarded-port'][0] ?? 80);
    }

    public function getServerName(): string
    {
        return $this->headers['host'][0] ?? 'localhost';
    }

    public function getPath(): string
    {
        if ($this->isFormatV2()) {
            return $this->event['rawPath'] ?? '/';
        }

        /**
         * $event['path'] contains the URL always without the stage prefix.
         * $event['requestContext']['path'] contains the URL always with the stage prefix.
         * None of the represents the real URL because:
         * - the native API Gateway URL has the stage (`/dev`)
         * - with a custom domain, the URL doesn't have the stage (`/`)
         * - with CloudFront in front of AG, the URL doesn't have the stage (`/`)
         * Because it's hard to detect whether CloudFront is used, we will go with the "non-prefixed" URL ($event['path'])
         * as it's the one most likely used in production (because in production we use custom domains).
         * Since Bref now recommends HTTP APIs (that don't have a stage prefix), this problem will not be common anyway.
         * Full history:
         * - https://github.com/brefphp/bref/issues/67
         * - https://github.com/brefphp/bref/issues/309
         * - https://github.com/brefphp/bref/pull/794
         */
        return $this->event['path'] ?? '/';
    }

    public function getUri(): string
    {
        $queryString = $this->queryString;
        $uri = $this->getPath();
        if (! empty($queryString)) {
            $uri .= '?' . $queryString;
        }
        return $uri;
    }

    public function getQueryString(): string
    {
        return $this->queryString;
    }

    public function getQueryParameters(): array
    {
        return self::queryStringToArray($this->queryString);
    }

    /**
     * Whether the response to the event is streamed: Function URLs in `RESPONSE_STREAM` mode,
     * REST APIs in `STREAM` mode (HTTP APIs and ALBs cannot stream).
     *
     * Events are the same in streamed and buffered modes, and each mode breaks with the other's
     * response format: the `BREF_RESPONSE_STREAMING` environment variable says which mode is configured.
     *
     * @internal Used by the Bref runtime: handlers write to the HttpResponseWriter in both modes.
     */
    public static function isStreamed(mixed $event): bool
    {
        if (! getenv('BREF_RESPONSE_STREAMING') || ! is_array($event)) {
            return false;
        }
        // Function URL events have the same format as HTTP API v2 events, only their domain differs
        if (str_contains($event['requestContext']['domainName'] ?? '', '.lambda-url.')) {
            return true;
        }

        // REST API events have no version, HTTP API events have one (1.0 or 2.0), ALB events have no API ID,
        // WebSocket events have no HTTP method
        return ! isset($event['version']) && isset($event['requestContext']['apiId'], $event['httpMethod']);
    }

    public function getRequestContext(): array
    {
        return $this->event['requestContext'] ?? [];
    }

    public function getCookies(): array
    {
        if ($this->isFormatV2()) {
            $cookieParts = $this->event['cookies'] ?? [];
        } else {
            if (! isset($this->headers['cookie'])) {
                return [];
            }
            // Multiple "Cookie" headers are not authorized
            // https://stackoverflow.com/questions/16305814/are-multiple-cookie-headers-allowed-in-an-http-request
            $cookieHeader = $this->headers['cookie'][0];
            $cookieParts = array_map(fn (string $part) => trim($part, " \t"), explode(';', $cookieHeader));
        }

        $cookies = [];
        foreach ($cookieParts as $cookiePart) {
            $explode = explode('=', $cookiePart, 2);
            if (count($explode) !== 2) {
                continue;
            }
            [$cookieName, $cookieValue] = $explode;
            $cookies[$cookieName] = urldecode($cookieValue);
        }
        return $cookies;
    }

    /**
     * @return array<string,string>
     */
    public function getPathParameters(): array
    {
        return $this->event['pathParameters'] ?? [];
    }

    public function getSourceIp(): string
    {
        if ($this->isFormatV2()) {
            return $this->event['requestContext']['http']['sourceIp'] ?? '127.0.0.1';
        }

        return $this->event['requestContext']['identity']['sourceIp'] ?? '127.0.0.1';
    }

    /**
     * The IP address of the client, also behind CloudFront.
     *
     * Clients can send their own X-Forwarded-For header, so it can't be used here.
     * On Function URLs, clients that call the AWS domain directly instead of CloudFront can still choose this IP.
     *
     * @return string|null Null if AWS doesn't provide it (e.g. behind a load balancer).
     */
    public function getClientIp(): ?string
    {
        $requestContext = $this->getRequestContext();

        // Behind CloudFront, the source IP of Function URLs is CloudFront, while the one of API Gateway is the client
        if (str_ends_with($requestContext['domainName'] ?? '', '.on.aws')) {
            // CloudFront always overwrites this header. Format: "<ip>:<port>", also for IPv6
            $viewerIp = preg_replace('/:\d+$/D', '', $this->headers['cloudfront-viewer-address'][0] ?? '');
            if (filter_var($viewerIp, FILTER_VALIDATE_IP)) {
                return $viewerIp;
            }
        }

        $sourceIp = $requestContext['http']['sourceIp'] ?? $requestContext['identity']['sourceIp'] ?? null;

        // The "Test" feature of the API Gateway console sends "test-invoke-source-ip"
        return filter_var($sourceIp, FILTER_VALIDATE_IP) ? $sourceIp : null;
    }

    private function extractQueryString(): string
    {
        if ($this->isFormatV2()) {
            // Untouched, like nginx and Apache give it to PHP: the application can parse it its own way,
            // or check a signature computed on it
            return $this->event['rawQueryString'] ?? '';
        }

        // It is likely that we do not need to differentiate between API Gateway (Version 1) and ALB. However,
        // it would lead to a breaking change since the current implementation for API Gateway does not
        // support MultiValue query string. This way, the code is fully backward-compatible while
        // offering complete support for multi value query parameters on ALB. Later on there can
        // be a feature flag that allows API Gateway users to opt in to complete support as well.
        if (isset($this->event['requestContext']['elb'])) {
            // AWS differs between ALB with multiValue enabled or not (docs: https://docs.aws.amazon.com/elasticloadbalancing/latest/application/lambda-functions.html#multi-value-headers)
            $queryParameters = $this->event['multiValueQueryStringParameters'] ?? $this->event['queryStringParameters'] ?? [];

            $queryString = '';

            // AWS always deliver the list of query parameters as an array. Let's loop through all of the
            // query parameters available and parse them to get their original URL decoded values.
            foreach ($queryParameters as $key => $values) {
                // If multi-value is disabled, $values is a string containing the last parameter sent.
                // If multi-value is enabled, $values is *always* an array containing a list of parameters per key.
                // Even if we only send 1 parameter (e.g. my_param=1), AWS will still send an array [1] for my_param
                // when multi-value is enabled.
                // By forcing $values to be an array, we can be consistent with both scenarios by always parsing
                // all values available on a given key.
                $values = (array) $values;

                // Let's go ahead and undo AWS's work and rebuild the original string that formed the
                // Query Parameters so that php's native function `parse_str` can automatically
                // decode all keys and all values. The result is a PHP array with decoded
                // keys and values. See https://github.com/brefphp/bref/pull/693
                foreach ($values as $value) {
                    $queryString .= $key . '=' . $value . '&';
                }
            }

            // queryStringToArray() will automatically `urldecode` any value that needs decoding. This will allow parameters
            // like `?my_param[bref][]=first&my_param[bref][]=second` to properly work.
            return http_build_query(self::queryStringToArray($queryString), '', '&', \PHP_QUERY_RFC3986);
        }

        if (isset($this->event['multiValueQueryStringParameters']) && $this->event['multiValueQueryStringParameters']) {
            $queryParameterStr = [];
            // go through the params and url-encode the values, to build up a complete query-string
            foreach ($this->event['multiValueQueryStringParameters'] as $key => $value) {
                foreach ($value as $v) {
                    $queryParameterStr[] = $key . '=' . urlencode($v);
                }
            }

            // re-parse the query-string so it matches the format used when using PHP outside of Lambda
            // this is particularly important when using multi-value params - eg. myvar[]=2&myvar=3 ... = [2, 3]
            $queryParameters = self::queryStringToArray(implode('&', $queryParameterStr));

            return http_build_query($queryParameters, '', '&', \PHP_QUERY_RFC3986);
        }

        if (empty($this->event['queryStringParameters'])) {
            return '';
        }

        /*
         * Watch out: do not use $event['queryStringParameters'] directly!
         *
         * (that is no longer the case here but it was in the past with Bref 0.2)
         *
         * queryStringParameters does not handle correctly arrays in parameters
         * ?array[key]=value gives ['array[key]' => 'value'] while we want ['array' => ['key' = > 'value']]
         * In that case we should recreate the original query string and use parse_str which handles correctly arrays
         */
        return http_build_query($this->event['queryStringParameters'], '', '&', \PHP_QUERY_RFC3986);
    }

    private function extractHeaders(): array
    {
        // Normalize headers
        if (isset($this->event['multiValueHeaders'])) {
            $headers = $this->event['multiValueHeaders'];
        } else {
            $headers = $this->event['headers'] ?? [];
            // Turn the headers array into a multi-value array to simplify the code below
            $headers = array_map(function ($value): array {
                return [$value];
            }, $headers);
        }
        // Web servers like nginx and Apache drop these headers: `x_foo` would reach PHP
        // as the same HTTP_X_FOO variable as `x-foo`, and replace the value set by a proxy
        $headers = array_filter($headers, fn ($name) => ! str_contains((string) $name, '_'), ARRAY_FILTER_USE_KEY);
        $headers = array_change_key_case($headers, CASE_LOWER);
        // Reserved for the warm-up request of the FPM runtime: a client cannot pass its requests off as the warm-up
        unset($headers['x-bref-warmup']);

        $hasBody = ! empty($this->event['body']);
        // See https://stackoverflow.com/a/5519834/245552
        if ($hasBody && ! isset($headers['content-type'])) {
            $headers['content-type'] = ['application/x-www-form-urlencoded'];
        }

        // Auto-add the Content-Length header if it wasn't provided
        // See https://github.com/brefphp/bref/issues/162
        if ($hasBody && ! isset($headers['content-length'])) {
            $headers['content-length'] = [strlen($this->getBody())];
        }

        // Cookies are separated from headers in payload v2, we re-add them in there
        // so that we have the full original HTTP request
        if (! empty($this->event['cookies']) && $this->isFormatV2()) {
            $cookieHeader = implode('; ', $this->event['cookies']);
            $headers['cookie'] = [$cookieHeader];
        }

        return $headers;
    }

    /**
     * See https://docs.aws.amazon.com/apigateway/latest/developerguide/http-api-develop-integrations-lambda.html#http-api-develop-integrations-lambda.proxy-format
     */
    public function isFormatV2(): bool
    {
        return $this->payloadVersion === 2.0;
    }

    /**
     * When keys within a URL query string contain dots, PHP's parse_str() method
     * converts them to underscores. This method works around this issue so the
     * requested query array returns the proper keys with dots.
     *
     * @return array<string, string>
     *
     * @see https://github.com/brefphp/bref/issues/756
     * @see https://github.com/brefphp/bref/pull/1437
     */
    private static function queryStringToArray(string $query): array
    {
        return Query::fromString($query)->toArray();
    }
}
