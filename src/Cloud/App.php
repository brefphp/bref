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

    /** @var array{name: string, migrate: bool}|null */
    protected ?array $database = null;

    /** @var list<array<string, mixed>> */
    protected array $queues = [];

    /** @var array{names: list<string>, certificate?: string}|null */
    private ?array $domain = null;

    /** @var list<string> */
    private array $beforeDeploy = [];

    /** @var list<array{file: string, content: string}> */
    private array $cloudFormation = [];

    /** @var list<string|array> */
    private array $securityGroups = [];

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
     * Run commands of the application with the new code before it receives traffic, after the migrations of
     * `useDatabase()`: when one fails, the deployment fails and the previous version stays live.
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
            'web' => $this->web,
            'queues' => $this->queues,
            'database' => $this->database,
            'domain' => $this->domain,
            'beforeDeploy' => $this->beforeDeploy,
            'permissions' => $this->permissions,
            'cloudFormation' => $this->cloudFormation,
            'vpc' => $this->vpc,
            'securityGroups' => $this->securityGroups,
            ...$optionals,
        ];
        $config = [
            'name' => $this->name,
            'type' => $type,
            'php' => $this->php,
            'region' => $this->region,
            'package' => Cloud::package($this->rootPath, $this->patterns),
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
