<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Between;

use ModxKit\Testbench\Concerns\RefreshesChangedTables;
use ModxKit\Testbench\Package\PackageDefinition;
use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Nobody but the dead process knows that the database was in work. */
#[RunTestsInSeparateProcesses]
final class EOnlyDeathApartRun extends RunCase
{
    use RefreshesChangedTables;

    protected function packageDefinition(): PackageDefinition
    {
        return self::sampleExtra();
    }

    public function testErrsInASeparateProcess(): void
    {
        self::dirtyTheSettings();
        exit(1);
    }
}
