<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/** Ends everything at a chosen step. */
final class PowerSwitch
{
    private int $stepsLeft = PHP_INT_MAX;

    public function cutAtStep(int $number): void
    {
        $this->stepsLeft = $number;
    }

    public function on(): void
    {
        $this->stepsLeft = PHP_INT_MAX;
    }

    public function step(string $name): void
    {
        if (--$this->stepsLeft === 0) {
            throw new RuntimeException("The power went at '{$name}'");
        }
    }
}
