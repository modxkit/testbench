<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Neighbours;

use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;

/** The default isolation right after the fast one. */
final class BTransactionRun extends RunCase
{
    public function testFindsTheBaselineWithoutTablesOfTheExtra(): void
    {
        $this->assertSettingsAreClean();
        self::assertSame([], self::tablesOfTheExtra());
    }
}
