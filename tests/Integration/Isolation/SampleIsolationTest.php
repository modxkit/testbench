<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation;

use Closure;
use LogicException;
use MODX\Revolution\modSystemSetting;
use MODX\Revolution\modX;
use ModxKit\Testbench\Database\Dumper;
use ModxKit\Testbench\Database\SnapshotManager;
use ModxKit\Testbench\Environment\DatabaseConfig;
use ModxKit\Testbench\Environment\TestbenchKernel;
use ModxKit\Testbench\Exception\SnapshotFailedException;
use ModxKit\Testbench\Isolation\IsolationStrategy;
use ModxKit\Testbench\Isolation\Sample\Connection;
use ModxKit\Testbench\Isolation\Sample\DatabaseSample;
use ModxKit\Testbench\Isolation\Sample\MarkReader;
use ModxKit\Testbench\Isolation\Sample\SampleToken;
use ModxKit\Testbench\Isolation\SampleIsolation;
use ModxKit\Testbench\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * The database between tests: dirt of any kind is gone, and ordinary row changes do without a full
 * restore.
 *
 * Every test dirties the database, calls `end()` itself and compares the result with a picture taken
 * before the dirt. Building a sample takes about two seconds, so the tests that do not close it share
 * one; the class itself has no isolation of its own and brings the baseline back at the very end.
 *
 * On MariaDB the mechanism gives way to the full restore. There every test checks that it did, and
 * that the database is clean all the same.
 */
#[Group('integration')]
final class SampleIsolationTest extends TestCase
{
    private static ?SampleIsolation $common = null;

    /** @var array<string, string> */
    private array $clean = [];

    /** @var list<string> */
    private array $reported = [];

    /** @var list<SampleIsolation> */
    private array $opened = [];

    /** @return iterable<string, array{list<string>}> */
    public static function rowChanges(): iterable
    {
        yield 'a row of the sample is changed' => [["UPDATE {settings} SET `value` = 'dirty' LIMIT 1"]];
        yield 'a row is added' => [["INSERT INTO {settings} (`key`, `value`) VALUES ('isolation.dirty', '1')"]];
        yield 'rows in an empty table of the package, AUTO_INCREMENT moves' => [["INSERT INTO {items} (`name`) VALUES ('a'), ('b')"]];
        yield 'added and deleted: only AUTO_INCREMENT has moved' => [["INSERT INTO {items} (`name`) VALUES ('a')", 'DELETE FROM {items}']];
        yield 'rows of the sample are deleted' => [['DELETE FROM {settings}']];
        yield 'a rolled back write moves AUTO_INCREMENT' => [['START TRANSACTION', "INSERT INTO {items} (`name`) VALUES ('a')", 'ROLLBACK']];
        yield 'a generated column and an expression default' => [["UPDATE {stamped} SET `made` = '2020-01-01 00:00:00', `n` = 5"]];
    }

    /** @param list<string> $sql */
    #[DataProvider('rowChanges')]
    public function testRowChangesAreUndoneWithoutAFullRestore(array $sql): void
    {
        $isolation = $this->started();
        $before = $isolation->fullRestores();
        $this->dirty($this->modx->exec(...), $sql);

        $isolation->end($this->modx);

        $this->assertClean($isolation);
        self::assertSame($before, $isolation->fullRestores());
    }

    public function testRowsWrittenByAnotherConnectionAreUndone(): void
    {
        $isolation = $this->started();
        $before = $isolation->fullRestores();
        $this->dirty($this->connect()->exec(...), ["UPDATE {settings} SET `value` = 'dirty'", "INSERT INTO {items} (`name`) VALUES ('a')"]);

        $isolation->end($this->modx);

        $this->assertClean($isolation);
        self::assertSame($before, $isolation->fullRestores());
    }

