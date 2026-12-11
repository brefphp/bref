<?php declare(strict_types=1);

namespace Bref\FunctionRuntime;

use Bref\Bref;
use Bref\Event\Http\HttpHandler;
use Bref\Event\Http\Psr15Handler;
use Bref\LazySecretsLoader;
use Bref\Runtime\ColdStartTracker;
use Bref\Runtime\LambdaRuntime;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * @internal
 */
class Main
{
    public static function run(): void
    {
        ColdStartTracker::init();

        // OPcache doesn't cache files modified less than 2 seconds before the request started, and with BREF_LOOP_MAX
        // the request starts with the process: files written later (e.g. compiled views) would never be cached
        if (getenv('BREF_LOOP_MAX') > 1 && get_cfg_var('opcache.file_update_protection') === false) {
            ini_set('opcache.file_update_protection', '0');
        }

        LazySecretsLoader::loadSecretEnvironmentVariables();

        Bref::events()->beforeStartup();

        $lambdaRuntime = LambdaRuntime::fromEnvironmentVariable('function');

        $container = Bref::getContainer();

        try {
            $handler = $container->get(getenv('_HANDLER'));
        } catch (Throwable $e) {
            $lambdaRuntime->failInitialization($e, 'Runtime.NoSuchHandler');
        }

        Bref::events()->afterStartup();

        // In the first process of the Lambda instance only: with BREF_LOOP_MAX, the next processes start
        // between invocations, outside of the init phase
        $warmUpUri = getenv('BREF_WARMUP_URI');
        if ($warmUpUri && ColdStartTracker::currentInvocationIsColdStart()) {
            $httpHandler = $handler instanceof RequestHandlerInterface ? new Psr15Handler($handler) : $handler;
            if ($httpHandler instanceof HttpHandler) {
                $httpHandler->warmUp($warmUpUri);
            }
        }

        ColdStartTracker::coldStartFinished();

        $loopMax = getenv('BREF_LOOP_MAX') ?: 1;
        $loops = 0;
        while (true) {
            if (++$loops > $loopMax) {
                exit(0);
            }
            $success = $lambdaRuntime->processNextEvent($handler);
            // In case the execution failed, we force starting a new process regardless of BREF_LOOP_MAX
            // Why: an exception could have left the application in a non-clean state, this is preventive
            if (! $success) {
                exit(0);
            }
        }
    }
}
