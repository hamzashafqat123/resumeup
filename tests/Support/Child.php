<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

/** An operating system process that runs task.php. */
final class Child
{
    private readonly Process $process;

    private readonly string $gate;

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, string>  $environment
     */
    public function __construct(array $task, array $environment)
    {
        $this->gate = sys_get_temp_dir().DIRECTORY_SEPARATOR.'resumeup-gate-'.bin2hex(random_bytes(6));
        $this->process = new Process(
            [PHP_BINARY, __DIR__.'/task.php'],
            env: $environment,
            input: json_encode($task + ['gate' => $this->gate], JSON_THROW_ON_ERROR),
            timeout: 900,
        );
        $this->process->start();
    }

    /** @return list<mixed> everything that the process has said so far, one JSON document for each line */
    public function said(): array
    {
        $this->process->isRunning(); // reads new output
        $output = $this->process->getOutput();
        $lines = explode("\n", substr($output, 0, (int) strrpos("\n".$output, "\n")));

        return array_map(
            fn (string $line): mixed => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter($lines, fn (string $line): bool => $line !== '')),
        );
    }

    /** Whether it has reached the step where it was told to stop. */
    public function hasStopped(): bool
    {
        Assert::assertTrue($this->process->isRunning() || $this->hasSaid('stopped'), 'The process ended early: '.$this->process->getErrorOutput().$this->process->getOutput());

        return $this->hasSaid('stopped');
    }

    public function hasSaid(string $step): bool
    {
        return in_array($step, $this->said(), true);
    }

    public function hasEnded(): bool
    {
        return ! $this->process->isRunning();
    }

    /** Lets it go on after it has stopped. */
    public function goOn(): void
    {
        touch($this->gate);
    }

    /** Waits for the end, and returns the last thing it said. */
    public function result(): mixed
    {
        Assert::assertSame(0, $this->process->wait(), $this->process->getErrorOutput().$this->process->getOutput());
        $said = $this->said();
        $this->kill();

        return end($said);
    }

    /** SIGKILL, or its Windows equivalent: the process gets no chance to clean up. */
    public function kill(): void
    {
        if ($this->process->isRunning()) {
            $this->process->signal(9);
            $this->process->wait();
        }
        is_file($this->gate) && unlink($this->gate);
    }
}
