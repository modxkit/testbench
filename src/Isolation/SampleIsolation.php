<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Isolation;

use Closure;
use MODX\Revolution\modX;
use ModxKit\Testbench\Concerns\RefreshesChangedTables;
use ModxKit\Testbench\Database\SnapshotManager;
use ModxKit\Testbench\Environment\DatabaseConfig;
use ModxKit\Testbench\Environment\TestbenchKernel;
use ModxKit\Testbench\Exception\SnapshotFailedException;
use ModxKit\Testbench\Isolation\Sample\Connection;
use ModxKit\Testbench\Isolation\Sample\CounterTrust;
use ModxKit\Testbench\Isolation\Sample\DatabaseMark;
use ModxKit\Testbench\Isolation\Sample\DatabaseSample;
use ModxKit\Testbench\Isolation\Sample\MarkReader;
use ModxKit\Testbench\Isolation\Sample\SampleToken;
use ModxKit\Testbench\Isolation\Sample\TableMark;
use ModxKit\Testbench\Package\PackageDefinition;
use ModxKit\Testbench\Package\PackageRegistrar;
use ModxKit\Testbench\Support\Env;
use ModxKit\Testbench\Support\Secret;
use PDOException;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Brings back after a test only the tables it wrote to, instead of rebuilding the whole database
 * from the baseline snapshot.
 *
 * The first test starts with a full restore: the snapshot, then the tables of the package
 * (`$prepare`), then a copy of the rows in a neighbouring database and a mark of the server's
 * counters. Whatever the counters cannot explain by row changes is a full restore again. Where the
 * counters cannot be believed the strategy gives way to {@see SnapshotIsolation} for good and names
 * the reason once.
 *
 * The mark lives between tests, so there is one instance per set of package tables
 * ({@see self::forPackage()}), and only one of them at a time owns the database.
 *
 * @internal
 */
final class SampleIsolation implements IsolationStrategy
{
    private const SETTLE_SECONDS = 5;

    /** Whose sample the database holds now: for every other instance neither the mark nor the copy is valid. */
    private static ?self $owner = null;

    /** @var array<string, self> */
    private static array $shared = [];

    /** @var array<string, true> reasons already printed: several instances meet the same server */
    private static array $said = [];

    private static bool $closesAtTheEnd = false;

    /** The child of a run has restored the baseline over the sample of its parent. */
    private static bool $tookOverFromTheParent = false;

    private readonly SnapshotIsolation $full;

    private readonly string $copy;

    private ?Connection $db = null;

    private ?DatabaseSample $sample = null;

    /** The mark of the clean database; null — its state is unknown, the next test starts with a full restore. */
    private ?DatabaseMark $mark = null;

    /** @var list<string> the tables created on top of the snapshot */
    private array $prepared = [];

    private ?string $abandonedBecause = null;

    /** Between `begin()` and a successful `end()` the database may hold what the test wrote. */
    private bool $testIsOpen = false;

    private int $fullRestores = 0;

    /**
     * @param Closure(modX): void                      $prepare adds to the snapshot what every test needs: the tables of the package
     * @param bool                                     $compare compare the whole database with the sample after every restore
     * @param Closure(DatabaseConfig): Connection|null $connect
     * @param Closure(string): void|null               $report
     */
    public function __construct(
        private readonly DatabaseConfig $database,
        private readonly SnapshotManager $snapshots,
        private readonly SampleToken $token,
        private readonly Closure $prepare,
        private readonly bool $compare = false,
        ?string $copy = null,
        private readonly ?Closure $connect = null,
        private readonly ?Closure $report = null,
    ) {
        $this->full = new SnapshotIsolation($snapshots);
        $this->copy = $copy ?? DatabaseSample::nameFor($database->name);
    }

    /**
     * The isolation of a test under `RefreshesChangedTables`.
     *
     * @param Closure(): ?PackageDefinition $definition
     */
    public static function forTest(Closure $definition): IsolationStrategy
    {
        if (self::isRuledOut()) {
            $kernel = TestbenchKernel::instance();
            $full = new SnapshotIsolation($kernel->snapshots());

            return self::isInASeparateProcess() && !$kernel->config()->allowConcurrent
                ? new SeparateProcessIsolation($full, self::tokenOf($kernel))
                : $full;
        }

        try {
            return self::forPackage($definition());
        } catch (Throwable $e) {
            // The definition is asked for before the isolation is open, and it may have written
            // something: the next test has to find the token.
            self::tokenOf(TestbenchKernel::instance())->raise();

            throw $e;
        }
    }

