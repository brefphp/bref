<?php declare(strict_types=1);

namespace Bref;

use Bref\Cloud\Laravel;
use RuntimeException;

/** @experimental */
class Cloud
{
    private static self $instance;

    private static string $team;
    private static string $environment;
    private static string $defaultEnvironment = 'dev';
    private static array $apps = [];
    /** @var array<string, array{path: string, patterns: string[]}> */
    private static array $packages = [];

    /**
     * Get or set the team.
     *
     * If a team is set via the CLI it will take precedence.
     */
    public static function team(?string $team = null): string
    {
        self::init();

        if ($team !== null) {
            // If a team is forced, it takes precedence
            if (isset($_SERVER['BREF_CLI_TEAM']) && $_SERVER['BREF_CLI_TEAM'] !== '') {
                $team = $_SERVER['BREF_CLI_TEAM'];
            }
            self::$team = $team;
        } elseif (! isset(self::$team)) {
            throw new RuntimeException('A Bref Cloud team must be set first: call `Bref\Cloud::team(...)`');
        }

        return self::$team;
    }

    /**
     * Get the app's environment: the `--env` option of the CLI, or else the default environment (`dev` unless
     * `defaultEnvironment()` sets another one).
     */
    public static function environment(): string
    {
        self::init();

        if (! isset(self::$environment)) {
            $environment = $_SERVER['BREF_CLI_ENV'] ?? '';
            self::$environment = $environment === '' ? self::$defaultEnvironment : $environment;
        }

        return self::$environment;
    }

    /**
     * Set the environment to use when the `--env` option is not set, e.g. `Cloud::defaultEnvironment('prod')`.
     * Call it before creating the app.
     */
    public static function defaultEnvironment(string $environment): void
    {
        self::init();

        if (isset(self::$environment)) {
            throw new RuntimeException('The default environment must be set first: call `Bref\Cloud::defaultEnvironment(...)` before creating the app and before `Bref\Cloud::environment()`');
        }
        self::$defaultEnvironment = $environment;
    }

    /**
     * The name or ID of a resource of a CloudFormation file (`addCloudFormation()`), e.g. the name of a
     * DynamoDB table: `Cloud::ref('CacheTable')`. The same as `!Ref` in CloudFormation.
     */
    public static function ref(string $resource): array
    {
        return ['Ref' => $resource];
    }

    /**
     * An attribute of a resource of a CloudFormation file (`addCloudFormation()`), e.g. the ARN of a
     * DynamoDB table: `Cloud::getAtt('CacheTable', 'Arn')`. The same as `!GetAtt` in CloudFormation.
     */
    public static function getAtt(string $resource, string $attribute): array
    {
        return ['Fn::GetAtt' => [$resource, $attribute]];
    }

    /**
     * A string with CloudFormation variables, e.g. `Cloud::sub('arn:aws:s3:::${Bucket}/*')`. The same as
     * `!Sub` in CloudFormation.
     *
     * @param array<string, mixed> $variables Values of the variables that are not resources or parameters.
     */
    public static function sub(string $string, array $variables = []): array
    {
        return ['Fn::Sub' => $variables === [] ? $string : [$string, $variables]];
    }

    /**
     * @internal
     */
    public static function app(Laravel $app): void
    {
        if (in_array($app, self::$apps, true)) {
            return;
        }

        self::$apps[] = $app;
    }

    /**
     * @param string[] $patterns
     *
     * @internal
     */
    public static function package(string $path, array $patterns): string
    {
        self::init();

        // Random string of 8 characters (prefixed with "a" to ensure it's not cast to a number)
        $uniqueId = 'a' . bin2hex(random_bytes(4));
        $packageKey = "\${packages:$uniqueId}";

        self::$packages[$uniqueId] = [
            'path' => realpath($path),
            'patterns' => $patterns,
        ];

        return $packageKey;
    }

    private static function init(): void
    {
        if (! isset(self::$instance)) {
            self::$instance = new self;
        }
    }

    private static function toArray(): array
    {
        $apps = array_map(fn ($app) => $app->toArray(), self::$apps);

        return [
            'team' => self::team(),
            'environment' => self::environment(),
            'packages' => self::$packages,
            'apps' => $apps,
        ];
    }

    /**
     * @internal
     */
    public function __destruct()
    {
        // `bref.php` failed, e.g. with an exception: PHP already reported the error, do not hide it with the configuration or another error
        if ((error_get_last()['type'] ?? null) === E_ERROR) {
            return;
        }

        echo json_encode(self::toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    }
}
