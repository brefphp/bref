<?php declare(strict_types=1);

namespace Bref\Cloud;

use Bref\Cloud;
use RuntimeException;

/**
 * What `Laravel` and `Symfony` have in common.
 *
 * @internal
 */
abstract class App
{
    /** @var string[] */
    public array $patterns = [];

    /**
     * @internal Only for Bref Cloud's own tests: no CloudFront distribution, which takes 5 to 10
     * minutes to create and as long to delete. The application is then served by its Function URL.
     */
    public bool $cdn = true;

    /** @var array<string, mixed> */
    public array $variables = [];

    /** @var array{name?: string, type?: 'dsql', migrate: bool, backupRetentionDays?: int}|null */
    protected ?array $database = null;

    /** @var list<array<string, mixed>> */
    protected array $queues = [];

    /** @var array{names: list<string>, certificate?: string}|null */
    private ?array $domain = null;

    /** @var list<string> */
    private array $beforeDeploy = [];

    /** @var list<array{file: string, content: string}> */
    private array $cloudFormation = [];

    /** @var array<string, string> */
    private array $reusedResources = [];

    /** @var list<string|array> */
    private array $securityGroups = [];

    /** @var list<array<string, mixed>> */
    private array $functions = [];

    /** @var array{publicPath?: string} */
    private array $storage = [];

    /** The Dockerfile of `useDockerfile()`, as an absolute path. */
    private ?string $dockerfile = null;

    /** @var list<string> The options of `docker build`. */
    private array $dockerOptions = [];

    /**
     * See the subclasses for the documentation of the parameters.
     */
    protected function __construct(
        public string $name,
        public string $php,
        public ?string $region,
        public string $rootPath,
        array $patterns,
        public string $assets,
        array $variables,
        public ?string $architecture,
        public array $web,
        public array $permissions,
        public array $vpc,
        public ?int $logRetentionDays,
    ) {
        // Ensures the root path is never empty
        if (empty($this->rootPath)) {
            $this->rootPath = '.';
        }

        $this->patterns = array_merge($this->patterns, $patterns);
        $this->variables = array_merge($this->variables, $variables);

        Cloud::app($this);
    }

    /**
     * Serve the application on custom domains, e.g. `->domain(['example.com', 'www.example.com'])`.
     * Create the certificate in ACM in us-east-1 first, and point the domains at the CloudFront domain of the environment.
     *
     * @param string|list<string> $names       Domain names. The first one is the URL of the application.
     * @param string|null         $certificate The ARN of the ACM certificate. By default, Bref Cloud uses the validated certificate of us-east-1 that covers every domain.
     */
    public function domain(string|array $names, ?string $certificate = null): static
    {
        $this->domain = ['names' => (array) $names];
        if ($certificate !== null) {
            $this->domain['certificate'] = $certificate;
        }

        return $this;
    }

    /**
     * Configure the S3 bucket that stores the files of the application, e.g. `->storage(publicPath: 'public')`.
     * Without it, all the files are private.
     *
     * @param string $publicPath A directory of the bucket whose files anyone can read, e.g. `public`. Bref Cloud sets `AWS_URL` to the URL of the bucket: with Laravel, `Storage::url('public/avatar.png')` returns the URL of the file.
     */
    public function storage(string $publicPath): static
    {
        // Bref Cloud validates it
        $this->storage = ['publicPath' => $publicPath];

        return $this;
    }

    /**
     * Allow the functions to call AWS, e.g. `->allow('ses:SendEmail')`. Adds an IAM statement to
     * `permissions`, which takes any statement (conditions…).
     *
     * @param string|list<string> $actions   IAM actions, e.g. `s3:GetObject` or `['sqs:SendMessage', 'sqs:GetQueueUrl']`.
     * @param string|array        $resources ARNs, all resources by default. `Cloud::getAtt()` and `Cloud::sub()` reference the resources of `addCloudFormation()`.
     */
    public function allow(string|array $actions, string|array $resources = '*'): static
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
    public function addSecurityGroup(string|array ...$securityGroupIds): static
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
    public function deny(string|array $actions, string|array $resources = '*'): static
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
    public function addCloudFormation(string $path): static
    {
        $file = $this->absolutePath($path);
        $content = is_file($file) ? file_get_contents($file) : false;
        if ($content === false) {
            throw new RuntimeException("The CloudFormation file `$file` does not exist");
        }
        // Bref Cloud parses it
        $this->cloudFormation[] = ['file' => $path, 'content' => $content];

        return $this;
    }

    /**
     * Keep the resources of a stack deployed before with `serverless.yml`, instead of replacing them, e.g.
     * `->reuseResources(['Cdn' => 'websiteCDN060D946D'])`: the CloudFront distribution keeps its domain, and a
     * bucket its files. `bref deploy --preview` lists the resources to reuse.
     *
     * Not only for the first deployment: without this call, the next one creates new resources, e.g. an empty bucket.
     *
     * @param array<string, string> $logicalIds The logical IDs of the existing resources in CloudFormation, indexed by the logical IDs of the resources that Bref Cloud creates.
     */
    public function reuseResources(array $logicalIds): static
    {
        // Bref Cloud checks that they exist
        $this->reusedResources = array_merge($this->reusedResources, $logicalIds);

        return $this;
    }