    public function testRowsWrittenByAChildProcessAreUndone(): void
    {
        $isolation = $this->started();
        $before = $isolation->fullRestores();
        $database = $this->database();
        $code = '[, $dsn, $user, $password, $sql] = $argv; exit((new PDO($dsn, $user, $password))->exec($sql) === false ? 1 : 0);';
        $sql = $this->sql("UPDATE {settings} SET `value` = 'dirty'");
        (new Process([PHP_BINARY, '-r', $code, '--', $database->dsn(), $database->user, $database->password, $sql]))->mustRun();
        self::assertNotSame($this->clean, DatabasePicture::of($database));

        $isolation->end($this->modx);

        $this->assertClean($isolation);
        self::assertSame($before, $isolation->fullRestores());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function addedObjects(): iterable
    {
        yield 'a table' => [['CREATE TABLE `isolation_extra` (`id` INT PRIMARY KEY)', 'INSERT INTO `isolation_extra` VALUES (1)']];
        yield 'a table with a foreign key to a table of the sample' => [[
            'CREATE TABLE `isolation_extra` (`id` INT UNSIGNED PRIMARY KEY, FOREIGN KEY (`id`) REFERENCES {items} (`id`) ON DELETE CASCADE)',
        ]];
        yield 'a view' => [['CREATE VIEW `isolation_view` AS SELECT * FROM {settings}']];
        yield 'a trigger that would spoil the rows being brought back' => [[
            "CREATE TRIGGER `isolation_trigger` BEFORE INSERT ON {settings} FOR EACH ROW SET NEW.`value` = 'dirty'",
            'DELETE FROM {settings}',
        ]];
    }

    /** @param list<string> $sql */
    #[DataProvider('addedObjects')]
    public function testAddedObjectsAreRemovedWithoutAFullRestore(array $sql): void
    {
        $isolation = $this->started();
        $before = $isolation->fullRestores();
        $this->dirty($this->modx->exec(...), $sql);

        $isolation->end($this->modx);

        $this->assertClean($isolation);
        self::assertSame($before, $isolation->fullRestores());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function structureChanges(): iterable
    {
        yield 'ALTER' => [['ALTER TABLE {items} RENAME COLUMN `quantity` TO `quantity_gone`']];
        yield 'ALTER of AUTO_INCREMENT alone' => [['ALTER TABLE {items} AUTO_INCREMENT = 500']];
        yield 'DROP' => [['DROP TABLE {items}']];
        yield 'recreated with other columns' => [['DROP TABLE {items}', 'CREATE TABLE {items} (`id` INT PRIMARY KEY)']];
        // TRUNCATE changes neither the creation time nor the write counter.
        yield 'TRUNCATE of a table without AUTO_INCREMENT' => [['TRUNCATE TABLE {settings}']];
        // Renaming resets the write counter, and it runs up from zero.
        yield 'renamed there and back' => [[
            'RENAME TABLE {settings} TO `isolation_moved`',
            'DELETE FROM `isolation_moved`',
            'RENAME TABLE `isolation_moved` TO {settings}',
        ]];
    }

    /** @param list<string> $sql */
    #[DataProvider('structureChanges')]
    public function testStructureChangesCauseAFullRestore(array $sql): void
    {
        $isolation = $this->started();
        $expected = $isolation->fullRestores() + ($this->countersWork() ? 1 : 0);
        $this->dirty($this->modx->exec(...), $sql);

        $isolation->end($this->modx);

        $this->assertClean($isolation);
        self::assertSame($expected, $isolation->fullRestores());

        // The mark is taken anew: the next row change does without a full restore again.
        $isolation->begin($this->modx);
        $this->dirty($this->modx->exec(...), ["UPDATE {settings} SET `value` = 'dirty'"]);
        $isolation->end($this->modx);

        $this->assertClean($isolation);
        self::assertSame($expected, $isolation->fullRestores());
    }

    /**
     * The creation time is kept to the second: neither bringing `AUTO_INCREMENT` back (an `ALTER` too)
     * nor a full restore may hide an `ALTER` of the next test within that same second.
     */
    public function testStructureChangeRightAfterARestoreIsNoticed(): void
    {
        $isolation = $this->started();

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $this->dirty($this->modx->exec(...), ["INSERT INTO {items} (`name`) VALUES ('a')"]);
            $isolation->end($this->modx);

            foreach (['after rows were brought back', 'after a full restore'] as $moment) {
                $isolation->begin($this->modx);
                $this->registerTables();
                $this->dirty($this->modx->exec(...), ['ALTER TABLE {items} RENAME COLUMN `quantity` TO `quantity_gone`'], false);
                $isolation->end($this->modx);
                $this->registerTables();

                self::assertNotFalse($this->modx->query($this->sql('SELECT `quantity` FROM {items}')), $moment);
            }

            $isolation->end($this->modx);
            $isolation->begin($this->modx);
            $this->registerTables();
        }

        $isolation->end($this->modx);
        $this->assertClean($isolation);
    }

    /** Renaming resets the counter, and it can run up to exactly the same number. */
    public function testCounterThatRanUpToTheSameNumberIsNotTakenForUntouched(): void
    {
        $isolation = $this->started();

        if (!$this->countersWork()) {
            return;
        }

        $counted = $this->writesOf($this->table(modSystemSetting::class));
        $this->dirty($this->modx->exec(...), [
            'RENAME TABLE {settings} TO `isolation_moved`',
            'RENAME TABLE `isolation_moved` TO {settings}',
            "UPDATE {settings} SET `value` = 'dirty'",
        ]);
        self::assertSame($counted, $this->writesOf($this->table(modSystemSetting::class)), 'The numbers did not coincide, there is nothing to check.');

        $isolation->end($this->modx);

        $this->assertClean($isolation);
    }

    public function testOpenTransactionIsRolledBackAndReported(): void
    {
        $isolation = $this->started();
        $this->modx->pdo?->beginTransaction();
        $this->dirty($this->modx->exec(...), ["UPDATE {settings} SET `value` = 'dirty'", "INSERT INTO {items} (`name`) VALUES ('a')"], false);

        try {
            $isolation->end($this->modx);
            self::fail('An unclosed transaction must end in a refusal.');
        } catch (SnapshotFailedException $e) {
            self::assertStringContainsString('unclosed transaction', $e->getMessage());
        }

        self::assertFalse($this->modx->pdo?->inTransaction());
        $this->assertClean($isolation);
    }

    public function testCoreFileCacheIsPurged(): void
    {
        $isolation = $this->started();
        $file = $this->modx->getCachePath() . 'isolation/dirty.cache.php';
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }
        file_put_contents($file, 'dirty');

        $isolation->end($this->modx);

        self::assertFileDoesNotExist($file);
    }

