<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Between;

use ModxKit\Testbench\Concerns\RefreshesChangedTables;
use ModxKit\Testbench\Package\PackageDefinition;
use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;
use RuntimeException;

/** The definition of the package is asked for before the isolation is open, and may fail after a write. */
final class AFailingDefinitionRun extends RunCase
{
    use RefreshesChangedTables;

    private static int $asked = 0;

    protected function packageDefinition(): ?PackageDefinition
    {
        // The second test, the first question of the two its set-up asks.
        if (++self::$asked === 3) {
            self::dirtyTheSettings();

            throw new RuntimeException('the definition has failed');
        }

        return null;
    }

    public function testTakesTheSample(): void
    {
        $this->assertSettingsAreClean();
    }

    public function testErrsInTheDefinition(): void
    {
        self::fail('The definition was expected to fail.');
    }

    public function testFindsTheDatabaseClean(): void
    {
        $this->assertSettingsAreClean();
    }
}
