<?php declare(strict_types=1);

namespace Bref\Test\Cloud;

class SymfonyTest extends BrefPhpTestCase
{
    /** Stands for `bref/symfony-bridge`, which these tests do not install. */
    private const BRIDGE = 'class_alias(stdClass::class, Bref\SymfonyBridge\BrefKernel::class);';

    public function test_the_default_configuration()
    {
        $app = $this->symfony(<<<'PHP'
            new Symfony(name: 'website', php: '8.5');
            PHP);

        self::assertSame([
            'name' => 'website',
            'type' => 'symfony',
            'php' => '8.5',
            'region' => null,
            'package' => [
                'path' => realpath($this->appDir),
                'patterns' => [
                    '**',
                    '!.DS_Store',
                    '!**/.DS_Store',
                    '!.idea/**',
                    '!.git/**',
                    '!.serverless/**',
                    '!node_modules/**',
                    '!tests/**',
                    '!.env.local',
                    '!.env.*.local',
                    '!config/secrets/*/*.decrypt.private.php',
                    '!assets/vendor/**',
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
                    'var/assets',
                    'var/assets/*.json',
                    'var/cache',
                    'var/cache/prod',
                    'var/cache/prod/**',
                ],
            ],
            'variables' => [
                'APP_ENV' => 'prod',
                'APP_DEBUG' => '0',
                'SYMFONY_TRUSTED_PROXIES' => 'REMOTE_ADDR',
                'SYMFONY_TRUSTED_HEADERS' => 'x-forwarded-for,x-forwarded-host,x-forwarded-proto,x-forwarded-port',
            ],
            'assets' => [
                'path' => realpath($this->appDir . '/public'),
                'patterns' => ['**', '!*.php', '!**/*.php', '!.htaccess', '!**/.htaccess', '!.DS_Store', '!**/.DS_Store', '!hot', '!storage'],
            ],
            'routing' => [
                'robots.txt' => '/robots.txt',
            ],
        ], $app);
    }

    public function test_the_settings()
    {
        $app = $this->symfony(<<<'PHP'
            $app = new Symfony(
                name: 'website',
                php: '8.5',
                region: 'eu-west-3',
                architecture: 'x86',
                web: ['memory' => 2048],
                console: ['timeout' => 300],
                logRetentionDays: 30,
            );
            $app->domain('example.com')
                ->storage(publicPath: 'public')
                ->allow('ses:SendEmail')
                ->beforeDeploy('app:index');
            PHP);

        self::assertSame('eu-west-3', $app['region']);
        self::assertSame('x86', $app['architecture']);
        self::assertSame(['memory' => 2048], $app['web']);
        self::assertSame(['timeout' => 300], $app['console']);
        self::assertSame(30, $app['logRetentionDays']);
        self::assertSame(['names' => ['example.com']], $app['domain']);
        self::assertSame(['publicPath' => 'public'], $app['storage']);
        self::assertSame([['Effect' => 'Allow', 'Action' => 'ses:SendEmail', 'Resource' => '*']], $app['permissions']);
        self::assertSame(['app:index'], $app['beforeDeploy']);
    }

    public function test_the_deployed_cache_is_the_one_of_APP_ENV()
    {
        $app = $this->symfony(<<<'PHP'
            new Symfony(name: 'website', php: '8.5', patterns: ['!docs/**'], variables: ['APP_ENV' => 'staging']);
            PHP);

        self::assertSame('staging', $app['variables']['APP_ENV']);
        self::assertSame(['var/cache', 'var/cache/staging', 'var/cache/staging/**', '!docs/**'], array_slice($app['package']['patterns'], -4));
    }

    public function test_crons()
    {
        $app = $this->symfony(<<<'PHP'
            $app = new Symfony(name: 'website', php: '8.5');
            $app->addCron('app:send-report --weekly', cron: '0 8 ? * MON *');
            $app->addCron('app:sync', rate: Rate::minutes(5));
            PHP);

        self::assertSame([
            ['command' => 'app:send-report --weekly', 'schedule' => 'cron(0 8 ? * MON *)'],
            ['command' => 'app:sync', 'schedule' => 'rate(5 minutes)'],
        ], $app['crons']);
    }

