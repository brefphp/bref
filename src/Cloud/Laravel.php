<?php declare(strict_types=1);

namespace Bref\Cloud;

use Bref\Cloud;
use Bref\LaravelDsql\DsqlServiceProvider;
use Bref\LaravelHealthCheck\BrefHealthCheckServiceProvider;
use Bref\LaravelWebsockets\Handler as WebsocketsHandler;
use Bref\Monolog\CloudWatchFormatter;
use RuntimeException;

/** @experimental */
class Laravel extends App
{
    /** @var string[] */
    public array $patterns = [
        '**',
        '!.DS_Store',
        '!**/.DS_Store',
        '!.idea/**',
        '!.git/**',
        '!.serverless/**',
        // Local configuration: the variables and the secrets of the environment replace it
        '!.env',
        '!.env.*',
        '!database/*.sqlite',
        '!node_modules/**',
        // Exclude assets except for the files that Laravel reads: the manifests, and the CSS of the fonts that `@fonts` inlines
        '!public/build/**',
        'public/build/manifest.json',
        'public/build/fonts-manifest.json',
        // The directory itself must be included for the pattern below to apply
        'public/build/assets',
        'public/build/assets/fonts-*.css',
        // With this file, Laravel loads the assets from the Vite development server
        '!public/hot',
        '!public/storage/**',
        '!resources/assets/**',
        '!resources/js/**',
        '!resources/css/**',
        '!resources/images/**',
        '!storage/**',
        // Force to include the public and private keys required by Laravel Passport
        'storage/oauth-private.key',
        'storage/oauth-public.key',
        '!tests/**',
    ];

    /** @var array{store?: 'database'|'dynamodb'}|null */
    private ?array $websockets = null;

    /** @var array<string, string> */
    public array $variables = [
        'APP_DEBUG' => '0',
        'LOG_CHANNEL' => 'stderr',
        'SESSION_DRIVER' => 'cookie',
        'FILESYSTEM_DISK' => 's3',
        'FILESYSTEM_CLOUD' => 's3',
        'FILESYSTEM_DRIVER' => 's3',
    ];

    /**
     * @param string                                                                       $php              The PHP version to use, e.g. '8.5'.
     * @param string|null                                                                  $region           The AWS region to deploy to, e.g. 'eu-west-3'. Defaults to us-east-1.
     * @param string[]                                                                     $patterns         Path patterns to include or exclude from the deployment.
     * @param string                                                                       $assets           The directory of the public files, relative to `rootPath`. It must exist.
     * @param array<string, mixed>                                                         $variables        Environment variables to set in the Lambda.
     * @param 'arm'|'x86'|null                                                             $architecture     The architecture of all the functions. Defaults to ARM.
     * @param array{memory?: int, timeout?: int, tmp?: int, maxInstances?: int}            $web              Settings of the function that serves HTTP requests. `timeout` is in seconds, 28 by default, at most 58. `tmp` is the size of `/tmp` in MB, `maxInstances` the maximum number of requests that run at the same time.
     * @param array{memory?: int, timeout?: int, tmp?: int}                                $artisan          Settings of the function that runs the scheduler and commands. `timeout` is in seconds, 600 by default, at most 1800.
     * @param list<array<string, mixed>>                                                   $permissions      IAM statements added to the role of the functions, e.g. `[['Effect' => 'Allow', 'Action' => 'ses:SendEmail', 'Resource' => '*']]`.
     * @param array{subnetIds?: list<string|array>, securityGroupIds?: list<string|array>} $vpc              Run the functions in existing subnets, e.g. `['subnetIds' => ['subnet-…'], 'securityGroupIds' => ['sg-…']]`, like `provider.vpc` in serverless.yml.
     * @param bool                                                                         $octane           Run the website with Laravel Octane instead of PHP-FPM.
     * @param int|null                                                                     $logRetentionDays How long CloudWatch keeps the logs, in days: one of the values it allows, e.g. 30 or 365. 90 by default, at most 3653. Reducing it deletes the older logs.
     */
    public function __construct(
        string $name,
        string $php,
        ?string $region = null,
        string $rootPath = '.',
        array $patterns = [],
        string $assets = 'public',
        array $variables = [],
        public bool $scheduler = false,
        ?string $architecture = null,
        array $web = [],
        public array $artisan = [],
        array $permissions = [],
        array $vpc = [],
        public bool $octane = false,
        ?int $logRetentionDays = null,
    ) {
        $this->variables['APP_ENV'] = Cloud::environment();
        if (class_exists(CloudWatchFormatter::class)) {
            $this->variables['LOG_STDERR_FORMATTER'] = CloudWatchFormatter::class;
        }

        parent::__construct($name, $php, $region, $rootPath, $patterns, $assets, $variables, $architecture, $web, $permissions, $vpc, $logRetentionDays);
    }

