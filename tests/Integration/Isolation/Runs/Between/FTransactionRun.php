<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Between;

use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** The default isolation after all that. */
final class FTransactionRun extends RunCase
{
    public function testFindsTheBaseline(): void
    {
        $this->assertSettingsAreClean();
        self::assertSame([], self::tablesOfTheExtra());
    }

    #[RunInSeparateProcess]
    public function testFindsTheBaselineInASeparateProcess(): void
    {
        $this->assertSettingsAreClean();
        self::assertSame([], self::tablesOfTheExtra());
    }
}
