<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Neighbours;

use ModxKit\Testbench\Concerns\RefreshesChangedTables;
use ModxKit\Testbench\Isolation\SampleIsolation;
use ModxKit\Testbench\Package\PackageDefinition;
use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SampleExtra\Model\SampleItem;

class AFastRun extends RunCase
{
    use RefreshesChangedTables;

    protected function packageDefinition(): PackageDefinition
    {
        return self::sampleExtra();
    }

    public function testDirtiesRows(): void
    {
        $this->useTheExtra();
    }

    public function testFindsTheDatabaseCleanAndDirtiesItAgain(): void
    {
        $this->useTheExtra();
    }

    #[RunInSeparateProcess]
    public function testRunsInASeparateProcess(): void
    {
        $this->useTheExtra();
    }

    public function testFindsTheDatabaseCleanAfterTheSeparateProcess(): void
    {
        $this->useTheExtra();
    }

    public function testSampleIsSharedByEveryClassOfThePackage(): void
    {
        $shared = SampleIsolation::forPackage(self::sampleExtra());

        self::assertSame($shared, $this->isolationStrategy());
        self::assertNotSame($shared, SampleIsolation::forPackage(null));

        if ($shared->abandonedBecause() === null) {
            // Two per class: its first test, and the one after the separate process, which restores the
            // whole database by itself. The two classes of this package are separated by another one.
            self::assertLessThanOrEqual(4, $shared->fullRestores());
        }
    }

    private function useTheExtra(): void
    {
        $this->assertSettingsAreClean();
        self::assertSame(0, $this->modx->getCount(SampleItem::class));
        $item = $this->modx->newObject(SampleItem::class, ['name' => 'widget']);
        self::assertTrue($item?->save());
        self::assertEquals(1, $item->get('id'), 'AUTO_INCREMENT was not brought back.');
        self::dirtyTheSettings();
    }
}
