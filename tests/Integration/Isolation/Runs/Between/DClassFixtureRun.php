<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Between;

use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;

/** What a class with another isolation prepares for all its tests is not swept away with the sample. */
final class DClassFixtureRun extends RunCase
{
    public static function setUpBeforeClass(): void
    {
        self::assertSame([], self::tablesOfTheExtra());
        self::dirtyTheSettings();
    }

    public static function tearDownAfterClass(): void
    {
        self::cleanTheSettings();
    }

    public function testFindsWhatTheClassHasPrepared(): void
    {
        self::assertTrue($this->settingsAreDirty());
    }
}
