<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Neighbours;

use ModxKit\Testbench\Concerns\RefreshesDatabase;
use ModxKit\Testbench\Package\PackageDefinition;
use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;

final class EFullRestoreRun extends RunCase
{
    use RefreshesDatabase;

    protected function packageDefinition(): PackageDefinition
    {
        return self::sampleExtra();
    }

    public function testDirtiesTheDatabase(): void
    {
        $this->assertSettingsAreClean();
        self::assertSame([self::EXTRA_TABLE], self::tablesOfTheExtra());
        self::dirtyTheSettings();
    }

    public function testFindsTheDatabaseClean(): void
    {
        $this->assertSettingsAreClean();
    }
}
