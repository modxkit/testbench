<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Isolation\Sample;

use ModxKit\Testbench\Environment\DatabaseConfig;
use PDO;

/**
 * The isolation's own connection to the test database, apart from the core's: session settings a
 * test changes do not affect the restore.
 *
 * Not `final`: the suite replaces it to stage failures a real server cannot be asked for.
 *
 * @internal
 */
class Connection
{
    /**
     * Somebody else's unclosed transaction ends the restore with a refusal instead of hanging the
     * run: the default of `lock_wait_timeout` is a year.
     */
    private const LOCK_WAIT_SECONDS = 30;

    private readonly PDO $pdo;

    public function __construct(DatabaseConfig $database)
    {
        $this->pdo = new PDO($database->dsn(), $database->user, $database->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        // No strict checks: the rows of the sample go back as they are, zero dates and a zero id
        // included.
        $this->pdo->exec(sprintf(
            "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', SESSION time_zone = '+00:00', SESSION foreign_key_checks = 0,"
            . ' SESSION lock_wait_timeout = %1$d, SESSION innodb_lock_wait_timeout = %1$d',
            self::LOCK_WAIT_SECONDS
        ));
    }

    /**
     * One statement per call: `PDO::exec()` does not report the failure of the second and the
     * following statements of a batch.
     */
    public function exec(string $sql): int
    {
        return (int) $this->pdo->exec($sql);
    }

    /** @return list<list<string|null>> */
    public function rows(string $sql): array
    {
        $statement = $this->pdo->query($sql);
        $rows = [];

        foreach ($statement === false ? [] : $statement->fetchAll(PDO::FETCH_NUM) as $row) {
            $rows[] = array_map(
                static fn (mixed $value): ?string => is_scalar($value) ? (string) $value : null,
                array_values((array) $row)
            );
        }

        return $rows;
    }

    public function value(string $sql): ?string
    {
        return $this->rows($sql)[0][0] ?? null;
    }

    public function text(string $value): string
    {
        return (string) $this->pdo->quote($value);
    }

    public static function name(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}
