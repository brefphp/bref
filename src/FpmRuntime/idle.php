<?php declare(strict_types=1);

use Tideways\Profiler;

// Requested by FpmHandler::waitUntilIdle(): PHP-FPM can only run it once its worker has finished the previous script.

// It is not a request of the application: APM extensions must not report it (it would double the number of requests)
if (class_exists(Profiler::class, false)) {
    Profiler::ignoreTransaction();
}
if (function_exists('newrelic_ignore_transaction')) {
    newrelic_ignore_transaction();
}
