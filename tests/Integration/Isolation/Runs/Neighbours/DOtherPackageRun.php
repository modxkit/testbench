<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Neighbours;

use ModxKit\Testbench\Concerns\RefreshesChangedTables;
use ModxKit\Testbench\Isolation\SampleIsolation;
use ModxKit\Testbench\Package\PackageDefinition;
use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;

/** A class of the same run with no package at all. */
final class DOtherPackageRun extends RunCase
{
    use RefreshesChangedTables;

    public function testDoesNotSeeTheTablesOfTheOtherPackage(): void
    {
        $this->assertSettingsAreClean();
        self::assertSame([], self::tablesOfTheExtra());
        self::dirtyTheSettings();
    }

    public function testPackageWithoutTablesSharesTheSampleOfNoPackage(): void
    {
        self::assertSame(SampleIsolation::forPackage(null), SampleIsolation::forPackage(PackageDefinition::make('tableless')));
    }

    public function testFindsTheDatabaseClean(): void
    {
        $this->assertSettingsAreClean();
    }
}
