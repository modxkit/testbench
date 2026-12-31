<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Environment;

use MODX\Revolution\modSystemSetting;
use ModxKit\Testbench\Concerns\RefreshesDatabase;
use ModxKit\Testbench\Environment\RunLock;
use ModxKit\Testbench\Environment\TestbenchKernel;
use ModxKit\Testbench\Isolation\Sample\SampleToken;
use ModxKit\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use Symfony\Component\Process\Process;

/**
 * What the preparation of the environment does about a raised {@see SampleToken}. The preparation runs
 * in a child process: here it has long since happened.
 */
#[Group('integration')]
final class InterruptedRunRecoveryTest extends TestCase
{
    use RefreshesDatabase;

    private const DIRTY = 'left by an interrupted run';

    public function testBaselineIsBroughtBackAfterAnInterruptedRun(): void
    {
        $this->dirtyTheDatabase();
        file_put_contents($this->tokenPath(), 'the token of another run');
        // The core reads its settings from here in preference to the database.
        $cached = $this->modx->getCachePath() . 'system_settings/config.cache.php';
        if (!is_dir(dirname($cached))) {
            mkdir(dirname($cached), 0o777, true);
        }
        file_put_contents($cached, 'dirty');

        $this->prepareInAChild();

        self::assertNotSame(self::DIRTY, $this->siteName());
        self::assertFileDoesNotExist($cached);
        self::assertFileDoesNotExist($this->tokenPath());
    }

    /** The build script of a transport package boots the environment in the middle of a test. */
    public function testChildOfTheRunLeavesTheDatabaseOfItsParentAlone(): void
    {
        $this->dirtyTheDatabase();
        // A table on top of the baseline: the table count alone would have called for a restore too.
        $this->modx->exec('CREATE TABLE `modx_of_the_parent` (id INT PRIMARY KEY)');
        $token = new SampleToken($this->tokenPath());
        $token->raise();

        try {
            $this->prepareInAChild();

            self::assertSame(self::DIRTY, $this->siteName());
            self::assertNotFalse($this->modx->query('SELECT 1 FROM `modx_of_the_parent`'));
            self::assertTrue($token->isRaisedByThisRun());
        } finally {
            $token->lower();
        }
    }

    /**
     * A test starts two runs over another environment, and the first of them is killed. The second
     * inherits the very same token, but it holds the lock, so nobody else can be in the middle of
     * anything.
     */
    public function testHolderOfTheLockIsNotAChildEvenWithTheSameToken(): void
    {
        $lock = new ReflectionProperty(TestbenchKernel::class, 'runLock');
        $kernel = TestbenchKernel::instance();
        $held = $lock->getValue($kernel);
        self::assertInstanceOf(RunLock::class, $held);
        $this->dirtyTheDatabase();
        $token = new SampleToken($this->tokenPath());
        $token->raise();
        $held->release();

        try {
            $this->prepareInAChild();

            self::assertNotSame(self::DIRTY, $this->siteName());
            self::assertFalse($token->isRaised());
        } finally {
            $token->lower();
            $lock->setValue($kernel, RunLock::acquire($kernel->config()));
        }
    }

    private function dirtyTheDatabase(): void
    {
        $table = (string) $this->modx->getTableName(modSystemSetting::class);

        self::assertSame(1, $this->modx->exec("UPDATE {$table} SET `value` = '" . self::DIRTY . "' WHERE `key` = 'site_name'"));
    }

    private function siteName(): mixed
    {
        $table = (string) $this->modx->getTableName(modSystemSetting::class);
        $statement = $this->modx->query("SELECT `value` FROM {$table} WHERE `key` = 'site_name'");
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    private function tokenPath(): string
    {
        return TestbenchKernel::instance()->workspace()->sampleTokenPath();
    }

    private function prepareInAChild(): void
    {
        $process = new Process([PHP_BINARY, __DIR__ . '/run-lock-probe.php'], null, [], null, 120);

        self::assertSame("prepared\n", $process->mustRun()->getOutput());
    }
}