    /**
     * Whether the tests of the class take the database with the sample in it. The question is asked
     * before the class has an instance, so it goes to the declaration: the last trait wins.
     *
     * @param class-string $class
     */
    public static function serves(string $class): bool
    {
        return !self::isRuledOut()
            && (new ReflectionMethod($class, 'isolationStrategy'))->getFileName()
                === (new ReflectionClass(RefreshesChangedTables::class))->getFileName();
    }

    /** The instance shared by every test class whose package declares the same model and tables. */
    public static function forPackage(?PackageDefinition $definition): self
    {
        $kernel = TestbenchKernel::instance();
        $tables = $definition?->getTables() ?? [];
        // A package without tables adds nothing to the baseline, just like no package at all.
        $key = serialize([$kernel->config()->fingerprint(), $tables === [] ? null : $definition?->getModel(), $tables]);

        return self::$shared[$key] ??= new self(
            $kernel->config()->database,
            $kernel->snapshots(),
            self::tokenOf($kernel),
            static function (modX $modx) use ($definition): void {
                if ($definition instanceof PackageDefinition) {
                    (new PackageRegistrar($modx))->registerTables($definition);
                }
            },
            Env::bool('MODX_TESTBENCH_COMPARE_SAMPLE'),
        );
    }

    /**
     * Hands the database over to another kind of isolation: the baseline, without the tables of the
     * package and without the sample. Called between tests, and before the hooks of a class.
     */
    public static function standDown(): void
    {
        $owner = self::$owner;

        if (!$owner instanceof self) {
            self::repairAfterAnotherProcess();

            return;
        }

        try {
            if ($owner->close()) {
                return;
            }
        } catch (PDOException) {
            // The snapshot below makes up for whatever has not been removed.
        }

        // The owner stays the owner until the snapshot is in place: a restore that fails is tried
        // again before the next test.
        $owner->snapshots->restore();
        self::purgeTheCache(TestbenchKernel::instance());
        $owner->token->lower();
        $owner->testIsOpen = false;
        self::$owner = null;
    }

    /**
     * A token without an owner in this process was raised by another one: by a child, a test in a
     * separate process that has died, or by the parent of such a child, whose sample is in the
     * database now.
     */
    private static function repairAfterAnotherProcess(): void
    {
        $kernel = TestbenchKernel::instance();
        $token = self::tokenOf($kernel);

        // Concurrent runs raise no tokens, and one raised by somebody else is not theirs to act upon.
        if (self::$tookOverFromTheParent || $kernel->config()->allowConcurrent || !$token->isRaised()) {
            return;
        }

        // An environment not prepared yet deals with the token of an earlier run by itself.
        $kernel->prepare();

        // A process started by a test in the middle of it: the database is in use.
        if ($kernel->borrowsTheDatabase() && !self::isInASeparateProcess()) {
            return;
        }

        $kernel->snapshots()->restore();
        self::purgeTheCache($kernel);

        if ($kernel->borrowsTheDatabase()) {
            // The token is the parent's: it will find its sample gone and build it anew.
            self::$tookOverFromTheParent = true;
        } else {
            $token->lower();
        }
    }

    /** The whole database is restored after every test, whatever the server is capable of. */
    private static function isRuledOut(): bool
    {
        // Several processes over one environment: a sample that stays in the database between tests
        // would be in the way of the others.
        return Env::bool('MODX_TESTBENCH_FULL_RESTORE')
            || TestbenchKernel::instance()->config()->allowConcurrent
            || self::isInASeparateProcess();
    }

    /**
     * A sample does not pay off for the single test of a separate PHPUnit process, and it would share
     * one neighbouring database with the parent.
     */
    private static function isInASeparateProcess(): bool
    {
        return function_exists('__phpunit_run_isolated_test');
    }

    private static function tokenOf(TestbenchKernel $kernel): SampleToken
    {
        return new SampleToken($kernel->workspace()->sampleTokenPath());
    }

    /** By the path and not by the core: before the first test of a run it is not booted yet. */
    private static function purgeTheCache(TestbenchKernel $kernel): void
    {
        CoreCache::purgeDirectory($kernel->workspace()->corePath() . 'cache');
    }

    public function begin(modX $modx): void
    {
        $this->full->begin($modx);

        if ($this->abandonedBecause !== null) {
            self::standDown();
        } elseif (self::$owner !== $this) {
            self::$owner?->forget();
            $this->forget();
        } elseif (!$this->isStillClean()) {
            $this->mark = null;
        }

        if ($this->abandonedBecause === null && !$this->mark instanceof DatabaseMark) {
            $this->rebuild($modx);
            CoreCache::purge($modx);
        }

        // Raised already unless the counters are not believed: then it marks the test alone.
        $this->token->raise();
        $this->testIsOpen = true;
    }

