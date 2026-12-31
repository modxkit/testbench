<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Aborted;

use ModxKit\Testbench\Concerns\RefreshesChangedTables;
use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;

/** Dies outside of any test. */
final class HookAbortedRun extends RunCase
{
    use RefreshesChangedTables;

    public static function tearDownAfterClass(): void
    {
        self::dirtyTheSettings();
        exit(0);
    }

    public function testFinishes(): void
    {
        $this->assertSettingsAreClean();
    }
}
