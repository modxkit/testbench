<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Isolation\Sample;

/**
 * The marks of the whole database at one moment.
 *
 * @internal
 */
final readonly class DatabaseMark
{
    /**
     * @param array<string, TableMark> $tables
     * @param list<string>             $views
     * @param list<string>             $triggers
     * @param string|null              $fault    why the counters cannot be believed at this moment; null — they count everything
     */
    public function __construct(
        public array $tables,
        public array $views,
        public array $triggers,
        public ?string $fault,
    ) {
    }

    /**
     * The tables of the sample written to after the mark `$sample` was taken.
     *
     * @return list<string>|null null — a table is gone, recreated or altered: putting rows back is not enough
     */
    public function touchedSince(self $sample): ?array
    {
        $touched = [];

        foreach ($sample->tables as $name => $was) {
            $now = $this->tables[$name] ?? null;

            if ($now === null || !$now->continues($was)) {
                return null;
            }

            if (!$now->sameAs($was)) {
                $touched[] = $name;
            }
        }

        return $touched;
    }

    /** @return list<string> */
    public function addedSince(self $sample): array
    {
        return array_keys(array_diff_key($this->tables, $sample->tables));
    }

    /**
     * The database equals the sample `$sample` again, and since the mark `$before` nobody but the
     * restore itself has written to it.
     *
     * @param array<string, int> $written the writes of the restore, per table
     */
    public function isRestored(self $sample, self $before, array $written): bool
    {
        if ($this->fault !== null || $this->views !== [] || $this->triggers !== [] || $this->addedSince($sample) !== []) {
            return false;
        }

        foreach ($sample->tables as $name => $was) {
            $now = $this->tables[$name] ?? null;
            $then = $before->tables[$name] ?? null;

            if ($now === null
                || $then === null
                || !$now->continues($was)
                || $now->autoIncrement !== $was->autoIncrement
                || $now->writes !== $then->writes + ($written[$name] ?? 0)
            ) {
                return false;
            }
        }

        return true;
    }
}
