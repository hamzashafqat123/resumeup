<?php

declare(strict_types=1);

/*
 * Breaks one rule at a time and runs the tests, to show that they notice. Every file is put back afterwards.
 * If this script is killed, the next run puts the files back first.
 *
 *   php scripts/mutate.php          all of them, one to two hours
 *   php scripts/mutate.php 4 7      only numbers 4 and 7
 */

use Symfony\Component\Process\Process;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

const RECEIVER = 'app/Uploads/Receiver.php';
const LEDGER = 'app/Uploads/Ledger.php';
const DISK = 'app/Uploads/LocalDisk.php';
const FINISHER = 'app/Uploads/Finisher.php';
const CLEANER = 'app/Uploads/Cleaner.php';
const ANNOUNCER = 'app/Uploads/Announcer.php';
const PROTOCOL = 'app/Tus/Protocol.php';
const BODY = 'app/Server/ArrivingBody.php';

/** @var list<array{string, list<array{string, string, string}>}> $mutations  what breaks, and [file, search, replace] */
$mutations = [
    ['Store: write without the lock', [
        [DISK, 'while (! flock($handle, $kind | LOCK_NB)) {', 'while ($kind !== LOCK_EX && ! flock($handle, $kind | LOCK_NB)) {'],
    ]],
    ['Store: do not check that the claim still holds', [
        [RECEIVER, 'if (! $this->ledger->isWriter($id, $writer)) {', 'if (false) {'],
    ]],
    ['Store: record the offset before the write', [
        [RECEIVER, "                \$this->disk->write(\$file, \$offset, \$piece);\n                \$this->record(\$upload->id, \$writer, \$file, \$offset, \$end);", "                \$this->record(\$upload->id, \$writer, \$file, \$offset, \$end);\n                \$this->disk->write(\$file, \$offset, \$piece);"],
    ]],
    ['Store: do not sync before recording', [
        [RECEIVER, '        $this->disk->sync($file);', ''],
    ]],
    ['Store: record for whoever asks, not only for the newest writer', [
        [LEDGER, 'WHERE id = ? AND writer = ? AND stored = ? AND state = \'open\'', 'WHERE id = ? AND ? <> \'\' AND stored = ? AND state = \'open\''],
    ]],
    ['Take over: only if nobody else has the upload', [
        [LEDGER, "WHERE id = ? AND stored = ? AND state = 'open'\n            SQL, [\$writer", "WHERE id = ? AND stored = ? AND state = 'open' AND writer IS NULL\n            SQL, [\$writer"],
    ]],
    ['Broken request: throw away its last bytes', [
        [RECEIVER, "\$isOver = \$bytes === null || \$bytes === '';", "\$isOver = \$bytes === '' || (\$bytes === null && \$body->isComplete());"],
    ]],
    ['Silent request: do not store until more comes', [
        [RECEIVER, "\$waiting === '' ? null : \$this->settings->saveAfter);\n            \$since", "null);\n            \$since"],
    ]],
    ['Silent request: forget the read that is under way', [
        [BODY, "        } catch (CancelledException) {\n", "        } catch (CancelledException) {\n            \$this->pending = null;\n"],
    ]],
    ['Length: do not notice bytes past the end', [
        [RECEIVER, 'if ($left < 0) {', 'if (false) {'],
    ]],
    ['Checksum: do not compare', [
        [RECEIVER, 'if (! hash_equals($checksum->hash, hash_final($hash, true))) {', 'if (false) {'],
    ]],
    ['Checksum: count pieces before the end', [
        [RECEIVER, '$checksum === null'."\n", 'true'."\n"],
    ]],
    ['Finish: do not compare the total checksum', [
        [FINISHER, '$sha256 !== null && hash_equals($upload->expectedSha256 ?? $sha256, $sha256)', '$sha256 !== null'],
    ]],
    ['Finish: do not check the length on the disk', [
        [DISK, 'return $read === $length ? hash_final($hash) : null;', 'return hash_final($hash);'],
    ]],
    ['Finish: tell HEAD that the file is complete before it is checked', [
        [PROTOCOL, 'if ($upload->state === State::Received) {', 'if (false) {'],
    ]],
    ['Finish: write the event after the commit', [
        [LEDGER, "\$this->db->transaction(function () use (\$id, \$sha256): void {\n            \$row = \$this->db->selectOne(", "(function () use (\$id, \$sha256): void {\n            \$row = \$this->db->transaction(fn () => \$this->db->selectOne("],
        [LEDGER, "useReadPdo: false,\n            );", "useReadPdo: false,\n            ));"],
        [LEDGER, "                );\n            }\n        });", "                );\n            }\n        })();"],
    ]],
    ['Finish: leave uploads alone whose request died', [
        [CLEANER, 'foreach ($this->ledger->received() as $id) {', 'foreach ([] as $id) {'],
    ]],
    ['Announce: mark the event outside of the transaction', [
        [ANNOUNCER, 'return $this->db->transaction(function () use ($handler, &$event): bool {', 'return value(function () use ($handler, &$event): bool {'],
    ]],
    ['Clean: remove uploads that are being written', [
        [CLEANER, 'if ($alone === false) {', 'if (false) {'],
        [CLEANER, '$alone?->release();', '$alone && $alone->release();'],
    ]],
    ['Clean: do not count new bytes as a sign of life', [
        [LEDGER, "UPDATE uploads SET writer = ?, expires_at = now() + make_interval(secs => ?)\n", "UPDATE uploads SET writer = ?, expires_at = least(expires_at, now() + make_interval(secs => ?))\n"],
        [LEDGER, '                expires_at = now() + make_interval(secs => ?), changed_at = now()', '                expires_at = least(expires_at, now() + make_interval(secs => ?)), changed_at = now()'],
    ]],
    ['Limits: count without waiting for others', [
        [LEDGER, "            \$this->db->select(\"SELECT pg_advisory_xact_lock(hashtext('uploads.add'))\");\n", ''],
    ]],
    ['Limits: forget the space that open uploads still need', [
        [LEDGER, '$open->promised + $length', '$length'],
    ]],
];

