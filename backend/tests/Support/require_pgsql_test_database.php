<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$fail = static function (string $reason): never {
    throw new RuntimeException(
        'PostgreSQL test safety guard refused to run: '.$reason
    );
};

$rawEnvironment = static function (string $name): ?string {
    $value = getenv($name);

    if ($value !== false) {
        return $value;
    }

    if (array_key_exists($name, $_ENV)) {
        return is_string($_ENV[$name]) ? $_ENV[$name] : null;
    }

    if (array_key_exists($name, $_SERVER)) {
        return is_string($_SERVER[$name]) ? $_SERVER[$name] : null;
    }

    return null;
};

// Raw environment checks happen before Laravel bootstrap or any database connection.
if ($rawEnvironment('DB_CONNECTION') !== 'pgsql') {
    $fail('DB_CONNECTION must be exactly pgsql.');
}

if ($rawEnvironment('DB_DATABASE') !== 'shawarma_test') {
    $fail('DB_DATABASE must be exactly shawarma_test.');
}

if ($rawEnvironment('DB_USERNAME') !== 'shawarma_test') {
    $fail('DB_USERNAME must be exactly shawarma_test.');
}

$rawDbUrl = $rawEnvironment('DB_URL');
if ($rawDbUrl !== null && trim($rawDbUrl) !== '') {
    $fail('DB_URL must be blank; the test suite may not use a URL connection.');
}

$requireVendorFile = dirname(__DIR__, 2).'/vendor/autoload.php';
$requireApplicationFile = dirname(__DIR__, 2).'/bootstrap/app.php';

if (! is_file($requireVendorFile)) {
    throw new RuntimeException(
        'PostgreSQL test safety guard: backend/vendor/autoload.php is missing. Run Composer install before testing.'
    );
}

$runPreflight = static function () use (
    $requireVendorFile,
    $requireApplicationFile,
    $fail
): void {
    require $requireVendorFile;

    if (! is_file($requireApplicationFile)) {
        throw new RuntimeException(
            'PostgreSQL test safety guard: backend/bootstrap/app.php is missing.'
        );
    }

    $app = require $requireApplicationFile;
    $app->make(Kernel::class)->bootstrap();

    if (env('DB_CONNECTION') !== 'pgsql') {
        $fail('DB_CONNECTION must be exactly pgsql.');
    }

    $dbUrl = env('DB_URL');
    if ($dbUrl !== null && trim((string) $dbUrl) !== '') {
        $fail('DB_URL must be blank; the test suite may not use a URL connection.');
    }

    if (env('DB_DATABASE') !== 'shawarma_test') {
        $fail('DB_DATABASE must be exactly shawarma_test.');
    }

    if (env('DB_USERNAME') !== 'shawarma_test') {
        $fail('DB_USERNAME must be exactly shawarma_test.');
    }

    if (config('database.default') !== 'pgsql') {
        $fail('Laravel resolved database.default is not pgsql.');
    }

    $pgsqlConfig = config('database.connections.pgsql');
    if (! is_array($pgsqlConfig) || ($pgsqlConfig['driver'] ?? null) !== 'pgsql') {
        $fail('Laravel resolved PostgreSQL connection configuration is invalid.');
    }

    if (($pgsqlConfig['database'] ?? null) !== 'shawarma_test') {
        $fail('Laravel resolved PostgreSQL database is not shawarma_test.');
    }

    if (($pgsqlConfig['username'] ?? null) !== 'shawarma_test') {
        $fail('Laravel resolved PostgreSQL username is not shawarma_test.');
    }

    if (array_key_exists('url', $pgsqlConfig)
        && $pgsqlConfig['url'] !== null
        && trim((string) $pgsqlConfig['url']) !== '') {
        $fail('Laravel resolved PostgreSQL connection url must be empty or null.');
    }

    if (($pgsqlConfig['timezone'] ?? null) !== 'UTC') {
        $fail('Laravel PostgreSQL connection timezone must resolve to UTC.');
    }

    try {
        $pdo = DB::connection('pgsql')->getPdo();

        $database = (string) $pdo->query('SELECT current_database()')
            ->fetchColumn();

        $currentUser = (string) $pdo->query('SELECT current_user')
            ->fetchColumn();

        $serverVersion = (int) $pdo->query(
            "SELECT current_setting('server_version_num')"
        )->fetchColumn();

        $sessionTimezone = (string) $pdo->query(
            "SELECT current_setting('TimeZone')"
        )->fetchColumn();
    } catch (Throwable $exception) {
        $fail(
            'could not establish the guarded PostgreSQL connection: '
            .$exception::class
        );
    }

    if ($database !== 'shawarma_test') {
        $fail('actual connected database is not shawarma_test.');
    }

    if ($currentUser !== 'shawarma_test') {
        $fail('actual PostgreSQL user is not shawarma_test.');
    }

    if (intdiv($serverVersion, 10000) !== 16) {
        $fail('PostgreSQL major version must be exactly 16.');
    }

    $normalizedTimezone = strtoupper(str_replace(' ', '', trim($sessionTimezone)));
    if (! in_array(
        $normalizedTimezone,
        [
            'UTC',
            'ETC/UTC',
            'Z',
            'GMT',
            'GMT0',
            'GREENWICH',
            'ETC/GMT',
            'ETC/GMT0',
            'ETC/GMT+0',
            'ETC/GMT-0',
        ],
        true
    )) {
        $fail('actual PostgreSQL session timezone must be UTC.');
    }
};

$restoreHandlersToOriginalState = static function (
    mixed $originalHandler,
    callable $currentHandler,
    callable $restoreHandler
): void {
    while (($handler = $currentHandler()) !== $originalHandler) {
        if ($handler === null) {
            return;
        }

        $restoreHandler();
    }
};

$captureCurrentHandler = static function (
    callable $setHandler,
    callable $restoreHandler,
): mixed {
    $sentinel = static function (...$arguments): void {};
    $currentHandler = $setHandler($sentinel);
    $restoreHandler();

    return $currentHandler;
};

$originalErrorHandler = $captureCurrentHandler(
    'set_error_handler',
    'restore_error_handler',
);
$originalExceptionHandler = $captureCurrentHandler(
    'set_exception_handler',
    'restore_exception_handler',
);

try {
    $runPreflight();
} finally {
    $restoreHandlersToOriginalState(
        $originalExceptionHandler,
        fn () => $captureCurrentHandler(
            'set_exception_handler',
            'restore_exception_handler',
        ),
        static fn () => restore_exception_handler(),
    );

    $restoreHandlersToOriginalState(
        $originalErrorHandler,
        fn () => $captureCurrentHandler(
            'set_error_handler',
            'restore_error_handler',
        ),
        static fn () => restore_error_handler(),
    );
}
