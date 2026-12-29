<?php declare(strict_types=1);

namespace Bref\Cloud;

use Bref\Symfony\Messenger\Service\Sqs\SqsConsumer;
use Bref\SymfonyBridge\BrefKernel;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use RuntimeException;

/** @experimental */
class Symfony extends App
{
    /** @var string[] */
    public array $patterns = [
        '**',
        '!.DS_Store',
        '!**/.DS_Store',
        '!.idea/**',
        '!.git/**',
        '!.serverless/**',
        '!node_modules/**',
        '!tests/**',
        // Local configuration: the variables and the secrets of the environment replace it
        '!.env.local',
        '!.env.*.local',
        '!config/secrets/*/*.decrypt.private.php',
        // The downloaded JavaScript packages of AssetMapper, that `asset-map:compile` copies to `public/assets`
        '!assets/vendor/**',
        // Exclude the compiled assets except for the files that Symfony reads: AssetMapper, then Webpack Encore and Vite
        '!public/assets/**',
        'public/assets/manifest.json',
        'public/assets/importmap.json',
        'public/assets/entrypoint.*.json',
        '!public/build/**',
        'public/build/manifest.json',
        'public/build/entrypoints.json',
        'public/build/.vite',
        'public/build/.vite/*.json',
        '!var/**',
        // Where `asset-map:compile` writes the manifest and the import map since Symfony 8.2
        'var/assets',
        'var/assets/*.json',
    ];

    /** @var array<string, string> */
    public array $variables = [
        'APP_ENV' => 'prod',
        'APP_DEBUG' => '0',
        // The runtime only answers the requests of CloudFront, which sets these headers
        'SYMFONY_TRUSTED_PROXIES' => 'REMOTE_ADDR',
        'SYMFONY_TRUSTED_HEADERS' => 'x-forwarded-for,x-forwarded-host,x-forwarded-proto,x-forwarded-port',
    ];

    /** @var list<array{command: string, schedule: string}> */
    private array $crons = [];

    /**
     * @param string                                                                       $php              The PHP version to use, e.g. '8.5'.
     * @param string|null                                                                  $region           The AWS region to deploy to, e.g. 'eu-west-3'. Defaults to us-east-1.
     * @param string[]                                                                     $patterns         Path patterns to include or exclude from the deployment.
     * @param string                                                                       $assets           The directory of the public files, relative to `rootPath`. It must exist.
     * @param array<string, mixed>                                                         $variables        Environment variables to set in the Lambda.
     * @param 'arm'|'x86'|null                                                             $architecture     The architecture of all the functions. Defaults to ARM.
     * @param array{memory?: int, timeout?: int, tmp?: int, maxInstances?: int}            $web              Settings of the function that serves HTTP requests. `timeout` is in seconds, 28 by default, at most 58. `tmp` is the size of `/tmp` in MB, `maxInstances` the maximum number of requests that run at the same time.
     * @param array{memory?: int, timeout?: int, tmp?: int}                                $console          Settings of the function that runs `bin/console` commands. `timeout` is in seconds, 600 by default, at most 1800.
     * @param list<array<string, mixed>>                                                   $permissions      IAM statements added to the role of the functions, e.g. `[['Effect' => 'Allow', 'Action' => 'ses:SendEmail', 'Resource' => '*']]`.
     * @param array{subnetIds?: list<string|array>, securityGroupIds?: list<string|array>} $vpc              Run the functions in existing subnets, e.g. `['subnetIds' => ['subnet-…'], 'securityGroupIds' => ['sg-…']]`, like `provider.vpc` in serverless.yml.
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
        ?string $architecture = null,
        array $web = [],
        public array $console = [],
        array $permissions = [],
        array $vpc = [],
        ?int $logRetentionDays = null,
    ) {
        if (! class_exists(BrefKernel::class)) {
            throw new RuntimeException('Symfony applications need the Symfony bridge of Bref: composer require bref/symfony-bridge');
        }
        // Without it, Symfony writes its cache in the directory of the application, which is read-only on Lambda
        // The method comes from `BrefKernel`, or from `BrefKernelTrait` when the kernel must extend another class
        // @phpstan-ignore function.impossibleType (the class exists in the application only)
        if (class_exists('App\Kernel') && ! method_exists('App\Kernel', 'prepareCacheDir')) {
            throw new RuntimeException('App\Kernel must extend Bref\SymfonyBridge\BrefKernel instead of Symfony\Component\HttpKernel\Kernel, in src/Kernel.php (or use Bref\SymfonyBridge\BrefKernelTrait if it must extend another class)');
        }

        // Only the cache that the application uses, warmed up before deploying
        $appEnv = $variables['APP_ENV'] ?? $this->variables['APP_ENV'];
        // The directories themselves must be included for the last pattern to apply
        array_push($this->patterns, 'var/cache', "var/cache/$appEnv", "var/cache/$appEnv/**");

        parent::__construct($name, $php, $region, $rootPath, $patterns, $assets, $variables, $architecture, $web, $permissions, $vpc, $logRetentionDays);
    }

    /**
     * Use a database created in the Bref Cloud dashboard: Bref Cloud sets the `DATABASE_URL` variable, runs the
     * functions in the database's network, and runs `doctrine:migrations:migrate` on each deployment.
     *
     * @param string $name    The name of the database in the Bref Cloud dashboard.
     * @param bool   $migrate Whether to run the migrations on each deployment, before the new code receives traffic.
     */
    public function useDatabase(string $name, bool $migrate = true): self
    {
        if ($migrate && ! class_exists(DoctrineMigrationsBundle::class)) {
            throw new RuntimeException('useDatabase() runs the Doctrine migrations: composer require symfony/orm-pack, or disable them with `migrate: false`');
        }
        $this->database = ['name' => $name, 'migrate' => $migrate];

        return $this;
    }

