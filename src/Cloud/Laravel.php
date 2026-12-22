<?php declare(strict_types=1);

namespace Bref\Cloud;

use Bref\Cloud;
use Bref\LaravelHealthCheck\BrefHealthCheckServiceProvider;
use Bref\LaravelWebsockets\Handler as WebsocketsHandler;
use Bref\Monolog\CloudWatchFormatter;
use RuntimeException;

/** @experimental */
class Laravel
{
    /** @var string[] */
    public array $patterns = [
        '**',
        '!.idea/**',
        '!.git/**',
        '!.serverless/**',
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

    /**
     * @internal Only for Bref Cloud's own tests: no CloudFront distribution, which takes 5 to 10
     * minutes to create and as long to delete. The application is then served by its Function URL.
     */
    public bool $cdn = true;

    /** @var list<array{name: string, memory?: int, timeout?: int, maxInstances?: int, tries?: int, backoff?: int|list<int>}> */
    private array $queues = [];

    /** @var array{name: string, migrate: bool}|null */
    private ?array $database = null;

    /** @var array{names: list<string>, certificate?: string}|null */
    private ?array $domain = null;

    /** @var list<string> */
    private array $beforeDeploy = [];

    /** @var array{store?: 'database'|'dynamodb'}|null */
    private ?array $websockets = null;

    /** @var list<array{file: string, content: string}> */
    private array $cloudFormation = [];

    /** @var list<string|array> */
    private array $securityGroups = [];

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
     * @param string                                                                       $php          The PHP version to use, e.g. '8.5'.
     * @param string|null                                                                  $region       The AWS region to deploy to, e.g. 'eu-west-3'. Defaults to us-east-1.
     * @param string[]                                                                     $patterns     Path patterns to include or exclude from the deployment.
     * @param string                                                                       $assets       The directory of the public files, relative to `rootPath`. It must exist.
     * @param array<string, mixed>                                                         $variables    Environment variables to set in the Lambda.
     * @param 'arm'|'x86'|null                                                             $architecture The architecture of all the functions. Defaults to ARM.
     * @param array{memory?: int, timeout?: int}                                           $web          Settings of the function that serves HTTP requests.
     * @param array{memory?: int, timeout?: int}                                           $artisan      Settings of the function that runs the scheduler and commands.
     * @param list<array<string, mixed>>                                                   $permissions  IAM statements added to the role of the functions, e.g. `[['Effect' => 'Allow', 'Action' => 'ses:SendEmail', 'Resource' => '*']]`.
     * @param array{subnetIds?: list<string|array>, securityGroupIds?: list<string|array>} $vpc          Run the functions in existing subnets, e.g. `['subnetIds' => ['subnet-…'], 'securityGroupIds' => ['sg-…']]`, like `provider.vpc` in serverless.yml.
     * @param bool                                                                         $octane       Run the website with Laravel Octane instead of PHP-FPM.
     */
    public function __construct(
        public string $name,
        public string $php,
        public ?string $region = null,
        public string $rootPath = '.',
        array $patterns = [],
        public string $assets = 'public',
        array $variables = [],
        public bool $scheduler = false,
        public ?string $architecture = null,
        public array $web = [],
        public array $artisan = [],
        public array $permissions = [],
        public array $vpc = [],
        public bool $octane = false,
    ) {
        // Ensures the root path is never empty
        if (empty($this->rootPath)) {
            $this->rootPath = '.';
        }

        $this->patterns = array_merge($this->patterns, $patterns);

        $this->variables['APP_ENV'] = Cloud::environment();
        if (class_exists(CloudWatchFormatter::class)) {
            $this->variables['LOG_STDERR_FORMATTER'] = CloudWatchFormatter::class;
        }
        $this->variables = array_merge($this->variables, $variables);

        Cloud::app($this);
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
        $this->database = ['name' => $name, 'migrate' => $migrate];

        return $this;
    }

    /**
     * Run Laravel broadcasting and Laravel Echo on an API Gateway WebSocket API, with `bref/laravel-websockets`.
     *
     * @param 'database'|'dynamodb'|null $store Where the subscriptions are stored. By default, the database of `useDatabase()`, or else a DynamoDB table.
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
     */
    public function addQueue(
        string $name = 'default',
        ?int $memory = null,
        ?int $timeout = null,
        ?int $maxInstances = null,
        ?int $tries = null,
        int|array |null $backoff = null,
    ): self {
        // Bref Cloud has the defaults, and validates the settings
        $this->queues[] = array_filter([
            'name' => $name,
            'memory' => $memory,
            'timeout' => $timeout,
            'maxInstances' => $maxInstances,
            'tries' => $tries,
            'backoff' => $backoff,
        ], fn ($value) => $value !== null);

        return $this;
    }

    /**
     * Serve the application on custom domains, e.g. `->domain(['example.com', 'www.example.com'])`.
     * Create the certificate in ACM in us-east-1 first, and point the domains at the CloudFront domain of the environment.
     *
     * @param string|list<string> $names       Domain names. The first one is the URL of the application.
     * @param string|null         $certificate The ARN of the ACM certificate. By default, Bref Cloud uses the validated certificate of us-east-1 that covers every domain.
     */
    public function domain(string|array $names, ?string $certificate = null): self
    {
        $this->domain = ['names' => (array) $names];
        if ($certificate !== null) {
            $this->domain['certificate'] = $certificate;
        }

        return $this;
    }

    /**
     * Allow the functions to call AWS, e.g. `->allow('ses:SendEmail')`. Adds an IAM statement to
     * `permissions`, which takes any statement (conditions…).
     *
     * @param string|list<string> $actions   IAM actions, e.g. `s3:GetObject` or `['sqs:SendMessage', 'sqs:GetQueueUrl']`.
     * @param string|array        $resources ARNs, all resources by default. `Cloud::getAtt()` and `Cloud::sub()` reference the resources of `addCloudFormation()`.
     */
    public function allow(string|array $actions, string|array $resources = '*'): self
    {
        $this->permissions[] = ['Effect' => 'Allow', 'Action' => $actions, 'Resource' => $resources];

        return $this;
    }

    /**
     * Add security groups to the functions, on top of those of `vpc` or of the network of the
     * database of `useDatabase()`, e.g. to reach an ElastiCache cluster in the same VPC.
     *
     * @param string|array ...$securityGroupIds IDs, e.g. `sg-0123456789abcdef0`, or `Cloud::ref()`/`Cloud::getAtt()` for a security group of `addCloudFormation()`.
     */
    public function addSecurityGroup(string|array ...$securityGroupIds): self
    {
        $this->securityGroups = [...$this->securityGroups, ...array_values($securityGroupIds)];

        return $this;
    }

    /**
     * Deny actions to the functions, even those allowed elsewhere, e.g. `->deny('s3:DeleteObject')`.
     *
     * @param string|list<string> $actions   IAM actions, e.g. `s3:DeleteObject`.
     * @param string|array        $resources ARNs, all resources by default. `Cloud::getAtt()` and `Cloud::sub()` reference the resources of `addCloudFormation()`.
     */
    public function deny(string|array $actions, string|array $resources = '*'): self
    {
        $this->permissions[] = ['Effect' => 'Deny', 'Action' => $actions, 'Resource' => $resources];

        return $this;
    }

    /**
     * Deploy the resources of a CloudFormation file with the application, e.g. a DynamoDB table.
     * Reference them in `variables` and `allow()` with `Cloud::ref()` and `Cloud::getAtt()`.
     *
     * @param string $path A YAML or JSON file with `Resources` and `Outputs`: an absolute path, or relative to `rootPath`.
     */
    public function addCloudFormation(string $path): self
    {
        $file = str_starts_with($path, '/') || preg_match('#^[a-zA-Z]:[\\\\/]#', $path) ? $path : $this->rootPath . '/' . $path;
        $content = is_file($file) ? file_get_contents($file) : false;
        if ($content === false) {
            throw new RuntimeException("The CloudFormation file `$file` does not exist");
        }
        // Bref Cloud parses it
        $this->cloudFormation[] = ['file' => $path, 'content' => $content];

        return $this;
    }

    /**
     * Run Artisan commands with the new code before it receives traffic, after the migrations of
     * `useDatabase()`: when one fails, the deployment fails and the previous version stays live.
     *
     * @param string ...$commands Artisan commands without `php artisan`, e.g. `cache:clear`. They run on every deployment: they must be safe to run again.
     */
    public function beforeDeploy(string ...$commands): self
    {
        $this->beforeDeploy = [...$this->beforeDeploy, ...$commands];

        return $this;
    }

    /**
     * @internal
     */
    public function toArray(): array
    {
        $config = [
            'name' => $this->name,
            'type' => 'laravel',
            'php' => $this->php,
            'region' => $this->region,
            'package' => Cloud::package($this->rootPath, $this->patterns),
            'variables' => $this->variables,
            'scheduler' => $this->scheduler,
            // Bref Cloud runs the checks of bref/laravel-health-check when it is installed
            'healthChecks' => class_exists(BrefHealthCheckServiceProvider::class),
        ];
        // Bref Cloud has the defaults, and validates the settings
        foreach (['architecture', 'web', 'artisan', 'queues', 'database', 'domain', 'beforeDeploy', 'permissions', 'cloudFormation', 'vpc', 'securityGroups', 'octane'] as $option) {
            if ($this->$option !== null && $this->$option !== [] && $this->$option !== false) {
                $config[$option] = $this->$option;
            }
        }

        // Sent even empty: Bref Cloud picks the store
        if ($this->websockets !== null) {
            $config['websockets'] = $this->websockets;
        }

        if ($this->cdn) {
            $config = $this->packageAssets($config);
        } else {
            // Nothing would serve the assets
            $config['cdn'] = false;
        }

        return $config;
    }

    private function packageAssets(array $config): array
    {
        $assetsPath = $this->rootPath . '/' . $this->assets;
        if (! is_dir($assetsPath)) {
            throw new RuntimeException("The assets directory `{$this->assets}` does not exist in `{$this->rootPath}`: set `assets` to the directory of the public files, e.g. `public`");
        }

        // Ignore files:
        // - .
        // - ..
        // - PHP files
        // - symlinks (e.g. public/storage)
        // - .htaccess
        // - hot (created by the Vite development server)
        $fileList = scandir($assetsPath);
        $fileList = array_filter(
            $fileList,
            fn ($file) => ! in_array($file, ['.', '..', '.htaccess', 'hot'], true) && ! preg_match('/\.php$/', $file) && ! is_link($assetsPath . '/' . $file),
        );
        if (empty($fileList)) {
            return $config;
        }

        $config['assets'] = Cloud::package($assetsPath, [
            '**',
            '!*.php',
            '!.htaccess',
            '!hot',
            // Ignore the public storage symlink
            '!storage',
        ]);
        $config['routing'] = [];
        foreach ($fileList as $fileName) {
            $relativePath = $assetsPath . '/' . $fileName;
            if (is_dir($relativePath)) {
                $config['routing'][$fileName . '/*'] = "/$fileName";
            } else {
                $config['routing'][$fileName] = "/$fileName";
            }
        }

        return $config;
    }
}
