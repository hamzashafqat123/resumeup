<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Gives names to the moments when the database changes, without a change in the application. */
final class DatabaseSteps
{
    /** @param  Closure(string): void  $step */
    public static function watch(Closure $step): void
    {
        $name = fn (string $sql): ?string => match (true) {
            str_contains($sql, 'SET writer =') => 'claim',
            str_contains($sql, 'SET stored =') => 'record',
            default => null,
        };
        DB::beforeExecuting(function (string $sql) use ($name, $step): void {
            $name($sql) === null || $step('before '.$name($sql));
        });
        // These statements are transactions of their own, so they are committed when they return.
        Event::listen(function (QueryExecuted $query) use ($name, $step): void {
            $name($query->sql) === null || $step('after '.$name($query->sql));
        });
        Event::listen(fn (TransactionCommitting $event) => $step('before commit'));
        Event::listen(fn (TransactionCommitted $event) => $step('after commit'));
    }
}