    /** A foreign write between reading the counters and the end of the restore must not get into the mark. */
    public function testWriteDuringTheRestoreIsNotTakenForClean(): void
    {
        $intruder = $this->connect();
        $write = $this->sql("INSERT INTO {settings} (`key`, `value`) VALUES ('isolation.intruder', '1')");
        $isolation = $this->started(connect: static fn (DatabaseConfig $database): Connection => new class ($database, static fn (): int|false => $intruder->exec($write)) extends Connection {
            /** @param Closure(): mixed $intrude */
            public function __construct(DatabaseConfig $database, private ?Closure $intrude)
            {
                parent::__construct($database);
            }

            public function exec(string $sql): int
            {
                $result = parent::exec($sql);

                if ($this->intrude instanceof Closure && str_starts_with($sql, 'ALTER TABLE')) {
                    [$intrude, $this->intrude] = [$this->intrude, null];
                    $intrude();
                }

                return $result;
            }
        });
        $expected = $isolation->fullRestores() + ($this->countersWork() ? 1 : 0);
        $this->dirty($this->modx->exec(...), ["INSERT INTO {items} (`name`) VALUES ('a')"]);

        $isolation->end($this->modx);

        $this->assertClean($isolation);
        self::assertSame($expected, $isolation->fullRestores());
    }

