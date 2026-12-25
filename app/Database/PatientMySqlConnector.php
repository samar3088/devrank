<?php

namespace App\Database;

use Illuminate\Database\Connectors\MySqlConnector;
use PDOException;

/**
 * The live database server is shared with other sites and is sometimes full for a
 * moment (MySQL error 1040). Wait briefly and try again, at most one second a page.
 */
class PatientMySqlConnector extends MySqlConnector
{
    /** True until a connection works again: a page connects several times, and only the first may wait. */
    private bool $full = false;

    protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
    {
        $pdo = retry(
            $this->full ? [] : [100, 300, 600],
            fn () => parent::createPdoConnection($dsn, $username, $password, $options),
            when: fn ($e) => $this->full = $e instanceof PDOException && $e->getCode() === 1040,
        );
        $this->full = false;

        return $pdo;
    }
}
