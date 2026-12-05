<?php

declare(strict_types=1);

namespace UpsGuard;

/** Time source. Replaced by a fake clock in the unit tests. */
class Clock
{
    public function now(): int
    {
        return time();
    }

    public function sleep(int $seconds): void
    {
        if ($seconds > 0) {
            sleep($seconds);
        }
    }
}