    /**
     * Deploy a function with its own handler, e.g. `->addFunction('inbound-mail', InboundMail::class, sns: Cloud::ref('MailTopic'))`.
     * It has the code, the variables and the permissions of the other functions.
     *
     * @param string            $name         Lowercase letters, numbers and dashes, e.g. `inbound-mail`.
     * @param string            $handler      A class of the container of the application, or a PHP file that returns a handler.
     * @param int|null          $memory       The memory, in MB. 1024 by default.
     * @param int|null          $timeout      The timeout, in seconds. 28 by default, at most 1800.
     * @param int|null          $tmp          The size of `/tmp`, in MB. 512 by default, at most 10240.
     * @param int|null          $maxInstances The number of messages of `sqs` handled at the same time. 20 by default.
     * @param string|array|null $sqs          The ARN of an SQS queue whose messages the function handles, one at a time. For the jobs of the application, use `addQueue()`.
     * @param string|array|null $sns          The ARN of an SNS topic whose messages the function handles.
     * @param array|null        $eventBridge  The pattern of the EventBridge events that the function handles, e.g. `['source' => ['aws.s3']]`.
     *                                        `Cloud::ref()` and `Cloud::getAtt()` return the ARNs of the resources of `addCloudFormation()`.
     */
    public function addFunction(
        string $name,
        string $handler,
        ?int $memory = null,
        ?int $timeout = null,
        ?int $tmp = null,
        ?int $maxInstances = null,
        string|array |null $sqs = null,
        string|array |null $sns = null,
        ?array $eventBridge = null,
    ): static {
        // Bref Cloud has the defaults, and validates the settings
        $this->functions[] = array_filter([
            'name' => $name,
            'handler' => $handler,
            'memory' => $memory,
            'timeout' => $timeout,
            'tmp' => $tmp,
            'maxInstances' => $maxInstances,
            'sqs' => $sqs,
            'sns' => $sns,
            'eventBridge' => $eventBridge,
        ], fn ($value) => $value !== null);

        return $this;
    }

    /**
     * Deploy the functions as a container image built from a Dockerfile, instead of a zip: for the applications
     * above 250 MB, or that need system packages. The image is built on this machine, with Docker.
     * The PHP version is the one of the image, and `.dockerignore` replaces `patterns`.
     *
     * @param string   $path    The Dockerfile: an absolute path, or relative to `rootPath`, which is the build context.
     * @param string[] $options Options of `docker build`, e.g. `['--target=prod', '--build-arg=NODE_VERSION=24']`. Their paths are relative to `rootPath`.
     */
    public function useDockerfile(string $path = 'Dockerfile', array $options = []): static
    {
        $file = realpath($this->absolutePath($path));
        if ($file === false || ! is_file($file)) {
            throw new RuntimeException("The Dockerfile `$path` does not exist in `{$this->rootPath}`");
        }
        $this->dockerfile = $file;
        $this->dockerOptions = array_values($options);

        return $this;
    }

    /**
     * Run commands of the application with the new code before it receives traffic, after the migrations of
     * the database: when one fails, the deployment fails and the previous version stays live.
     *
     * @param string ...$commands Artisan or Symfony commands, without `php artisan` or `php bin/console`, e.g. `cache:clear`. They run on every deployment: they must be safe to run again.
     */
    public function beforeDeploy(string ...$commands): static
    {
        $this->beforeDeploy = [...$this->beforeDeploy, ...$commands];

        return $this;
    }

    /**
     * @internal
     */
    abstract public function toArray(): array;

    /**
     * The configuration sent to Bref Cloud, which has the defaults and validates the settings.
     *
     * @param array<string, mixed> $settings  Always sent.
     * @param array<string, mixed> $optionals Only sent when they are set.
     */
    protected function config(string $type, array $settings, array $optionals): array
    {
        $optionals = [
            'architecture' => $this->architecture,
            'logRetentionDays' => $this->logRetentionDays,
            'web' => $this->web,
            'storage' => $this->storage,
            'queues' => $this->queues,
            'functions' => $this->functions,
            'database' => $this->database,
            'domain' => $this->domain,
            'beforeDeploy' => $this->beforeDeploy,
            'permissions' => $this->permissions,
            'cloudFormation' => $this->cloudFormation,
            'reuseResources' => $this->reusedResources,
            'vpc' => $this->vpc,
            'securityGroups' => $this->securityGroups,
            ...$optionals,
        ];
        $config = [
            'name' => $this->name,
            'type' => $type,
            'php' => $this->php,
            'region' => $this->region,
            // The CLI builds the image, and Bref Cloud replaces this with its URI
            ...($this->dockerfile !== null
                ? ['image' => array_filter(['path' => realpath($this->rootPath), 'dockerfile' => $this->dockerfile, 'options' => $this->dockerOptions])]
                : ['package' => Cloud::package($this->rootPath, $this->patterns)]),
            'variables' => $this->variables,
            ...$settings,
        ];
        foreach ($optionals as $option => $value) {
            if ($value !== null && $value !== [] && $value !== false) {
                $config[$option] = $value;
            }
        }

        if (! $this->cdn) {
            // Nothing would serve the assets
            return [...$config, 'cdn' => false];
        }

        return $this->packageAssets($config);
    }

    private function absolutePath(string $path): string
    {
        return str_starts_with($path, '/') || preg_match('#^[a-zA-Z]:[\\\\/]#', $path) ? $path : $this->rootPath . '/' . $path;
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
        // - .DS_Store (created by macOS)
        // - hot (created by the Vite development server)
        $fileList = scandir($assetsPath);
        $fileList = array_filter(
            $fileList,
            fn ($file) => ! in_array($file, ['.', '..', '.htaccess', '.DS_Store', 'hot'], true) && ! preg_match('/\.php$/', $file) && ! is_link($assetsPath . '/' . $file),
        );
        if (empty($fileList)) {
            return $config;
        }

        $config['assets'] = Cloud::package($assetsPath, [
            '**',
            // Without `**/`, these patterns only match at the root of the directory
            '!*.php',
            '!**/*.php',
            '!.htaccess',
            '!**/.htaccess',
            '!.DS_Store',
            '!**/.DS_Store',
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