    public function end(modX $modx): void
    {
        // An unclosed transaction of the test holds the rows that are about to be brought back.
        $leftover = $modx->pdo !== null && $modx->pdo->inTransaction();

        if ($leftover) {
            $modx->pdo?->rollBack();
        }

        $this->restore($modx);
        CoreCache::purge($modx);
        $mismatches = $this->compare ? $this->sample?->mismatches() ?? [] : [];

        if ($mismatches !== []) {
            $this->mark = null;

            throw SnapshotFailedException::because('sample', 'the database differs from the sample: ' . implode(', ', $mismatches));
        }

        $this->testIsOpen = false;

        if ($leftover) {
            throw SnapshotFailedException::openTransactionOnKernelConnection();
        }
    }

    /** How many times the database was rebuilt from the snapshot. */
    public function fullRestores(): int
    {
        return $this->fullRestores;
    }

    /** Why the counters are not believed; null — the strategy works. */
    public function abandonedBecause(): ?string
    {
        return $this->abandonedBecause;
    }

    /**
     * Cleans up after itself: removes the sample and the tables of the package.
     *
     * A database that is not clean — the test was cut short, a class hook or a child process wrote
     * to it — is left as it is, with the token raised: the next run will bring the baseline back
     * before it boots the core. Doing that here is not possible, an unclosed transaction of the
     * core may still hold the rows.
     *
     * @return bool whether the database equals the baseline now
     */
    public function close(): bool
    {
        if (self::$owner !== $this) {
            return !$this->testIsOpen;
        }

        try {
            $clean = $this->isClean();

            if ($this->db instanceof Connection) {
                DatabaseSample::discard($this->db, $this->copy);
            }

            if (!$clean) {
                return false;
            }

            foreach ($this->prepared as $table) {
                $this->db?->exec('DROP TABLE IF EXISTS ' . Connection::name($table));
            }

            $this->token->lower();
            self::$owner = null;

            return true;
        } finally {
            $this->forget();
        }
    }

    /** Between two tests a hook of the class, the definition of the package or a child process may have written. */
    private function isStillClean(): bool
    {
        try {
            return $this->isClean();
        } catch (PDOException) {
            // The connection is gone, and the sample is reached through it.
            $this->forget();

            return false;
        }
    }

    private function isClean(): bool
    {
        return !$this->testIsOpen
            && $this->db instanceof Connection
            && $this->mark instanceof DatabaseMark
            && (new MarkReader($this->db))->read()->isRestored($this->mark, $this->mark, []);
    }

    private function restore(modX $modx): void
    {
        $sample = $this->mark;
        // An interrupted restore must not leave a mark the database no longer matches.
        $this->mark = null;

        try {
            $this->mark = $sample instanceof DatabaseMark ? $this->restoreTouched($sample) : null;
        } catch (PDOException $e) {
            // The connection may be stuck in the middle of a transaction: both it and the sample anew.
            $this->say('bringing the touched tables back failed, the database is rebuilt from the snapshot: ' . $this->messageOf($e));
            $this->forget();
        }

        if (!$this->mark instanceof DatabaseMark) {
            $this->rebuild($modx);
        }
    }

    /** @return DatabaseMark|null the new mark; null — a full restore is needed */
    private function restoreTouched(DatabaseMark $sample): ?DatabaseMark
    {
        if (!$this->db instanceof Connection || !$this->sample instanceof DatabaseSample) {
            return null;
        }

        $reader = new MarkReader($this->db);
        $now = $reader->read();

        if ($now->fault !== null) {
            $this->abandon($now->fault);

            return null;
        }

        $touched = $now->touchedSince($sample);

        if ($touched === null) {
            return null;
        }

        // Triggers before rows: otherwise they would fire on the restore.
        foreach (['TRIGGER' => $now->triggers, 'VIEW' => $now->views, 'TABLE' => $now->addedSince($sample)] as $type => $names) {
            foreach ($names as $name) {
                $this->db->exec("DROP {$type} " . Connection::name($name));
            }
        }

        $written = $this->sample->restore($touched, $sample, $now);
        $after = $reader->read();

        return $after->isRestored($sample, $now, $written) ? $after : null;
    }

    /**
     * A full restore: the snapshot, the tables of the package, the mark. Without trust in the
     * counters it is the snapshot alone, as under {@see SnapshotIsolation}.
     */
    private function rebuild(modX $modx): void
    {
        try {
            $reason = $this->abandonedBecause ?? $this->assemble($modx);
        } catch (PDOException $e) {
            if ($this->sample instanceof DatabaseSample) {
                $this->forget();

                throw SnapshotFailedException::because('sample', $this->messageOf($e), $e);
            }

            // There was no sample yet: the server lacks a privilege or a feature, this is not a one-off failure.
            $reason = $this->messageOf($e);
        }

        if ($reason === null) {
            return;
        }

        if ($this->abandonedBecause === null) {
            $this->abandon($reason);
        }

        // Should the restore fail, somebody has to be there to try it again before the next test.
        self::$owner = $this;
        $this->snapshots->restore();
        $this->token->lower();
        self::$owner = null;
    }

