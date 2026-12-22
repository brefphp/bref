<?php declare(strict_types=1);

namespace Bref\Test\Cloud;

use Bref\Cloud;

class CloudTest extends BrefPhpTestCase
{
    public function test the configuration of the team and its apps()
    {
        $config = $this->brefPhp(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5');
            new Laravel(name: 'admin', php: '8.4');
            PHP);

        self::assertSame(['team', 'environment', 'packages', 'apps'], array_keys($config));
        self::assertSame('acme', $config['team']);
        self::assertSame('dev', $config['environment']);
        self::assertSame(['website', 'admin'], array_column($config['apps'], 'name'));
    }

    public function test the team is required()
    {
        $this->assertBrefPhpFails(
            "new Laravel(name: 'website', php: '8.5');",
            'A Bref Cloud team must be set first: call `Bref\Cloud::team(...)`',
        );
    }

    public function test only the error is printed when bref php fails()
    {
        // Before and after the configuration is valid
        foreach (['Cloud::environment();', "Cloud::team('acme');"] as $start) {
            $output = $this->assertBrefPhpFails(
                "$start throw new \\RuntimeException('Deploy with --env=prod');",
                'Deploy with --env=prod',
            );

            self::assertStringNotContainsString('A Bref Cloud team must be set first', $output);
            self::assertStringNotContainsString('"team"', $output);
        }
    }

    public function test the team of the CLI takes precedence()
    {
        $config = $this->brefPhp("Cloud::team('acme');", ['BREF_CLI_TEAM' => 'other-team']);

        self::assertSame('other-team', $config['team']);
    }

    public function test the environment is set by the CLI()
    {
        $config = $this->brefPhp(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5');
            PHP, ['BREF_CLI_ENV' => 'production']);

        self::assertSame('production', $config['environment']);
        self::assertSame('production', $config['apps'][0]['variables']['APP_ENV']);
    }

    public function test the default environment is used without the env option of the CLI()
    {
        $code = <<<'PHP'
            Cloud::team('acme');
            Cloud::defaultEnvironment('staging');
            new Laravel(name: 'website', php: '8.5');
            PHP;

        $config = $this->brefPhp($code, ['BREF_CLI_ENV' => false]);
        self::assertSame('staging', $config['environment']);
        self::assertSame('staging', $config['apps'][0]['variables']['APP_ENV']);

        self::assertSame('prod', $this->brefPhp($code, ['BREF_CLI_ENV' => 'prod'])['environment']);
    }

    public function test the environment is dev by default()
    {
        foreach ([false, ''] as $environment) {
            $config = $this->brefPhp("Cloud::team('acme'); new Laravel(name: 'website', php: '8.5');", ['BREF_CLI_ENV' => $environment]);

            self::assertSame('dev', $config['environment']);
        }
    }

    public function test the default environment must be set before it is used()
    {
        // With the env option too: the same file must work without it
        foreach ([false, 'prod'] as $environment) {
            $this->assertBrefPhpFails(
                "Cloud::team('acme'); new Laravel(name: 'website', php: '8.5'); Cloud::defaultEnvironment('staging');",
                'The default environment must be set first',
                ['BREF_CLI_ENV' => $environment],
            );
        }
    }

    public function test each package has a unique reference()
    {
        $config = $this->brefPhp(<<<'PHP'
            Cloud::team('acme');
            new Laravel(name: 'website', php: '8.5');
            PHP);

        $app = $config['apps'][0];
        self::assertMatchesRegularExpression('/^\$\{packages:a[0-9a-f]{8}\}$/', $app['package']);
        self::assertMatchesRegularExpression('/^\$\{packages:a[0-9a-f]{8}\}$/', $app['assets']);
        self::assertNotSame($app['package'], $app['assets']);
        self::assertCount(2, $config['packages']);
        self::assertSame(realpath($this->appDir), $config['packages'][substr($app['package'], 11, -1)]['path']);
        self::assertSame(realpath($this->appDir . '/public'), $config['packages'][substr($app['assets'], 11, -1)]['path']);
    }

    public function test an app is added only once()
    {
        $config = $this->brefPhp(<<<'PHP'
            Cloud::team('acme');
            $app = new Laravel(name: 'website', php: '8.5');
            Cloud::app($app);
            PHP);

        self::assertCount(1, $config['apps']);
    }

    public function test CloudFormation references()
    {
        self::assertSame(['Ref' => 'CacheTable'], Cloud::ref('CacheTable'));
        self::assertSame(['Fn::GetAtt' => ['CacheTable', 'Arn']], Cloud::getAtt('CacheTable', 'Arn'));
        self::assertSame(['Fn::Sub' => 'arn:aws:s3:::${Bucket}/*'], Cloud::sub('arn:aws:s3:::${Bucket}/*'));
        self::assertSame(
            ['Fn::Sub' => ['arn:aws:s3:::${Bucket}/${Prefix}/*', ['Prefix' => 'uploads']]],
            Cloud::sub('arn:aws:s3:::${Bucket}/${Prefix}/*', ['Prefix' => 'uploads']),
        );
    }
}
