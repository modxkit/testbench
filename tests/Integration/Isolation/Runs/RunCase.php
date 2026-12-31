<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs;

use MODX\Revolution\modSystemSetting;
use ModxKit\Testbench\Environment\TestbenchKernel;
use ModxKit\Testbench\Package\PackageDefinition;
use ModxKit\Testbench\TestCase;
use PDO;
use SampleExtra\Model\SampleItem;

/**
 * The base of the runs {@see \ModxKit\Testbench\Tests\Integration\Isolation\NestedRunsTest} starts as
 * child PHPUnit processes. Their names do not end in `Test`, so that an ordinary run passes them by.
 */
abstract class RunCase extends TestCase
{
    public const DIRTY = 'dirty';

    protected const EXTRA_TABLE = 'smp_sample_items';

    protected static function sampleExtra(): PackageDefinition
    {
        $fixture = dirname(__DIR__, 3) . '/Fixtures/SampleExtra/';

        return PackageDefinition::make('sampleextra')
            ->corePath($fixture)
            ->model('SampleExtra\\Model', $fixture . 'src/', 'smp_', 'SampleExtra\\')
            ->tables(SampleItem::class);
    }

    /** By a connection of its own: it works in the hooks of the class too, where there is no core yet. */
    protected static function dirtyTheSettings(): void
    {
        self::setSiteName(self::DIRTY);
    }

    protected static function cleanTheSettings(): void
    {
        self::setSiteName('MODX Revolution');
    }

    protected function settingsAreDirty(): bool
    {
        return $this->modx->getObject(modSystemSetting::class, ['key' => 'site_name'])?->get('value') === self::DIRTY;
    }

    protected function assertSettingsAreClean(): void
    {
        self::assertNotSame(self::DIRTY, $this->modx->getOption('site_name'), 'The core has read a dirty setting.');
        self::assertNotSame(
            self::DIRTY,
            $this->modx->getObject(modSystemSetting::class, ['key' => 'site_name'])?->get('value'),
            'The database is dirty.'
        );
    }

    /** @return array<mixed> */
    protected static function tablesOfTheExtra(): array
    {
        $statement = self::connect()->query("SHOW TABLES LIKE 'smp\\_%'");
        self::assertNotFalse($statement);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function setSiteName(string $name): void
    {
        $table = TestbenchKernel::instance()->config()->database->prefix . 'system_settings';
        self::assertSame(1, self::connect()->exec("UPDATE `{$table}` SET `value` = '{$name}' WHERE `key` = 'site_name'"));
    }

    private static function connect(): PDO
    {
        $database = TestbenchKernel::instance()->config()->database;

        return new PDO($database->dsn(), $database->user, $database->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
