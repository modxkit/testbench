<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Isolation;

use MODX\Revolution\modX;
use ModxKit\Testbench\Isolation\Sample\SampleToken;

/**
 * A test of `RefreshesChangedTables` in a separate PHPUnit process: the full restore, plus the token
 * around it. Without the token nobody would learn of a test that has died: neither the parent, whose
 * run goes on, nor the next run.
 *
 * @internal
 */
final class SeparateProcessIsolation implements IsolationStrategy
{
    private bool $raisedHere = false;

    public function __construct(
        private readonly SnapshotIsolation $full,
        private readonly SampleToken $token,
    ) {
    }

    public function begin(modX $modx): void
    {
        $this->full->begin($modx);

        // Raised already when the parent has a sample of its own: then it is the parent's to lower.
        if (!$this->token->isRaised()) {
            $this->token->raise();
            $this->raisedHere = true;
        }
    }

    public function end(modX $modx): void
    {
        $this->full->end($modx);

        if ($this->raisedHere) {
            $this->token->lower();
        }
    }
}
