<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation;

use ModxKit\Testbench\Concerns\RefreshesDatabase;
use ModxKit\Testbench\Environment\TestbenchKernel;
use ModxKit\Testbench\Isolation\Sample\SampleToken;
use ModxKit\Testbench\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * Whole PHPUnit runs under `RefreshesChangedTables`, each in a child process: what the end of one run
 * leaves to the next one, and what one class leaves to another, cannot be seen from within a test.
 */
#[Group('integration')]
final class NestedRunsTest extends TestCase
{
    use RefreshesDatabase;

    public function testEveryIsolationFindsTheDatabaseCleanAfterAnyOther(): void
    {
        $output = $this->nestedRun('Neighbours');

        self::assertStringContainsString('OK (16 tests', $output, $output);
        $this->assertNothingIsLeftBehind();
    }

    /**
     * What is written between the tests and by a test in a separate process that dies. Each file of the
     * directory leaves something to the next one; the three errors are staged.
     */
    public function testNothingWrittenBetweenTheTestsReachesTheNextOne(): void
    {
        $output = $this->nestedRun('Between');

        self::assertStringContainsString('Tests: 12, ', $output, $output);
        self::assertStringContainsString('Errors: 3', $output, $output);
        self::assertStringNotContainsString('Failures: ', $output, $output);
        $this->assertNothingIsLeftBehind();
    }

    /** Several processes over one environment: the tables of the package must not outlive the test, nor may the token call for a repair. */
    public function testConcurrentRunsGetTheFullRestore(): void
    {
        $output = $this->nestedRun('Neighbours/DOtherPackageRun.php', environment: ['MODX_TESTBENCH_ALLOW_CONCURRENT' => '1']);

        self::assertStringContainsString('OK (3 tests', $output, $output);
        $this->assertNothingIsLeftBehind();
    }

    public function testFullRestoreMayBeAskedFor(): void
    {
        $output = $this->nestedRun('Neighbours/DOtherPackageRun.php', environment: ['MODX_TESTBENCH_FULL_RESTORE' => '1']);

        self::assertStringContainsString('OK (3 tests', $output, $output);
        self::assertStringNotContainsString('RefreshesChangedTables:', $output);
        $this->assertNothingIsLeftBehind();
    }

    public function testEveryRestoreMayBeCompared(): void
    {
        $output = $this->nestedRun('Neighbours', environment: ['MODX_TESTBENCH_COMPARE_SAMPLE' => '1']);

        self::assertStringContainsString('OK (16 tests', $output, $output);
        $this->assertNothingIsLeftBehind();
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function aborts(): iterable
    {
        yield 'exit in a test' => ['Aborted/AbortedRun.php', '/testFinishes|testExits$/', true];
        yield 'a fatal error in a test' => ['Aborted/AbortedRun.php', '/testFinishes|testDies/', true];
        yield 'the last test, in a separate process' => ['Aborted/AbortedRun.php', '/testFinishes|SeparateProcess/', false];
        yield 'the only test, in a separate process' => ['Between/EOnlyDeathApartRun.php', '/Separate/', true];
        yield 'a hook of the class' => ['Aborted/HookAbortedRun.php', '/testFinishes/', false];
    }

    /** @param bool $evenWithoutCounters whether the full restore, all there is on MariaDB, notices it as well */
    #[DataProvider('aborts')]
    public function testRunAfterAnAbortedOneStartsClean(string $path, string $filter, bool $evenWithoutCounters): void
    {
        $output = $this->nestedRun($path, $filter);
        self::assertStringNotContainsString('OK (', $output, 'The run was not aborted, there is nothing to check.');

        if (!$evenWithoutCounters && $this->isMariaDb()) {
            return;
        }

        self::assertTrue($this->token()->isRaised(), $output);
        $next = $this->nestedRun('Aborted/AbortedRun.php', '/testFinishes/');

        self::assertStringContainsString('OK (1 test', $next, $next);
        $this->assertNothingIsLeftBehind();
    }

    protected function tearDown(): void
    {
        $this->token()->lower();

        parent::tearDown();
    }

    private function assertNothingIsLeftBehind(): void
    {
        self::assertFalse($this->token()->isRaised());

        $statement = $this->modx->query("SHOW DATABASES LIKE '" . TestbenchKernel::instance()->config()->database->name . "\\_base'");
        self::assertNotFalse($statement);
        self::assertSame([], $statement->fetchAll());
    }

    private function isMariaDb(): bool
    {
        $version = $this->modx->pdo?->getAttribute(PDO::ATTR_SERVER_VERSION);
        self::assertIsString($version);

        return str_contains($version, 'MariaDB');
    }

    private function token(): SampleToken
    {
        return new SampleToken(TestbenchKernel::instance()->workspace()->sampleTokenPath());
    }

    /** @param array<string, string> $environment */
    private function nestedRun(string $path, ?string $filter = null, array $environment = []): string
    {
        $root = dirname(__DIR__, 3);
        $process = new Process(
            [
                PHP_BINARY, $root . '/vendor/bin/phpunit', '--no-configuration', '--bootstrap', $root . '/bootstrap.php',
                '--do-not-cache-result', '--test-suffix', 'Run.php',
                ...($filter === null ? [] : ['--filter', $filter]),
                __DIR__ . '/Runs/' . $path,
            ],
            $root,
            // A run of its own and not a child of this one, as far as the sample is concerned.
            ['MODX_TESTBENCH_SAMPLE_TOKEN' => false, ...$environment],
            null,
            240
        );
        $process->run();

        return $process->getOutput() . $process->getErrorOutput();
    }
}
