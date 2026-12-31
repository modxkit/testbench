<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Isolation\Sample;

use ModxKit\Testbench\Environment\TestbenchKernel;
use ModxKit\Testbench\Support\Env;

/**
 * "The database is in work": a file in the environment directory that stays behind when a run is cut
 * short.
 *
 * {@see \ModxKit\Testbench\Isolation\SampleIsolation} raises it before it touches the database and
 * lowers it once the database is clean again. A run killed in between — `exit`, a fatal error,
 * `kill -9` — leaves the file, and the next run brings the baseline back BEFORE the core is booted
 * ({@see TestbenchKernel::prepare()}): afterwards is too late, the core has read its settings already.
 *
 * The token inside tells the run's own children from a later run. A child — the build script of a
 * transport package, a test in a separate process — boots the same environment in the middle of a
 * test, and a restore there would pull the database from under its parent.
 *
 * @internal
 */
final class SampleToken
{
    /** The handshake with the children of the run; not a setting for the consumer. */
    private const VARIABLE = 'MODX_TESTBENCH_SAMPLE_TOKEN';

    /** @var array<string, true> the paths of the tokens raised by this process and not lowered since */
    private static array $raisedHere = [];

    public function __construct(private readonly string $path)
    {
    }

    public function raise(): void
    {
        $token = Env::get(self::VARIABLE) ?? bin2hex(random_bytes(8));
        file_put_contents($this->path, $token);
        Env::publish(self::VARIABLE, $token);
        self::$raisedHere[$this->path] = true;
    }

    public function lower(): void
    {
        unset(self::$raisedHere[$this->path]);

        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function isRaised(): bool
    {
        // Another process may have raised or lowered it since the last look.
        clearstatcache(true, $this->path);

        return is_file($this->path);
    }

    public function isRaisedByThisProcess(): bool
    {
        return isset(self::$raisedHere[$this->path]) && $this->isRaised();
    }

    /** Raised by this very run: by this process or by its parent. */
    public function isRaisedByThisRun(): bool
    {
        return $this->isRaised() && file_get_contents($this->path) === Env::get(self::VARIABLE);
    }
}
