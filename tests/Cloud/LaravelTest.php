<?php declare(strict_types=1);

namespace Bref\Test\Cloud;

class LaravelTest extends BrefPhpTestCase
{
    public function test the default configuration()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5');
            PHP);

        self::assertSame([
            'name' => 'website',
            'type' => 'laravel',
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
                    '!.env',
                    '!.env.*',
                    '!database/*.sqlite',
                    '!node_modules/**',
                    '!public/build/**',
                    'public/build/manifest.json',
                    'public/build/fonts-manifest.json',
                    'public/build/assets',
                    'public/build/assets/fonts-*.css',
                    '!public/hot',
                    '!public/storage/**',
                    '!resources/assets/**',
                    '!resources/js/**',
                    '!resources/css/**',
                    '!resources/images/**',
                    '!storage/**',
                    'storage/oauth-private.key',
                    'storage/oauth-public.key',
                    '!tests/**',
                ],
            ],
            'variables' => [
                'APP_DEBUG' => '0',
                'LOG_CHANNEL' => 'stderr',
                'SESSION_DRIVER' => 'cookie',
                'FILESYSTEM_DISK' => 's3',
                'FILESYSTEM_CLOUD' => 's3',
                'FILESYSTEM_DRIVER' => 's3',
                'APP_ENV' => 'dev',
            ],
            'scheduler' => false,
            'healthChecks' => false,
            'assets' => [
                'path' => realpath($this->appDir . '/public'),
                'patterns' => ['**', '!*.php', '!**/*.php', '!.htaccess', '!**/.htaccess', '!.DS_Store', '!**/.DS_Store', '!hot', '!storage'],
            ],
            'routing' => [
                'robots.txt' => '/robots.txt',
            ],
        ], $app);
    }

    public function test the settings of the functions()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            new Laravel(
                name: 'website',
                php: '8.5',
                region: 'eu-west-3',
                scheduler: true,
                architecture: 'x86',
                web: ['memory' => 2048, 'timeout' => 10],
                artisan: ['timeout' => 900],
                permissions: [['Effect' => 'Allow', 'Action' => 'ses:SendEmail', 'Resource' => '*']],
                vpc: ['subnetIds' => ['subnet-1', 'subnet-2'], 'securityGroupIds' => ['sg-1']],
                octane: true,
                logRetentionDays: 365,
            );
            PHP);

        self::assertSame('eu-west-3', $app['region']);
        self::assertTrue($app['scheduler']);
        self::assertSame('x86', $app['architecture']);
        self::assertSame(['memory' => 2048, 'timeout' => 10], $app['web']);
        self::assertSame(['timeout' => 900], $app['artisan']);
        self::assertSame([['Effect' => 'Allow', 'Action' => 'ses:SendEmail', 'Resource' => '*']], $app['permissions']);
        self::assertSame(['subnetIds' => ['subnet-1', 'subnet-2'], 'securityGroupIds' => ['sg-1']], $app['vpc']);
        self::assertTrue($app['octane']);
        self::assertSame(365, $app['logRetentionDays']);
    }

    public function test the variables()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5', variables: [
                'APP_DEBUG' => '1',
                'QUEUE_CONNECTION' => 'sqs',
                'TABLE_NAME' => Cloud::ref('CacheTable'),
            ]);
            PHP, ['BREF_CLI_ENV' => 'staging']);

        self::assertSame('1', $app['variables']['APP_DEBUG']);
        self::assertSame('sqs', $app['variables']['QUEUE_CONNECTION']);
        self::assertSame(['Ref' => 'CacheTable'], $app['variables']['TABLE_NAME']);
        self::assertSame('staging', $app['variables']['APP_ENV']);
    }

    public function test APP_ENV can be overridden()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5', variables: ['APP_ENV' => 'production']);
            PHP, ['BREF_CLI_ENV' => 'prod']);

        self::assertSame('production', $app['variables']['APP_ENV']);
    }

    public function test the logs are formatted for CloudWatch when the Monolog bridge is installed()
    {
        $app = $this->app(<<<'PHP'
            class_alias(stdClass::class, Bref\Monolog\CloudWatchFormatter::class);
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5');
            PHP);

        self::assertSame('Bref\Monolog\CloudWatchFormatter', $app['variables']['LOG_STDERR_FORMATTER']);
    }

    public function test the health checks are enabled when the health check package is installed()
    {
        $app = $this->app(<<<'PHP'
            class_alias(stdClass::class, Bref\LaravelHealthCheck\BrefHealthCheckServiceProvider::class);
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5');
            PHP);

        self::assertTrue($app['healthChecks']);
    }

    public function test the patterns are added to the default ones()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5', patterns: ['!docs/**', 'storage/app/keys/**']);
            PHP);

        $patterns = $app['package']['patterns'];
        self::assertSame('**', $patterns[0]);
        self::assertSame(['!tests/**', '!docs/**', 'storage/app/keys/**'], array_slice($patterns, -3));
    }

    public function test the application can be in a subdirectory()
    {
        $this->createFile('backend/public/favicon.ico', '');

        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5', rootPath: 'backend');
            PHP);

        self::assertSame(realpath($this->appDir . '/backend'), $app['package']['path']);
        self::assertSame(realpath($this->appDir . '/backend/public'), $app['assets']['path']);
        self::assertSame(['favicon.ico' => '/favicon.ico'], $app['routing']);
    }

    public function test an empty root path is the current directory()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5', rootPath: '');
            PHP);

        self::assertSame(realpath($this->appDir), $app['package']['path']);
    }

    public function test the public files are served by the CDN()
    {
        $this->createFile('public/.htaccess', '');
        $this->createFile('public/.DS_Store', '');
        $this->createFile('public/.well-known/security.txt', '');
        $this->createFile('public/hot', 'http://localhost:5173');
        $this->createFile('public/favicon.ico', '');
        $this->createFile('public/build/manifest.json', '{}');
        $this->createFile('public/build/assets/app.js', '');
        // The link of `php artisan storage:link`
        $this->createFile('storage/app/public/avatar.png', '');
        symlink('../storage/app/public', $this->appDir . '/public/storage');

        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5');
            PHP);

        // PHP files, .htaccess, .DS_Store, the hot file of Vite and symlinks are not public files
        self::assertSame([
            '.well-known/*' => '/.well-known',
            'build/*' => '/build',
            'favicon.ico' => '/favicon.ico',
            'robots.txt' => '/robots.txt',
        ], $app['routing']);
        self::assertArrayNotHasKey('cdn', $app);
    }

    public function test the directory of the public files can be changed()
    {
        $this->createFile('web/style.css', '');

        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5', assets: 'web');
            PHP);

        self::assertSame(realpath($this->appDir . '/web'), $app['assets']['path']);
        self::assertSame(['style.css' => '/style.css'], $app['routing']);
    }

    public function test no assets are deployed when there are no public files()
    {
        unlink($this->appDir . '/public/robots.txt');

        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5');
            PHP);

        self::assertArrayNotHasKey('assets', $app);
        self::assertArrayNotHasKey('routing', $app);
    }

    public function test the directory of the public files must exist()
    {
        $this->assertBrefPhpFails(
            <<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5', assets: 'web');
            PHP,
            'The assets directory `web` does not exist in `.`',
        );
    }

    public function test without CDN()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            $app = new Laravel(name: 'website', php: '8.5', assets: 'missing');
            $app->cdn = false;
            PHP);

        self::assertFalse($app['cdn']);
        self::assertArrayNotHasKey('assets', $app);
        self::assertArrayNotHasKey('routing', $app);
    }

    public function test queues()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))
                ->addQueue()
                ->addQueue('emails', memory: 2048, timeout: 1800, maxInstances: 5, tries: 1, backoff: 30, tmp: 1024)
                ->addQueue('imports', backoff: [10, 60, 300])
                ->addQueue('orders.fifo', tries: 5);
            PHP);

        self::assertSame([
            ['name' => 'default'],
            ['name' => 'emails', 'memory' => 2048, 'timeout' => 1800, 'maxInstances' => 5, 'tries' => 1, 'backoff' => 30, 'tmp' => 1024],
            ['name' => 'imports', 'backoff' => [10, 60, 300]],
            ['name' => 'orders.fifo', 'tries' => 5],
        ], $app['queues']);
    }

    public function test database()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->useDatabase('main');
            PHP);

        self::assertSame(['name' => 'main', 'migrate' => true], $app['database']);
    }

    public function test database without migrations()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->useDatabase('main', migrate: false);
            PHP);

        self::assertSame(['name' => 'main', 'migrate' => false], $app['database']);
    }

    public function test an Aurora DSQL database per environment()
    {
        $app = $this->app(<<<'PHP'
            class_alias(stdClass::class, Bref\LaravelDsql\DsqlServiceProvider::class);
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->useDsqlDatabase();
            PHP);
        self::assertSame(['type' => 'dsql', 'migrate' => true], $app['database']);

        $app = $this->app(<<<'PHP'
            class_alias(stdClass::class, Bref\LaravelDsql\DsqlServiceProvider::class);
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->useDsqlDatabase(migrate: false, backupRetentionDays: 0);
            PHP);
        self::assertSame(['type' => 'dsql', 'migrate' => false, 'backupRetentionDays' => 0], $app['database']);
    }

    public function test an Aurora DSQL database requires the package()
    {
        $this->assertBrefPhpFails(
            <<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->useDsqlDatabase();
            PHP,
            'useDsqlDatabase() needs a Laravel package: composer require bref/laravel-dsql',
        );
    }

    public function test an application has one database()
    {
        foreach (["useDatabase('main')->useDsqlDatabase()", "useDsqlDatabase()->useDatabase('main')"] as $calls) {
            $this->assertBrefPhpFails(
                <<<PHP
                class_alias(stdClass::class, Bref\\LaravelDsql\\DsqlServiceProvider::class);
                Cloud::team('acme');
                (new Laravel(name: 'website', php: '8.5'))->$calls;
                PHP,
                'useDatabase() and useDsqlDatabase() cannot be used together: an application has one database',
            );
        }
    }

    public function test websockets()
    {
        $app = $this->app(<<<'PHP'
            class_alias(stdClass::class, Bref\LaravelWebsockets\Handler::class);
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->useWebsockets();
            PHP);

        // Sent even empty: Bref Cloud picks the store
        self::assertSame([], $app['websockets']);
    }

    public function test websockets with a store()
    {
        $app = $this->app(<<<'PHP'
            class_alias(stdClass::class, Bref\LaravelWebsockets\Handler::class);
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->useWebsockets('dynamodb');
            PHP);

        self::assertSame(['store' => 'dynamodb'], $app['websockets']);
    }

    public function test websockets require the package()
    {
        $this->assertBrefPhpFails(
            <<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->useWebsockets();
            PHP,
            'useWebsockets() needs a Laravel package: composer require bref/laravel-websockets',
        );
    }

    public function test a domain()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->domain('example.com');
            PHP);

        self::assertSame(['names' => ['example.com']], $app['domain']);
    }

    public function test several domains with a certificate()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->domain(
                ['example.com', 'www.example.com'],
                'arn:aws:acm:us-east-1:123456789012:certificate/abc',
            );
            PHP);

        self::assertSame([
            'names' => ['example.com', 'www.example.com'],
            'certificate' => 'arn:aws:acm:us-east-1:123456789012:certificate/abc',
        ], $app['domain']);
    }

    public function test permissions()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(
                name: 'website',
                php: '8.5',
                permissions: [['Effect' => 'Allow', 'Action' => 'sqs:*', 'Resource' => '*', 'Condition' => ['Bool' => ['aws:SecureTransport' => 'true']]]],
            ))
                ->allow('ses:SendEmail')
                ->allow(['dynamodb:GetItem', 'dynamodb:PutItem'], Cloud::getAtt('CacheTable', 'Arn'))
                ->deny('s3:DeleteObject', ['arn:aws:s3:::bucket/*']);
            PHP);

        self::assertSame([
            ['Effect' => 'Allow', 'Action' => 'sqs:*', 'Resource' => '*', 'Condition' => ['Bool' => ['aws:SecureTransport' => 'true']]],
            ['Effect' => 'Allow', 'Action' => 'ses:SendEmail', 'Resource' => '*'],
            ['Effect' => 'Allow', 'Action' => ['dynamodb:GetItem', 'dynamodb:PutItem'], 'Resource' => ['Fn::GetAtt' => ['CacheTable', 'Arn']]],
            ['Effect' => 'Deny', 'Action' => 's3:DeleteObject', 'Resource' => ['arn:aws:s3:::bucket/*']],
        ], $app['permissions']);
    }

    public function test security groups()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5', vpc: ['securityGroupIds' => ['sg-1']]))
                ->addSecurityGroup('sg-2', Cloud::ref('CacheSecurityGroup'))
                ->addSecurityGroup('sg-3');
            PHP);

        self::assertSame(['securityGroupIds' => ['sg-1']], $app['vpc']);
        self::assertSame(['sg-2', ['Ref' => 'CacheSecurityGroup'], 'sg-3'], $app['securityGroups']);
    }

    public function test commands before deploying()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))
                ->beforeDeploy('cache:clear', 'search:sync')
                ->beforeDeploy('db:seed --force');
            PHP);

        self::assertSame(['cache:clear', 'search:sync', 'db:seed --force'], $app['beforeDeploy']);
    }

    public function test CloudFormation files()
    {
        $this->createFile('backend/public/robots.txt', '');
        $this->createFile('backend/cloudformation.yml', "Resources:\n  CacheTable:\n    Type: AWS::DynamoDB::Table\n");
        $this->createFile('shared.json', '{"Resources": {}}');
        $absolutePath = var_export($this->appDir . '/shared.json', true);

        $app = $this->app(<<<PHP
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5', rootPath: 'backend'))
                ->addCloudFormation('cloudformation.yml')
                ->addCloudFormation($absolutePath);
            PHP);

        // Relative paths are relative to the root path, Bref Cloud parses the content
        self::assertSame([
            ['file' => 'cloudformation.yml', 'content' => "Resources:\n  CacheTable:\n    Type: AWS::DynamoDB::Table\n"],
            ['file' => $this->appDir . '/shared.json', 'content' => '{"Resources": {}}'],
        ], $app['cloudFormation']);
    }

    public function test CloudFormation files must exist()
    {
        $this->assertBrefPhpFails(
            <<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'website', php: '8.5'))->addCloudFormation('cloudformation.yml');
            PHP,
            'The CloudFormation file `./cloudformation.yml` does not exist',
        );
    }

    public function test reused resources()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'my-app', php: '8.5'))
                ->reuseResources(['Cdn' => 'websiteCDN060D946D'])
                ->reuseResources(['Storage' => 'storageBucketFBC61555']);
            PHP);

        self::assertSame(['Cdn' => 'websiteCDN060D946D', 'Storage' => 'storageBucketFBC61555'], $app['reuseResources']);
    }

    public function test functions()
    {
        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'my-app', php: '8.5'))
                ->addFunction('inbound-mail', 'App\\InboundMail')
                ->addFunction('imports', 'App\\Import', memory: 2048, timeout: 60, tmp: 4096, maxInstances: 5, sqs: 'arn:aws:sqs:eu-west-3:123456789012:imports')
                ->addFunction('events', 'App\\Events', sns: Cloud::ref('Topic'), eventBridge: ['source' => ['aws.s3']]);
            PHP);

        self::assertSame([
            ['name' => 'inbound-mail', 'handler' => 'App\\InboundMail'],
            ['name' => 'imports', 'handler' => 'App\\Import', 'memory' => 2048, 'timeout' => 60, 'tmp' => 4096, 'maxInstances' => 5, 'sqs' => 'arn:aws:sqs:eu-west-3:123456789012:imports'],
            ['name' => 'events', 'handler' => 'App\\Events', 'sns' => ['Ref' => 'Topic'], 'eventBridge' => ['source' => ['aws.s3']]],
        ], $app['functions']);
    }

    public function test a Dockerfile()
    {
        $this->createFile('Dockerfile', 'FROM bref/php-85:4');

        $config = $this->brefPhp(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'my-app', php: '8.5'))->useDockerfile();
            PHP);

        $app = $config['apps'][0];
        $root = realpath($this->appDir);
        self::assertSame(['path' => $root, 'dockerfile' => "$root/Dockerfile"], $app['image']);
        self::assertArrayNotHasKey('package', $app);
        // The assets are still served by the CDN
        self::assertSame(["$root/public"], array_column($config['packages'], 'path'));
        self::assertArrayHasKey('assets', $app);
    }

    public function test a Dockerfile in another directory()
    {
        $this->createFile('docker/lambda.Dockerfile', 'FROM bref/php-85:4');

        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'my-app', php: '8.5'))->useDockerfile('docker/lambda.Dockerfile');
            PHP);

        $root = realpath($this->appDir);
        self::assertSame(['path' => $root, 'dockerfile' => "$root/docker/lambda.Dockerfile"], $app['image']);
    }

    public function test a Dockerfile with build options()
    {
        $this->createFile('Dockerfile', 'FROM bref/php-85:4');

        $app = $this->app(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'my-app', php: '8.5'))->useDockerfile(options: ['--target=prod', '--secret=id=composer,src=auth.json']);
            PHP);

        self::assertSame(['--target=prod', '--secret=id=composer,src=auth.json'], $app['image']['options']);
    }

    public function test the Dockerfile must exist()
    {
        $this->assertBrefPhpFails(<<<'PHP'
            Cloud::team('acme');
            (new Laravel(name: 'my-app', php: '8.5'))->useDockerfile();
            PHP, 'The Dockerfile `Dockerfile` does not exist');
    }
}