    public function test_a_cron_needs_either_an_expression_or_a_rate()
    {
        $start = "Cloud::team('acme');" . self::BRIDGE . "(new Symfony(name: 'website', php: '8.5'))->";

        $this->assertBrefPhpFails($start . "addCron('app:sync');", "addCron('app:sync') needs either `cron`");
        $this->assertBrefPhpFails($start . "addCron('app:sync', '0 8 * * ? *', Rate::hours(1));", "addCron('app:sync') needs either `cron`");
        $this->assertBrefPhpFails($start . "addCron('app:sync', cron: '0 24 * * ? *');", 'Invalid hours `24` in the cron expression');
    }

    public function test_queues()
    {
        $app = $this->symfony(<<<'PHP'
            class_alias(stdClass::class, Bref\Symfony\Messenger\Service\Sqs\SqsConsumer::class);
            $app = new Symfony(name: 'website', php: '8.5');
            $app->addQueue();
            $app->addQueue('emails', memory: 512, timeout: 60, maxInstances: 5, tmp: 1024);
            PHP);

        self::assertSame([
            ['name' => 'default'],
            ['name' => 'emails', 'memory' => 512, 'timeout' => 60, 'maxInstances' => 5, 'tmp' => 1024],
        ], $app['queues']);
    }

    public function test_queues_need_the_messenger_integration()
    {
        $this->assertBrefPhpFails("Cloud::team('acme');" . self::BRIDGE . <<<'PHP'
            (new Symfony(name: 'website', php: '8.5'))->addQueue();
            PHP, 'composer require bref/symfony-messenger');
    }

    public function test_a_database()
    {
        $app = $this->symfony(<<<'PHP'
            class_alias(stdClass::class, Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle::class);
            (new Symfony(name: 'website', php: '8.5'))->useDatabase('main');
            PHP);

        self::assertSame(['name' => 'main', 'migrate' => true], $app['database']);
    }

    public function test_the_migrations_need_doctrine()
    {
        $this->assertBrefPhpFails("Cloud::team('acme');" . self::BRIDGE . <<<'PHP'
            (new Symfony(name: 'website', php: '8.5'))->useDatabase('main');
            PHP, 'composer require symfony/orm-pack');

        $app = $this->symfony(<<<'PHP'
            (new Symfony(name: 'website', php: '8.5'))->useDatabase('main', migrate: false);
            PHP);
        self::assertSame(['name' => 'main', 'migrate' => false], $app['database']);
    }

    public function test_the_symfony_bridge_is_required()
    {
        $this->assertBrefPhpFails(<<<'PHP'
            Cloud::team('acme');
            new Symfony(name: 'website', php: '8.5');
            PHP, 'composer require bref/symfony-bridge');
    }

    public function test_the_kernel_must_extend_the_one_of_the_bridge()
    {
        $this->assertBrefPhpFails("Cloud::team('acme');" . self::BRIDGE . <<<'PHP'
            class_alias(ArrayObject::class, 'App\Kernel');
            new Symfony(name: 'website', php: '8.5');
            PHP, 'App\Kernel must extend Bref\SymfonyBridge\BrefKernel');
    }

    public function test_the_kernel_can_use_the_trait_of_the_bridge()
    {
        $app = $this->symfony(<<<'PHP'
            trait BrefKernelTrait {
                protected function prepareCacheDir(string $readOnlyDir, string $writeDir): void {}
            }
            class CustomKernel extends ArrayObject {
                use BrefKernelTrait;
            }
            class_alias(CustomKernel::class, 'App\Kernel');
            new Symfony(name: 'website', php: '8.5');
            PHP);

        self::assertSame('website', $app['name']);
    }

    private function symfony(string $code): array
    {
        return $this->app("Cloud::team('acme');\n" . self::BRIDGE . "\n" . $code);
    }
}
