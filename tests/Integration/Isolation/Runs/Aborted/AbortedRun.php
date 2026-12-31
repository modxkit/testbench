<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Aborted;

use ModxKit\Testbench\Concerns\RefreshesChangedTables;
use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** No package here: without tables on top of the baseline the table count tells nothing of the abort. */
class AbortedRun extends RunCase
{
    use RefreshesChangedTables;

    public function testFinishes(): void
    {
        $this->assertSettingsAreClean();
    }

    public function testExits(): void
    {
        self::dirtyTheSettings();
        exit(0);
    }

    public function testDiesOfAFatalError(): void
    {
        self::dirtyTheSettings();
        // A real fatal error: no memory limit has room for such a string.
        self::fail(str_repeat('x', PHP_INT_MAX >> 1));
    }

    #[RunInSeparateProcess]
    public function testExitsInASeparateProcess(): void
    {
        self::dirtyTheSettings();
        exit(1);
    }
}
