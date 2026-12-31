<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Unit\Isolation;

use ModxKit\Testbench\Isolation\Sample\SampleToken;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[Group('unit')]
final class SampleTokenTest extends TestCase
{
    private const VARIABLE = 'MODX_TESTBENCH_SAMPLE_TOKEN';

    private string $path;

    private string|false $published;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/tb-sample-token-' . bin2hex(random_bytes(4));
        // The suite may be running under a sample itself: its token is put back afterwards.
        $this->published = getenv(self::VARIABLE);
        $this->forgetTheVariable();
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        $this->forgetTheVariable();

        if ($this->published !== false) {
            putenv(self::VARIABLE . '=' . $this->published);
            $_SERVER[self::VARIABLE] = $_ENV[self::VARIABLE] = $this->published;
        }
    }

    public function testNothingIsRaisedAtFirst(): void
    {
        $token = new SampleToken($this->path);

        self::assertFalse($token->isRaised());
        self::assertFalse($token->isRaisedByThisRun());
    }

    public function testRaisedTokenBelongsToThisRunUntilLowered(): void
    {
        $token = new SampleToken($this->path);
        $token->raise();
        $token->raise();

        self::assertTrue($token->isRaised());
        self::assertTrue($token->isRaisedByThisRun());
        self::assertTrue($token->isRaisedByThisProcess());

        $token->lower();
        $token->lower();

        self::assertFileDoesNotExist($this->path);
        self::assertFalse($token->isRaisedByThisRun());
    }

    /** Left by a run that was cut short: the next one has no way to know the token. */
    public function testTokenOfAnotherRunIsRaisedButNotOurs(): void
    {
        file_put_contents($this->path, 'somebody else');
        $token = new SampleToken($this->path);

        self::assertTrue($token->isRaised());
        self::assertFalse($token->isRaisedByThisRun());
        self::assertFalse($token->isRaisedByThisProcess());
    }

    public function testChildProcessRecognisesTheTokenOfItsParent(): void
    {
        (new SampleToken($this->path))->raise();
        $code = 'require $argv[1]; echo (new ModxKit\Testbench\Isolation\Sample\SampleToken($argv[2]))->isRaisedByThisRun() ? "ours" : "foreign";';
        $command = [PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 3) . '/vendor/autoload.php', $this->path];

        self::assertSame('ours', (new Process($command))->mustRun()->getOutput());
        self::assertSame('foreign', (new Process($command, null, [self::VARIABLE => false]))->mustRun()->getOutput());
    }

    private function forgetTheVariable(): void
    {
        putenv(self::VARIABLE);
        unset($_SERVER[self::VARIABLE], $_ENV[self::VARIABLE]);
    }
}