    public function testLeftoversOfAnInterruptedRunAreRemovedAtTheStart(): void
    {
        $this->started();
        $this->dirty($this->modx->exec(...), ["UPDATE {settings} SET `value` = 'dirty'", 'CREATE TABLE `isolation_extra` (`id` INT)']);

        if ($this->countersWork()) {
            self::assertNotFalse($this->connect()->exec($this->sql("UPDATE `{$this->copy()}`.{settings} SET `value` = 'dirty'")));
        }

        $next = $this->isolationOfItsOwn();
        $next->begin($this->modx);

        if ($this->countersWork()) {
            $this->assertClean($next);
        }

        $this->modx->exec($this->sql('DELETE FROM {settings}'));
        $next->end($this->modx);
        $this->assertClean($next);
    }

    public function testCloseLeavesTheBaselineAndNothingElse(): void
    {
        $isolation = $this->started();
        self::assertTrue($this->token()->isRaised());
        $isolation->end($this->modx);

        self::assertTrue($isolation->close());

        $this->assertBaseline();
        self::assertNotContains($this->copy(), $this->databases());
        self::assertFalse($this->token()->isRaised());
    }

    /** What the next run finds: the token tells it to bring the baseline back before the core is booted. */
    public function testCloseOfADirtyDatabaseLeavesTheTokenRaised(): void
    {
        $isolation = $this->started();
        $isolation->end($this->modx);

        // The full restore has no marks to compare with: there the token covers the test alone.
        if (!$this->countersWork()) {
            self::assertFalse($this->token()->isRaised());

            return;
        }

        // Outside of a test: `setUpBeforeClass()`, `tearDownAfterClass()`, a child process.
        $this->dirty($this->connect()->exec(...), ["UPDATE {settings} SET `value` = 'dirty'"]);

        self::assertFalse($isolation->close());

        self::assertTrue($this->token()->isRaised());
        self::assertNotContains($this->copy(), $this->databases());
    }

    public function testCloseInTheMiddleOfATestLeavesTheTokenRaised(): void
    {
        $isolation = $this->started();

        self::assertFalse($isolation->close());
        self::assertTrue($this->token()->isRaised());
    }

    public function testStandingDownBringsTheBaselineBackEvenFromADirtyDatabase(): void
    {
        $isolation = $this->started();

        // The full restore leaves the baseline after every test, there is nobody to stand down.
        if (!$this->countersWork()) {
            $isolation->end($this->modx);
            $this->assertBaseline();

            return;
        }

        $this->dirty($this->modx->exec(...), ["UPDATE {settings} SET `value` = 'dirty'", 'DROP TABLE {items}'], false);

        SampleIsolation::standDown();

        $this->assertBaseline();
        self::assertFalse($this->token()->isRaised());
    }

    /** Whoever comes next must not get a dirty database only because the first attempt has failed. */
    public function testRestoreThatFailedIsTriedAgain(): void
    {
        $dumper = new class (TestbenchKernel::instance()->snapshots()) implements Dumper {
            public bool $fails = false;

            public function __construct(private readonly SnapshotManager $snapshots)
            {
            }

            public function isAvailable(): bool
            {
                return true;
            }

            public function dump(DatabaseConfig $database, string $file): void
            {
                throw new LogicException('The baseline is not to be captured here.');
            }

            public function load(DatabaseConfig $database, string $file): void
            {
                if ($this->fails) {
                    throw SnapshotFailedException::because('test', 'staged');
                }

                $this->snapshots->restore();
            }

            public function format(): string
            {
                return $this->snapshots->format();
            }
        };
        $snapshots = new SnapshotManager($this->database(), TestbenchKernel::instance()->snapshots()->path(), $dumper);
        $isolation = $this->opened[] = $this->newIsolation(snapshots: $snapshots);
        $isolation->begin($this->modx);
        $this->registerTables();
        $this->dirty($this->modx->exec(...), ["UPDATE {settings} SET `value` = 'dirty'", 'DROP TABLE {items}'], false);
        $dumper->fails = true;

        foreach ([fn () => $isolation->end($this->modx), SampleIsolation::standDown(...)] as $attempt) {
            try {
                $attempt();
                self::fail('The restore was expected to fail.');
            } catch (SnapshotFailedException $e) {
                self::assertStringContainsString('staged', $e->getMessage());
            }

            self::assertTrue($this->token()->isRaised());
        }

        $dumper->fails = false;
        SampleIsolation::standDown();

        $this->assertBaseline();
        self::assertFalse($this->token()->isRaised());
    }