    /** @return string|null the reason not to believe the counters; null — the database is rebuilt and marked */
    private function assemble(modX $modx): ?string
    {
        $db = $this->db;

        if (!$db instanceof Connection) {
            $db = $this->connect instanceof Closure ? ($this->connect)($this->database) : new Connection($this->database);
            $reason = (new CounterTrust($db))->serverReason() ?? DatabaseSample::refusal($db, $this->copy);

            if ($reason !== null) {
                return $reason;
            }

            $this->db = $db;
        }

        self::$owner = $this;
        $this->closeAtTheEndOfTheProcess();
        $this->token->raise();
        $this->snapshots->restore();
        ++$this->fullRestores;
        $reader = new MarkReader($db);
        $snapshot = $reader->read();

        if (!$this->sample instanceof DatabaseSample) {
            DatabaseSample::open($db, $this->copy, [...array_map(strval(...), array_keys($snapshot->tables)), ...$snapshot->views]);
        }

        ($this->prepare)($modx);
        $mark = $this->settledMark($db, $reader);
        $this->prepared = $mark->addedSince($snapshot);
        $reason = (new CounterTrust($db))->sampleReason($mark);

        if ($reason !== null) {
            return $reason;
        }

        $this->sample ??= DatabaseSample::take($db, $this->copy, array_keys($mark->tables));
        // Whoever wrote in these moments — a process of an earlier run still alive, for example — must
        // get neither into the sample nor into the mark.
        $mismatches = $this->sample->mismatches();

        if ($mismatches !== [] || !$reader->read()->isRestored($mark, $mark, [])) {
            $this->forget();

            throw SnapshotFailedException::because('sample', $mismatches === []
                ? 'somebody else writes to the test database right after the restore'
                : 'the database rebuilt from the snapshot differs from the sample: ' . implode(', ', $mismatches));
        }

        $this->mark = $mark;

        return null;
    }

    /**
     * A mark taken no earlier than the second after the last table was created: the creation time is
     * kept to the second, and an `ALTER` of the test within that same second would go unnoticed.
     */
    private function settledMark(Connection $db, MarkReader $reader): DatabaseMark
    {
        $deadline = microtime(true) + self::SETTLE_SECONDS;

        do {
            $mark = $reader->read();
            $created = array_map(static fn (TableMark $table): string => $table->createdAt, $mark->tables);

            if ($created === [] || max($created) < (string) $db->value("SELECT DATE_FORMAT(SYSDATE(), '%Y-%m-%d %H:%i:%s')")) {
                return $mark;
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw SnapshotFailedException::because('sample', 'the server clock runs behind the creation time of the tables');
    }

    private function abandon(string $reason): void
    {
        $this->abandonedBecause = $reason;
        $this->say("the whole database is restored after every test, as under RefreshesDatabase: {$reason}");

        try {
            if ($this->db instanceof Connection) {
                DatabaseSample::discard($this->db, $this->copy);
            }
        } catch (PDOException) {
            // The neighbouring database stays until the next run, which starts by dropping it.
        }

        $this->forget();
    }

    private function forget(): void
    {
        $this->mark = null;
        $this->sample = null;
        $this->db = null;
        $this->prepared = [];
    }

    private function messageOf(PDOException $e): string
    {
        return Secret::mask($e->getMessage(), $this->database->password);
    }

    private function say(string $message): void
    {
        $message = str_replace("\n", ' ', $message);

        if ($this->report instanceof Closure) {
            ($this->report)($message);

            return;
        }

        if (!isset(self::$said[$message])) {
            self::$said[$message] = true;
            // STDERR and not a warning: under failOnWarning a server without the counters would turn a
            // correct run red.
            fwrite(STDERR, "\nmodx-testbench, RefreshesChangedTables: {$message}\n");
        }
    }

    private function closeAtTheEndOfTheProcess(): void
    {
        if (self::$closesAtTheEnd) {
            return;
        }

        self::$closesAtTheEnd = true;
        $pid = getmypid();

        register_shutdown_function(static function () use ($pid): void {
            // A process forked by a test inherits this handler, but the database is not its own.
            if (getmypid() !== $pid) {
                return;
            }

            try {
                self::$owner?->close();
            } catch (PDOException) {
                // The token stays raised: the next run brings the baseline back by itself.
            }
        });
    }
}
