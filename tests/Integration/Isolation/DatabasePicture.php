<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation;

use ModxKit\Testbench\Environment\DatabaseConfig;
use PDO;

/**
 * The definitions and all the rows of a database, read without any help from the mechanism under
 * test.
 */
final class DatabasePicture
{
    /** @return array<string, string> per table or view; triggers under their own names */
    public static function of(DatabaseConfig $database): array
    {
        $pdo = new PDO($database->dsn(), $database->user, $database->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $picture = [];

        foreach (self::rows($pdo, 'SHOW TABLES') as [$name]) {
            self::assertString($name);
            $quoted = '`' . $name . '`';
            $rows = array_map(serialize(...), self::rows($pdo, "SELECT * FROM {$quoted}"));
            sort($rows);
            $picture[$name] = serialize(self::rows($pdo, "SHOW CREATE TABLE {$quoted}")) . "\n" . implode("\n", $rows);
        }

        foreach (self::rows($pdo, 'SHOW TRIGGERS') as $trigger) {
            self::assertString($trigger[0]);
            $picture['trigger ' . $trigger[0]] = serialize($trigger);
        }

        ksort($picture);

        return $picture;
    }

    /** @return list<list<mixed>> */
    private static function rows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);

        return $statement === false ? [] : array_map(
            static fn (mixed $row): array => array_values((array) $row),
            array_values($statement->fetchAll(PDO::FETCH_NUM))
        );
    }

    /** @phpstan-assert string $name */
    private static function assertString(mixed $name): void
    {
        \PHPUnit\Framework\Assert::assertIsString($name);
    }
}
