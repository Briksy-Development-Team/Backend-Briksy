<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * The full migration set does not run on SQLite. Run these tests with:
 * DB_CONNECTION=mysql DB_DATABASE=briksy_qatest_1 vendor/bin/phpunit
 * The database is rebuilt, so it must be a dedicated test database.
 */
trait UsesMysqlDatabase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        if (config('database.default') !== 'mysql' || !str_contains((string) config('database.connections.mysql.database'), 'test')) {
            $this->markTestSkipped('Needs a dedicated MySQL test database.');
        }
    }
}