    /** The user's own database may well be called `<name>_base`. */
    public function testDatabaseOfSomebodyElseWithTheNameOfTheSampleIsLeftAlone(): void
    {
        $server = $this->connect();
        $server->exec("CREATE DATABASE `{$this->copy()}`");
        $server->exec("CREATE TABLE `{$this->copy()}`.`precious` (id INT PRIMARY KEY)");

        try {
            $this->assertFallsBack(
                $this->isolationOfItsOwn(),
                $this->countersWork() ? "{$this->copy()} already exists and was not created by testbench" : 'MariaDB'
            );

            $statement = $server->query("SHOW TABLES IN `{$this->copy()}`");
            self::assertNotFalse($statement);
            self::assertSame(['precious'], $statement->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $server->exec("DROP DATABASE `{$this->copy()}`");
        }
    }

    /** A connection whose writes the server does not count: only its own thread is switched off. */
    public function testUnavailableCounterFallsBackToTheFullRestoreAndSaysWhy(): void
    {
        $isolation = $this->isolationOfItsOwn(connect: static function (DatabaseConfig $database): Connection {
            $connection = new Connection($database);

            if (!str_contains((string) $connection->value('SELECT VERSION()'), 'MariaDB')) {
                $connection->exec("UPDATE performance_schema.threads SET INSTRUMENTED = 'NO' WHERE PROCESSLIST_ID = CONNECTION_ID()");
            }

            return $connection;
        });

        $this->assertFallsBack($isolation, $this->countersWork() ? 'does not count' : 'MariaDB');
    }

    /** Timing may be switched off for some tables only: the rule here touches the probe table and nobody's run. */
    public function testUntimedCounterFallsBackToTheFullRestore(): void
    {
        if (!$this->countersWork()) {
            $this->assertFallsBack($this->isolationOfItsOwn(), 'MariaDB');

            return;
        }

        $this->connect()->exec("INSERT INTO performance_schema.setup_objects VALUES ('TABLE', DATABASE(), 'testbench_counter_probe', 'YES', 'NO')");

        try {
            $this->assertFallsBack($this->isolationOfItsOwn(), 'does not time');
        } finally {
            $this->connect()->exec(
                "DELETE FROM performance_schema.setup_objects WHERE OBJECT_TYPE = 'TABLE' AND OBJECT_SCHEMA = DATABASE() "
                . "AND OBJECT_NAME = 'testbench_counter_probe'"
            );
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function instrumentSwitches(): iterable
    {
        yield 'counting' => ['ENABLED', 'handler is switched off'];
        yield 'timing' => ['TIMED', 'is not timed'];
    }

    #[DataProvider('instrumentSwitches')]
    public function testCountingSwitchedOffDuringTheRunIsNoticed(string $switch, string $reason): void
    {
        $connection = new class ($this->database(), $switch) extends Connection {
            public bool $counting = true;

            public function __construct(DatabaseConfig $database, private readonly string $switch)
            {
                parent::__construct($database);
            }

            public function rows(string $sql): array
            {
                // The real switch is common to the whole server: only the answer about it is replaced here.
                return parent::rows($this->counting ? $sql : str_replace(
                    "SELECT {$this->switch} FROM performance_schema.setup_instruments",
                    "SELECT 'NO' FROM performance_schema.setup_instruments",
                    $sql
                ));
            }
        };
        $isolation = $this->started(connect: static fn (): Connection => $connection);
        $connection->counting = false;
        $this->dirty($this->modx->exec(...), ['DELETE FROM {settings}']);
        $isolation->end($this->modx);

        self::assertStringContainsString($this->countersWork() ? $reason : 'MariaDB', (string) $isolation->abandonedBecause());
        $this->assertBaseline();
        self::assertFalse($this->token()->isRaised());
        self::assertNotContains($this->copy(), $this->databases());
    }

    public function testComparisonNoticesWhatTheMarksDidNot(): void
    {
        if (!$this->countersWork()) {
            $this->assertFallsBack($this->isolationOfItsOwn(), 'MariaDB');

            return;
        }

        $this->registerTables();
        $db = new Connection($this->database());
        DatabaseSample::open($db, $this->copy(), []);
        $sample = DatabaseSample::take($db, $this->copy(), array_keys((new MarkReader($db))->read()->tables));
        self::assertSame([], $sample->mismatches());

        foreach ([
            'CREATE TRIGGER `isolation_trigger` BEFORE INSERT ON {settings} FOR EACH ROW SET NEW.`value` = NEW.`value`',
            'CREATE TABLE `isolation_extra` (id INT)',
            "INSERT INTO {items} (`name`) VALUES ('a')",
            'DROP TABLE {stamped}',
        ] as $sql) {
            self::assertNotFalse($this->modx->exec($this->sql($sql)));
        }

        $items = $this->tables()['{items}'];
        $found = implode("\n", $sample->mismatches());
        self::assertStringContainsString('isolation_trigger: extra trigger', $found);
        self::assertStringContainsString('isolation_extra: extra', $found);
        self::assertStringContainsString("{$items}: definition or AUTO_INCREMENT", $found);
        self::assertStringContainsString("{$items}: rows", $found);
        self::assertStringContainsString($this->tables()['{stamped}'] . ': missing', $found);
        DatabaseSample::discard($db, $this->copy());
    }

    /** Every instance has a mark of its own: a database rebuilt by another one is no longer its. */
    public function testInstancesMayAlternate(): void
    {
        $first = $this->isolationOfItsOwn();
        $second = $this->isolationOfItsOwn(prepare: static function (): void {
        });

        foreach ([$first, $second] as $isolation) {
            $isolation->begin($this->modx);
            $this->modx->exec($this->sql('DELETE FROM {settings}'));
            $isolation->end($this->modx);
        }

        $this->assertBaseline();
        $first->begin($this->modx);
        $this->registerTables();
        $this->clean = $this->picture();
        $this->dirty($this->modx->exec(...), ["INSERT INTO {items} (`name`) VALUES ('a')"]);
        $first->end($this->modx);
        $this->assertClean($first);
    }

    public function testUnreachableSampleDatabaseFallsBackToTheFullRestore(): void
    {
        $copy = $this->copy();
        $isolation = $this->isolationOfItsOwn(connect: static fn (DatabaseConfig $database): Connection => new class ($database, $copy) extends Connection {
            public function __construct(DatabaseConfig $database, private readonly string $copy)
            {
                parent::__construct($database);
            }

            public function exec(string $sql): int
            {
                // A name longer than 64 characters: the refusal of the server is a real one.
                return parent::exec(str_replace("`{$this->copy}`", '`' . str_repeat('x', 65) . '`', $sql));
            }
        });

        $this->assertFallsBack($isolation, $this->countersWork() ? 'too long' : 'MariaDB');
        self::assertFalse($this->token()->isRaised());
    }

    /** @return iterable<string, array{string, string}> */
    public static function untrustedSamples(): iterable
    {
        yield 'InnoDB carries a cascade out past the counter' => [
            'CREATE TABLE `isolation_extra` (`id` INT UNSIGNED PRIMARY KEY, FOREIGN KEY (`id`) REFERENCES {items} (`id`) ON DELETE CASCADE)',
            'isolation_extra',
        ];
        yield 'a table of another engine' => ['CREATE TABLE `isolation_extra` (`id` INT PRIMARY KEY) ENGINE=MyISAM', 'isolation_extra'];
        yield 'a partitioned table has several files' => [
            'CREATE TABLE `isolation_extra` (`id` INT PRIMARY KEY) PARTITION BY HASH(`id`) PARTITIONS 2',
            'isolation_extra',
        ];
        yield 'a trigger would fire on the restore' => [
            'CREATE TRIGGER `isolation_trigger` BEFORE INSERT ON {items} FOR EACH ROW SET NEW.`quantity` = 1',
            'isolation_trigger',
        ];
    }

    #[DataProvider('untrustedSamples')]
    public function testSampleBeyondTheCountersFallsBackToTheFullRestore(string $sql, string $reason): void
    {
        $isolation = $this->isolationOfItsOwn(prepare: function () use ($sql): void {
            $this->registerTables();
            self::assertNotFalse($this->modx->exec($this->sql($sql)), $sql);
        });

        $this->assertFallsBack($isolation, $this->countersWork() ? $reason : 'MariaDB');
        self::assertNotContains($this->copy(), $this->databases());
    }

    /** The isolation is the subject here, so the tests drive it themselves. */
    protected function isolationStrategy(): IsolationStrategy
    {
        return new class () implements IsolationStrategy {
            public function begin(modX $modx): void
            {
            }

            public function end(modX $modx): void
            {
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->opened as $isolation) {
            $isolation->close();
        }

        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        $kernel = TestbenchKernel::instance();
        self::$common?->close();
        self::$common = null;
        $kernel->snapshots()->restore();
        (new SampleToken($kernel->workspace()->sampleTokenPath()))->lower();
    }

    /** An isolation with a test open in it, the tables in place and the picture taken. */
    private function started(?Closure $connect = null): SampleIsolation
    {
        $isolation = $connect instanceof Closure
            ? $this->isolationOfItsOwn(connect: $connect)
            : self::$common ??= $this->newIsolation();
        $isolation->begin($this->modx);
        self::assertSame($this->countersWork(), $isolation->abandonedBecause() === null, (string) $isolation->abandonedBecause());
        // Under the full restore the tables of the package come with the registration in every test.
        $this->registerTables();
        $this->clean = $this->picture();

        return $isolation;
    }

    /** The whole database after every test and the reason named once. */
    private function assertFallsBack(SampleIsolation $isolation, string $reason): void
    {
        $isolation->begin($this->modx);

        self::assertStringContainsString($reason, (string) $isolation->abandonedBecause());
        self::assertStringContainsString($reason, implode("\n", $this->reported));

        $said = $this->reported;
        $this->modx->exec($this->sql('DELETE FROM {settings}'));
        $isolation->end($this->modx);
        $isolation->begin($this->modx);
        $isolation->end($this->modx);

        $this->assertBaseline();
        self::assertSame($said, $this->reported, 'The reason is to be named once.');
    }

    private function assertBaseline(): void
    {
        $now = $this->picture();
        TestbenchKernel::instance()->snapshots()->restore();

        $this->assertSamePicture($this->picture(), $now);
    }

    private function assertClean(SampleIsolation $isolation): void
    {
        if ($isolation->abandonedBecause() !== null) {
            $this->registerTables();
        }

        $this->assertSamePicture($this->clean, $this->picture());
    }

    /**
     * @param array<string, string> $expected
     * @param array<string, string> $actual
     */
    private function assertSamePicture(array $expected, array $actual): void
    {
        self::assertSame(implode("\n", array_keys($expected)), implode("\n", array_keys($actual)));

        foreach ($expected as $name => $was) {
            self::assertSame($was, $actual[$name], $name);
        }
    }

    /**
     * @param Closure(string): (int|false) $exec
     * @param list<string>                 $statements
     */
    private function dirty(Closure $exec, array $statements, bool $visible = true): void
    {
        foreach ($statements as $sql) {
            self::assertNotFalse($exec($this->sql($sql)), $sql);
        }

        if ($visible) {
            self::assertNotSame($this->clean, $this->picture(), 'There is no dirt, nothing to check.');
        }
    }

    /** The tables every test of a package would find: an empty one with a counter and one with rows. */
    private function registerTables(): void
    {
        foreach ([
            'CREATE TABLE IF NOT EXISTS {items} (`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, `name` VARCHAR(100), `quantity` INT) ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS {stamped} (`n` INT PRIMARY KEY, `made` DATETIME DEFAULT CURRENT_TIMESTAMP, '
                . '`twice` INT GENERATED ALWAYS AS (`n` * 2) STORED) ENGINE=InnoDB',
            "INSERT INTO {stamped} (`n`, `made`) SELECT 1, '2001-02-03 04:05:06' FROM (SELECT 1) one WHERE NOT EXISTS (SELECT 1 FROM {stamped})",
        ] as $sql) {
            self::assertNotFalse($this->modx->exec($this->sql($sql)), $sql);
        }
    }

    private function sql(string $statement): string
    {
        return strtr($statement, array_map(static fn (string $table): string => "`{$table}`", $this->tables()));
    }

    /** @return array<string, string> */
    private function tables(): array
    {
        return ['{settings}' => $this->table(modSystemSetting::class), '{items}' => 'isolation_items', '{stamped}' => 'isolation_stamped'];
    }

    /** @param class-string $class */
    private function table(string $class): string
    {
        return trim((string) $this->modx->getTableName($class), '`');
    }

    private function writesOf(string $table): int
    {
        return (int) (new Connection($this->database()))->value(
            'SELECT COUNT_WRITE FROM performance_schema.table_io_waits_summary_by_table '
            . "WHERE OBJECT_TYPE = 'TABLE' AND OBJECT_SCHEMA = DATABASE() AND OBJECT_NAME = '{$table}'"
        );
    }

    private function countersWork(): bool
    {
        $version = $this->connect()->getAttribute(PDO::ATTR_SERVER_VERSION);
        self::assertIsString($version);

        return !str_contains($version, 'MariaDB');
    }

    /** @return array<string, string> */
    private function picture(): array
    {
        return DatabasePicture::of($this->database());
    }

    /** @return array<mixed> */
    private function databases(): array
    {
        $statement = $this->connect()->query('SHOW DATABASES');
        self::assertNotFalse($statement);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    private function database(): DatabaseConfig
    {
        return TestbenchKernel::instance()->config()->database;
    }

    private function copy(): string
    {
        return $this->database()->name . '_base2';
    }

    private function token(): SampleToken
    {
        return new SampleToken(TestbenchKernel::instance()->workspace()->sampleTokenPath());
    }

    private function connect(): PDO
    {
        $database = $this->database();

        return new PDO($database->dsn(), $database->user, $database->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * Closed at the end of the test.
     *
     * @param Closure(DatabaseConfig): Connection|null $connect
     * @param Closure(modX): void|null                 $prepare
     */
    private function isolationOfItsOwn(?Closure $connect = null, ?Closure $prepare = null): SampleIsolation
    {
        return $this->opened[] = $this->newIsolation($connect, $prepare);
    }

    /**
     * @param Closure(DatabaseConfig): Connection|null $connect
     * @param Closure(modX): void|null                 $prepare
     */
    private function newIsolation(?Closure $connect = null, ?Closure $prepare = null, ?SnapshotManager $snapshots = null): SampleIsolation
    {
        return new SampleIsolation(
            $this->database(),
            $snapshots ?? TestbenchKernel::instance()->snapshots(),
            $this->token(),
            $prepare ?? $this->registerTables(...),
            copy: $this->copy(),
            connect: $connect,
            report: function (string $reason): void {
                $this->reported[] = $reason;
            },
        );
    }
}
