<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;

trait CreatesApplication
{
    public function createApplication()
    {
        $mysqlTesting = getenv('PLANIFY_TEST_MYSQL') === '1';

        if ($mysqlTesting) {
            // RefreshDatabase may erase this schema, so MySQL is restricted to an explicitly selected local test database.
            $database = getenv('DB_DATABASE') ?: '';
            $host = getenv('DB_HOST') ?: '';
            $connection = getenv('DB_CONNECTION') ?: '';

            if ($connection !== 'mysql'
                || $host !== '127.0.0.1'
                || ! preg_match('/\Aplanify_test_[a-f0-9]{16}\z/', $database)
                || getenv('DB_URL')) {
                throw new \RuntimeException('MySQL tests require an isolated planify_test_<16 hex digits> database on 127.0.0.1 without DB_URL.');
            }
        } else {
            putenv('DB_CONNECTION=sqlite');
            putenv('DB_DATABASE=:memory:');
            putenv('DB_FOREIGN_KEYS=false');
            $_ENV['DB_CONNECTION'] = 'sqlite';
            $_ENV['DB_DATABASE'] = ':memory:';
            $_SERVER['DB_CONNECTION'] = 'sqlite';
            $_SERVER['DB_DATABASE'] = ':memory:';
        }

        fwrite(STDERR, "CREATES_APP: about to require app.php\n");
        $app = require __DIR__.'/../bootstrap/app.php';

        fwrite(STDERR, "CREATES_APP: about to bootstrap Kernel\n");
        $app->make(Kernel::class)->bootstrap();
        fwrite(STDERR, "CREATES_APP: kernel bootstrap complete\n");

        if ($mysqlTesting) {
            $mysql = $app['config']['database.connections.mysql'];
            if (! $app->environment('testing')
                || $app['config']['database.default'] !== 'mysql'
                || $mysql['host'] !== $host
                || $mysql['database'] !== $database
                || ($mysql['unix_socket'] ?? '') !== (getenv('DB_SOCKET') ?: '')
                || ! empty($mysql['prefix'])
                || ! empty($mysql['url'])) {
                throw new \RuntimeException('MySQL test configuration did not resolve to the isolated test database.');
            }
        }

        return $app;
    }
}
