<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class MariaDbTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('RUN_MARIADB_SP_TESTS') !== '1') {
            $this->markTestSkipped('Requiere RUN_MARIADB_SP_TESTS=1 y la base Docker aislada.');
        }

        $connection = DB::connection();
        $database = (string) $connection->getDatabaseName();
        $host = (string) config('database.connections.mysql.host');
        $port = (int) config('database.connections.mysql.port');

        if ($connection->getDriverName() !== 'mysql' || $database !== 'escall_sp_test' || $host !== '127.0.0.1' || $port !== 33077) {
            throw new \RuntimeException('Las pruebas MariaDB solo pueden borrar el esquema Docker escall_sp_test en 127.0.0.1:33077.');
        }

        Schema::dropAllTables();
        $this->createApplicationSchemaForTests();
    }
}