    /**
     * Use a database created in the Bref Cloud dashboard: Bref Cloud sets the `DB_*` variables, runs the
     * functions in the database's network, and runs `php artisan migrate --force` on each deployment.
     *
     * @param string $name    The name of the database in the Bref Cloud dashboard.
     * @param bool   $migrate Whether to run the migrations on each deployment, before the new code receives traffic.
     */
    public function useDatabase(string $name, bool $migrate = true): self
    {
        if (isset($this->database['type'])) {
            throw new RuntimeException('useDatabase() and useDsqlDatabase() cannot be used together: an application has one database');
        }
        $this->database = ['name' => $name, 'migrate' => $migrate];

        return $this;
    }

    /**
     * Create an Aurora DSQL database for each environment, with `bref/laravel-dsql`: Bref Cloud sets the `DB_*`
     * variables, allows the functions to connect to it, and runs `php artisan migrate --force` on each deployment.
     *
     * `bref remove` deletes the database with its environment. Removing this line from `bref.php` does not.
     *
     * @param bool     $migrate             Whether to run the migrations on each deployment, before the new code receives traffic.
     * @param int|null $backupRetentionDays How many days back the database can be restored to, also after it is deleted. 7 by default, at most 35, 0 to turn backups off.
     */
    public function useDsqlDatabase(bool $migrate = true, ?int $backupRetentionDays = null): self
    {
        if (! class_exists(DsqlServiceProvider::class)) {
            throw new RuntimeException('useDsqlDatabase() needs a Laravel package: composer require bref/laravel-dsql');
        }
        if (isset($this->database['name'])) {
            throw new RuntimeException('useDatabase() and useDsqlDatabase() cannot be used together: an application has one database');
        }
        // Bref Cloud has the defaults, and validates the settings
        $this->database = array_filter([
            'type' => 'dsql',
            'migrate' => $migrate,
            'backupRetentionDays' => $backupRetentionDays,
        ], fn ($value) => $value !== null);

        return $this;
    }

    /**
     * Run Laravel broadcasting and Laravel Echo on an API Gateway WebSocket API, with `bref/laravel-websockets`.
     *
     * @param 'database'|'dynamodb'|null $store Where the subscriptions are stored. By default, the database of `useDatabase()` or `useDsqlDatabase()`, or else a DynamoDB table.
     */
    public function useWebsockets(?string $store = null): self
    {
        if (! class_exists(WebsocketsHandler::class)) {
            throw new RuntimeException('useWebsockets() needs a Laravel package: composer require bref/laravel-websockets');
        }
        $this->websockets = $store === null ? [] : ['store' => $store];

        return $this;
    }

    /**
     * Deploy an SQS queue, and a function that runs its jobs. The first queue receives the jobs dispatched
     * without `onQueue()`, the others receive the jobs of `onQueue('<name>')`.
     *
     * @param string         $name         The name of the queue, as in `onQueue()`. A name that ends with `.fifo` is a FIFO queue, e.g. `orders.fifo`.
     * @param int|null       $memory       The memory of the worker, in MB. 1024 by default.
     * @param int|null       $timeout      The timeout of the worker, in seconds. 900 by default, at most 1800.
     * @param int|null       $maxInstances The maximum number of jobs that run at the same time. 20 by default.
     * @param int|null       $tries        How many times a job runs before it fails, for the jobs that do not set `$tries`. 3 by default.
     * @param int|int[]|null $backoff      The seconds to wait before retrying a job, for the jobs that do not set `$backoff`, e.g. `[10, 60, 300]`. `[10, 60]` by default, at most 900. Not on FIFO queues.
     * @param int|null       $tmp          The size of `/tmp`, in MB. 512 by default, at most 10240.
     */
    public function addQueue(
        string $name = 'default',
        ?int $memory = null,
        ?int $timeout = null,
        ?int $maxInstances = null,
        ?int $tries = null,
        int|array |null $backoff = null,
        ?int $tmp = null,
    ): self {
        // Bref Cloud has the defaults, and validates the settings
        $this->queues[] = array_filter([
            'name' => $name,
            'memory' => $memory,
            'timeout' => $timeout,
            'maxInstances' => $maxInstances,
            'tries' => $tries,
            'backoff' => $backoff,
            'tmp' => $tmp,
        ], fn ($value) => $value !== null);

        return $this;
    }

    /**
     * @internal
     */
    public function toArray(): array
    {
        return $this->config('laravel', [
            'scheduler' => $this->scheduler,
            // Bref Cloud runs the checks of bref/laravel-health-check when it is installed
            'healthChecks' => class_exists(BrefHealthCheckServiceProvider::class),
            // Sent even empty: Bref Cloud picks the store
            ...($this->websockets !== null ? ['websockets' => $this->websockets] : []),
        ], [
            'artisan' => $this->artisan,
            'octane' => $this->octane,
        ]);
    }
}
