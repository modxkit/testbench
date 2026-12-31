<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Isolation\Sample;

/**
 * What the server says about one table: enough to tell that somebody touched it without reading its
 * rows.
 *
 * @internal
 */
final readonly class TableMark
{
    /**
     * @param string $createdAt     creation time, UTC, to the second: any `ALTER` changes it, `TRUNCATE` does not
     * @param string $space         the InnoDB file number of the table: `TRUNCATE` and a recreation change it
     * @param int    $autoIncrement the next number; 1 for a table without a counter as well
     * @param int    $writes        row writes of every connection, rolled back ones included
     * @param string $writeTime     the time those writes took, in picoseconds: it gives away a counter that was
     *                              reset and ran up to the same number again
     */
    public function __construct(
        public string $engine,
        public string $createdAt,
        public string $space,
        public int $autoIncrement,
        public int $writes,
        public string $writeTime,
    ) {
    }

    /** The same table with the same definition, and its write counter has not been reset since. */
    public function continues(self $earlier): bool
    {
        return $this->createdAt === $earlier->createdAt
            && $this->space === $earlier->space
            && ($this->writes > $earlier->writes || $this->writesSameAs($earlier));
    }

    public function sameAs(self $other): bool
    {
        return $this->writesSameAs($other) && $this->autoIncrement === $other->autoIncrement;
    }

    private function writesSameAs(self $other): bool
    {
        return $this->writes === $other->writes && $this->writeTime === $other->writeTime;
    }
}