    /**
     * Deploy an SQS queue, and a function that handles its messages with Symfony Messenger. The DSN of the queue is
     * in the `MESSENGER_TRANSPORT_DSN` variable for the first queue, and in `MESSENGER_TRANSPORT_DSN_<NAME>` for the
     * others, e.g. `MESSENGER_TRANSPORT_DSN_EMAILS`: use them in the `transports` of `config/packages/messenger.yaml`,
     * where the retries and the failure transport are configured too.
     *
     * @param string   $name         The name of the queue. A name that ends with `.fifo` is a FIFO queue, e.g. `orders.fifo`.
     * @param int|null $memory       The memory of the worker, in MB. 1024 by default.
     * @param int|null $timeout      The timeout of the worker, in seconds. 900 by default, at most 1800.
     * @param int|null $maxInstances The maximum number of messages handled at the same time. 20 by default.
     * @param int|null $tmp          The size of `/tmp`, in MB. 512 by default, at most 10240.
     */
    public function addQueue(string $name = 'default', ?int $memory = null, ?int $timeout = null, ?int $maxInstances = null, ?int $tmp = null): self
    {
        if (! class_exists(SqsConsumer::class)) {
            throw new RuntimeException('addQueue() needs the Symfony Messenger integration of Bref: composer require bref/symfony-messenger');
        }
        // Bref Cloud has the defaults, and validates the settings
        $this->queues[] = array_filter([
            'name' => $name,
            'memory' => $memory,
            'timeout' => $timeout,
            'maxInstances' => $maxInstances,
            'tmp' => $tmp,
        ], fn ($value) => $value !== null);

        return $this;
    }

    /**
     * Run a `bin/console` command on a schedule, with either a cron expression or a rate:
     *
     *     $app->addCron('app:send-report', cron: '0 8 ? * MON *');
     *     $app->addCron('app:sync', rate: Rate::minutes(5));
     *
     * @param string      $command A Symfony command without `php bin/console`, e.g. `app:send-report --weekly`.
     * @param string|null $cron    A cron expression of AWS, in UTC: minutes, hours, day of month, month, day of week, year. One of the two days must be `?`.
     * @param Rate|null   $rate    How often the command runs, e.g. `Rate::hours(1)`.
     */
    public function addCron(string $command, ?string $cron = null, ?Rate $rate = null): self
    {
        if (($cron === null) === ($rate === null)) {
            throw new RuntimeException("addCron('$command') needs either `cron`, e.g. `cron: '0 8 * * ? *'`, or `rate`, e.g. `rate: Rate::minutes(5)`");
        }
        $this->crons[] = [
            'command' => $command,
            'schedule' => $cron !== null ? CronExpression::parse($cron) : $rate->toExpression(),
        ];

        return $this;
    }

    /**
     * @internal
     */
    public function toArray(): array
    {
        return $this->config('symfony', [], [
            'console' => $this->console,
            'crons' => $this->crons,
        ]);
    }
}
