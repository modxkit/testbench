<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Between;

use ModxKit\Testbench\Concerns\RefreshesChangedTables;
use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** The parent of the dead process has a sample of its own. */
final class BDeathApartRun extends RunCase
{
    use RefreshesChangedTables;

    public function testTakesTheSample(): void
    {
        $this->assertSettingsAreClean();
    }

    #[RunInSeparateProcess]
    public function testErrsInASeparateProcess(): void
    {
        self::dirtyTheSettings();
        exit(1);
    }

    #[RunInSeparateProcess]
    public function testFindsTheDatabaseCleanInTheNextProcess(): void
    {
        $this->assertSettingsAreClean();
    }

    public function testFindsTheDatabaseClean(): void
    {
        $this->assertSettingsAreClean();
    }
}