$files = array_values(array_unique(array_merge(...array_map(fn (array $mutation): array => array_column($mutation[1], 0), $mutations))));
$restore = function () use ($files): void {
    foreach ($files as $file) {
        is_file("{$file}.mutation-backup") && rename("{$file}.mutation-backup", $file);
    }
};
$restore();
register_shutdown_function($restore);
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler(fn () => exit(1));
}

/** @return ?string the first test that failed, or null if all passed */
$test = function (string $filter): ?string {
    $process = new Process(
        [PHP_BINARY, 'vendor/bin/phpunit', '--colors=never', '--stop-on-failure', '--stop-on-error', '--filter', $filter],
        env: ['TEST_PATIENCE' => '30', 'TEST_HISTORIES' => '15'], timeout: 3600,
    );
    $process->run();
    $output = $process->getOutput();
    if (! preg_match('/^(OK|Tests:) /m', $output)) {
        throw new RuntimeException("The tests did not run:\n".$output.$process->getErrorOutput());
    }

    return preg_match('/^1\) Tests\\\\(.+?)\s*$/m', $output, $name) === 1 ? $name[1] : null;
};
// The quick ones first.
$chosen = ['/ProtocolTest|LimitsTest|FinishTest/', '/TakeoverTest/', '/CrashTest::(?!test_these_are_all)/', '/BrokenConnectionTest/'];
$random = '/RandomHistoryTest/';

foreach ([...$chosen, $random] as $filter) {
    $failed = $test($filter);
    if ($failed !== null) {
        fwrite(STDERR, "The tests must pass before anything is broken on purpose, but {$failed} fails.\n");
        exit(1);
    }
}
echo "Unchanged code: all tests pass\n";

$wanted = array_map(intval(...), array_slice($argv, 1));
$survivors = 0;
foreach ($mutations as $i => [$name, $edits]) {
    if ($wanted !== [] && ! in_array($i + 1, $wanted, true)) {
        continue;
    }
    foreach ($edits as [$file, $search, $replace]) {
        $code = (string) file_get_contents($file);
        substr_count($code, $search) === 1 || throw new RuntimeException("'{$name}' no longer matches {$file}: {$search}");
        is_file("{$file}.mutation-backup") || copy($file, "{$file}.mutation-backup");
        file_put_contents($file, str_replace($search, $replace, $code));
    }
    $caughtBy = null;
    foreach ($chosen as $filter) {
        $caughtBy ??= $test($filter);
    }
    $history = $test($random);
    $restore();

    printf("%2d. %s\n    %s. Random histories: %s\n", $i + 1, $name, $caughtBy ?? 'NOT NOTICED by the chosen cases', $history === null ? 'passed' : 'failed');
    $survivors += $caughtBy === null && $history === null ? 1 : 0;
}
exit($survivors > 0 ? 1 : 0);
