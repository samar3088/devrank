<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** The shared database server refuses connections when it is full (MySQL error 1040). */
class BusyDatabaseTest extends TestCase
{
    /** @var resource|null */
    private $door = null;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        DB::purge('busy');
        if ($this->door) {
            proc_terminate($this->door);
            proc_close($this->door);
        }
        parent::tearDown();
    }

    private function databaseThatRefuses(int $times): void
    {
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($free, false), ':'), 1);
        fclose($free);

        $this->door = proc_open([PHP_BINARY, base_path('tests/Support/busy-mysql.php'), $port, $times], [1 => ['pipe', 'w']], $pipes);
        $this->assertStringContainsString('ready', fgets($pipes[1]));

        config(['database.connections.busy' => ['host' => '127.0.0.1', 'port' => $port] + config('database.connections.mysql')]);
    }

    public function test_a_refused_connection_is_tried_again_up_to_three_times(): void
    {
        $this->databaseThatRefuses(3);

        $this->assertSame(1, DB::connection('busy')->selectOne('select 1 as one')->one);
        Sleep::assertSleptTimes(3);
    }

    public function test_it_gives_up_when_the_database_stays_full(): void
    {
        $this->databaseThatRefuses(99);

        // A page asks several times (session, then the error page): only the first may wait.
        foreach ([1, 2] as $ask) {
            try {
                DB::connection('busy')->select('select 1');
                $this->fail('A database that stays full should have been reported.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('Too many connections', $e->getMessage());
            }
        }
        Sleep::assertSleptTimes(3);
    }

    public function test_another_connection_problem_is_reported_at_once(): void
    {
        config(['database.connections.busy' => ['password' => 'not-the-password'] + config('database.connections.mysql')]);

        try {
            DB::connection('busy')->select('select 1');
            $this->fail('A wrong password should have been reported.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Access denied', $e->getMessage());
        }
        Sleep::assertNeverSlept();

        // It does not use up the waiting for a full database either.
        DB::purge('busy');
        $this->databaseThatRefuses(3);
        $this->assertSame(1, DB::connection('busy')->selectOne('select 1 as one')->one);
    }
}
