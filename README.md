# ResumeUp

A resumable upload service in Laravel and PostgreSQL. An upload that breaks at any byte, on either side, goes on where it stopped, and the file that arrives is the file that was sent.

[![CI](https://github.com/hamzashafqat123/resumeup/actions/workflows/ci.yml/badge.svg)](https://github.com/hamzashafqat123/resumeup/actions/workflows/ci.yml) [![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

![Demo page: the connection was cut, then the server was killed, and the upload can go on](docs/screenshot.jpg)

*The connection was cut once, and then the server was killed in the middle of a write. The coral cell was on the disk but not confirmed, so it will be sent again.*

This is a reference implementation of one problem. It has never stored anybody's real files.

## What it does

- Speaks [tus 1.0](https://tus.io/protocols/resumable-upload), the open protocol for resumable uploads, so existing clients work.
- Keeps every byte that arrived before a connection broke, and tells the client where to go on.
- Lets a client that reconnects take over from its own dead request at once, without a timeout.
- Checks the whole file at the end, against a SHA-256 from the client if there is one, and announces it once.
- Limits size, disk space and open uploads per client, and removes uploads that were left behind.

**The guarantee:** an upload that breaks at any byte, on either side, continues where it stopped, and the finished file is byte for byte what the client sent. A file never appears as finished before it is complete and checked.

## Why it's interesting

- **One place says how much is stored.** The offset in PostgreSQL moves only after the bytes are synced to disk. Everything behind it does not count. The core is [`Receiver.php`](app/Uploads/Receiver.php).
- **A dead request holds nothing.** The newest request owns the upload, and each write checks that under a lock which the operating system frees when a process dies. No lease, no guessed timeout.
- **PHP's usual web servers lose the bytes that matter here.** I measured it: `php -S` and nginx with its default settings keep nothing of a broken request, and FastCGI drops its last block of up to 16 KB. So the web server is part of the application. See [ADR 3](docs/adr/0003-the-web-server-is-part-of-the-application.md).
- **Received is not finished.** The process may die after the last byte, or the answer may get lost. Whoever comes next finishes the file, and it is still announced once.

## Architecture

```mermaid
flowchart LR
    C[tus client] -- "PATCH, HEAD ..." --> S
    subgraph S[Upload server, one PHP process]
        direction TB
        T[Protocol] --> R[Receiver]
        T --> F[Finisher]
        O[Laravel: API, demo, docs]
    end
    R -- "1. write and sync a piece" --> D[(Files)]
    R -- "2. move the offset" --> P[(PostgreSQL)]
    F -- "read and hash" --> D
    F -- "finished and event, one commit" --> P
    W[Worker] -- "announce, finish, clean" --> P
    W --> D
```

| Part | Role |
|---|---|
| [`app/Uploads`](app/Uploads) | The core. `Receiver` stores bytes, `Ledger` is the SQL, `LocalDisk` the files and locks, `Finisher` checks, `Cleaner` removes, `Announcer` empties the outbox. |
| [`app/Tus`](app/Tus) | The protocol: headers in, headers out. |
| [`app/Server`](app/Server) | The web server, on amphp. Uploads run side by side in fibers, and everything else goes through Laravel. |
| [`database/migrations`](database/migrations) | The tables, in SQL. |
| [`app/Demo`](app/Demo) | The slow disk and the kill button of the demo page. |
| [`scripts/LocalPostgres.php`](scripts/LocalPostgres.php) | Runs a real PostgreSQL 16 as a child process on Windows. |

More detail: [design notes](docs/DESIGN.md) and the decision records on [the offset](docs/adr/0001-the-offset-in-postgresql-is-the-truth.md), [taking over](docs/adr/0002-the-newest-request-wins-at-once.md), [the web server](docs/adr/0003-the-web-server-is-part-of-the-application.md) and [finishing](docs/adr/0004-received-is-not-finished.md).

### What is supported of tus 1.0

| Part | Supported |
|---|---|
| Core: `OPTIONS`, `HEAD`, `PATCH`, `X-HTTP-Method-Override` | Yes |
| Creation | Yes, with `Upload-Metadata`. Not `Upload-Defer-Length`: the length must be known |
| Expiration | Yes |
| Checksum | Yes, `sha1`, `sha256` and `md5`. Not as a trailer |
| Termination | Yes |
| Creation with upload | No, the client sends a PATCH next |
| Concatenation | No. Joined uploads need a second kind of file, and joining twice must not make two files. That is a project of its own |

The metadata key `sha256`, with 64 hexadecimal digits, is an addition of this project: the finished file must have that checksum. There are no CORS headers, so browsers can upload only from a page on the same host.

## How I know it works

117 tests run against a real PostgreSQL 16 and real files, not mocks. Clients that break off are plain sockets, and processes that die are killed by the operating system.

| Test | What it shows |
|---|---|
| [`BrokenConnectionTest`](tests/BrokenConnectionTest.php) | The connection breaks after each byte of a small upload, and at random places of larger ones. No byte that arrived is sent again. A 96 MB upload with a memory limit of 40 MB, requests in every form that HTTP allows, silent and slow clients |
| [`CrashTest`](tests/CrashTest.php) | An upload has 31 steps: every lock, write, sync, statement and commit. The process is killed at each of them, and in a second test the power goes at each of them. Then the client resumes. The whole server is killed in the middle of an upload, five times, and PostgreSQL drops all connections |
| [`TakeoverTest`](tests/TakeoverTest.php) | A new request takes over from one that hangs, in one server and across two. An old request is held between its check, write, sync and record while a newer one arrives. A process dies with the lock in its hand. Three processes fight for one upload, and every recorded step is the work of one of them |
| [`FinishTest`](tests/FinishTest.php) | One event, although the last request is sent again, two processes finish at once, or the worker dies. A damaged or shortened file never appears |
| [`RandomHistoryTest`](tests/RandomHistoryTest.php) | 40 histories of 60 random requests, right and wrong ones, are compared with a model of the protocol after each step |
| [`OfficialClientTest`](tests/OfficialClientTest.php) | tus-js-client uploads through a proxy that cuts the connection at least six times, once during the creation. It also sends chunks, stops and continues, and deletes |
| [`ProtocolTest`](tests/ProtocolTest.php), [`LimitsTest`](tests/LimitsTest.php), [`DemoTest`](tests/DemoTest.php) | The wording of the specification, a full disk, expiry next to a slow upload, two creations for the last free place, and the kill button |

No test depends on speed: processes are held at a named step until the test lets them go. The tests of broken connections, crashes, takeovers, limits and finishing, and the random histories, passed ten times in a row on Linux while other programs kept the laptop busy. On Windows, the crash, takeover, limit and finish tests passed in nine of ten runs. In the other one Windows ran out of memory and ended the PostgreSQL of the tests, and all tests after that failed. The tests with child processes passed once more with random pauses of up to 0.05 seconds at each step (`TEST_PAUSES=1`). Linux was Ubuntu under WSL with its PHP 8.5, without Node.js, so tus-js-client was tested on Windows only.

I also broke the code on purpose, one rule at a time, with [`scripts/mutate.php`](scripts/mutate.php). For each change it runs the tests above, except those of the official client and the demo, until one fails, and then 15 random histories:

| Change | First test that failed | Random histories |
|---|---|---|
| Store: write without the lock | TakeoverTest: a write in progress is never mixed with that of a newer request (between the check and the write) | passed |
| Store: do not check that the claim still holds | TakeoverTest: a new request takes over from one that hangs | passed |
| Store: record the offset before the write | FinishTest: nobody is told that a file is complete before it is checked | passed |
| Store: do not sync before recording | CrashTest: a process killed at any step loses no confirmed byte (step 9, before record) | passed |
| Store: record for whoever asks, not only for the newest writer | TakeoverTest: a write in progress is never mixed with that of a newer request (between the check and the write) | passed |
| Take over: only if nobody else has the upload | FinishTest: nobody is told that a file is complete before it is checked | failed |
| Broken request: throw away its last bytes | LimitsTest: the cleaner does not wait for a dead request | failed |
| Silent request: do not store until more comes | LimitsTest: the cleaner leaves an upload alone while a request lives | passed |
| Silent request: forget the read that is under way | LimitsTest: the cleaner leaves an upload alone while a request lives | passed |
| Length: do not notice bytes past the end | ProtocolTest: more bytes than announced are refused | failed |
| Checksum: do not compare | ProtocolTest: a checksum covers the whole request or nothing is stored | failed |
| Checksum: count pieces before the end | ProtocolTest: a checksum covers the whole request or nothing is stored | failed |
| Finish: do not compare the total checksum | FinishTest: a file that does not match the total checksum never appears | passed |
| Finish: do not check the length on the disk | FinishTest: the check reads the file and not only what went by | passed |
| Finish: tell HEAD that the file is complete before it is checked | FinishTest: nobody is told that a file is complete before it is checked | passed |
| Finish: write the event after the commit | CrashTest: a process killed at any step loses no confirmed byte (step 31, after commit) | passed |
| Finish: leave uploads alone whose request died | FinishTest: two processes that finish the same upload write one event | passed |
| Announce: mark the event outside of the transaction | FinishTest: a worker that dies announces nothing twice (before its commit) | passed |
| Clean: remove uploads that are being written | LimitsTest: the cleaner leaves an upload alone while a request lives | passed |
| Clean: do not count new bytes as a sign of life | LimitsTest: an upload expires when nothing is stored for long enough | passed |
| Limits: count without waiting for others | LimitsTest: two uploads at the same moment cannot share the last place | passed |
| Limits: forget the space that open uploads still need | LimitsTest: the disk space of all unfinished uploads is counted | passed |

Without the sync, the simulated power cut also leaves a finished file with wrong bytes; I ran that test alone to be sure.

The change to the length check was not noticed at first. A shortened file was only tested together with a checksum from the client, which hides the missing check. There is a case without one now. Running everything again and again found two mistakes in the test of the three fighting processes. It could hang on Linux, because nobody read the output of a process that held the lock, and one process could be done before the others began. Both are fixed.

## Benchmark

`php bench/run.php` on an Intel i5-8250U laptop (4 cores, 8 threads) with 8 GB RAM, Windows 11, PHP 8.3 and PostgreSQL 16. Other programs were busy at the same time, so treat this as a rough guide. The table shows the median of 5, with the slowest and fastest in brackets, from the second of two runs.

**The cost of a sync.** 128 MB are stored in one process, without HTTP and without the final check. PostgreSQL syncs its commits in both columns:

| Piece | Every piece synced | Without `fsync` of the file |
|---|---|---|
| 64 KB | 15 MB/s (9 to 19) | 37 MB/s (25 to 38) |
| 256 KB | 36 MB/s (18 to 41) | 92 MB/s (79 to 146) |
| **1 MB**, the default | 62 MB/s (27 to 101) | 277 MB/s (219 to 398) |
| 4 MB | 163 MB/s (149 to 195) | 378 MB/s (343 to 406) |

**Over HTTP**, 128 MB from the first byte to the last answer, which includes reading the whole file again for the final check:

| Size of each PATCH | Throughput |
|---|---|
| 1 MB | 23 MB/s (18 to 28) |
| 8 MB | 25 MB/s (24 to 32) |
| 32 MB | 27 MB/s (23 to 31) |
| 128 MB | 38 MB/s (36 to 38) |

| Question | Answer |
|---|---|
| Speed of the final check | 89 MB/s, one measurement. A file of 1 GB takes about 11 seconds |
| Peak memory of the server after one upload | 51 MB when idle, 56 MB after 8 MB, 56 MB after 512 MB |
| Coming back after a cut, 100 times | `HEAD` 17 ms (2 to 26). With one more byte stored 39 ms (10 to 52) |
| Uploads of 32 MB at once, all together | One: 31 MB/s (30 to 38). Four: 33 (32 to 34). Eight: 32 (31 to 34) |

- **Syncing is the largest cost of storing.** At the default piece size it made storing three to four times slower. Larger pieces would be faster, but then more is sent again after a crash, and each running upload needs more memory.
- **More uploads at once are not faster in total.** One process does all the work.
- Memory does not grow with the file.
- The first run differed a lot in places. With syncing it stored 57 MB/s at 1 MB and 59 at 4 MB, eight uploads at once reached 17 MB/s together, and `HEAD` took 4 ms. Over HTTP it gave 26, 31, 27 and 23 MB/s from top to bottom, so the size of a request matters less than the noise on this laptop.

## Tech stack

PHP 8.3, Laravel 13, amphp/http-server 3, PostgreSQL 16, tus-js-client (demo page and tests), PHPUnit, PHPStan, Pint, Docker, GitHub Actions.

## API overview

| Method | Path | Purpose |
|---|---|---|
| OPTIONS | `/api/uploads` | Version, extensions and limits |
| POST | `/api/uploads` | Create an upload with `Upload-Length` |
| HEAD | `/api/uploads/{id}` | The offset |
| PATCH | `/api/uploads/{id}` | Send bytes from `Upload-Offset` on |
| DELETE | `/api/uploads/{id}` | Remove the upload and its file |
| GET | `/api/uploads/{id}` | State, offset, name and SHA-256 as JSON |
| GET | `/api/uploads/{id}/content` | The file. `409` until it is finished |
| GET | `/api/files` | The last 20 files that the worker announced |
| GET | `/health` | Not `200` if the database does not answer |

Errors are problem details (RFC 9457). The reference of the JSON part is at `/docs/api`; the rest is the tus specification.

## Run locally

Needs Windows, PHP 8.3 with `pdo_pgsql`, `curl`, `mbstring`, `openssl` and `zip`, and Composer. No Docker and no installed PostgreSQL.

```powershell
composer install
php scripts/demo.php
```

Open http://127.0.0.1:8306. The first run downloads PostgreSQL 16 (24 MB, about 100 MB unpacked) into `.local` in this folder and checks its checksum. Ctrl+C stops the server, the worker and PostgreSQL. The data is kept for the next start; delete `.local/demo` and `storage/uploads` to begin again.

To upload a file by hand, with the demo running:

```powershell
$server = "http://127.0.0.1:8306"
$length = (Get-Item composer.lock).Length
$created = Invoke-WebRequest $server/api/uploads -Method Post -UseBasicParsing -Headers @{ "Tus-Resumable" = "1.0.0"; "Upload-Length" = "$length" }
$upload = $server + $created.Headers.Location
curl.exe -sS -i -X PATCH $upload -H "Tus-Resumable: 1.0.0" -H "Upload-Offset: 0" -H "Content-Type: application/offset+octet-stream" --data-binary "@composer.lock"
Invoke-RestMethod $upload
(Get-FileHash composer.lock).Hash
```

On Linux or macOS, set `DB_URL` to a PostgreSQL 16 server first, as in [`.env.example`](.env.example). Without the demo, the two processes are `php artisan uploads:serve` and `php artisan uploads:work`.

## Run tests

```powershell
npm ci
composer test
composer lint
composer analyse
```

`npm ci` gets tus-js-client for four of the tests. Without Node.js 18 or later they are skipped, and the output says so. The tests take five to twelve minutes, depending on what else is running, on the laptop above. They start the same local PostgreSQL and stop it at the end. To use another server, set `RESUMEUP_TEST_DB_URL` first. CI does that with a `postgres:16` container. Each test uses a schema and a directory of its own and removes them.

`composer mutate` breaks the code on purpose, as described above, and takes one to two hours. `composer bench` takes about ten minutes.

## Run with Docker

```powershell
docker compose up --build
```

This starts PostgreSQL 16, the server and the worker at http://localhost:8306. I have no Docker on my laptop, so this part is tested only in CI, where the server and PostgreSQL are also killed in the middle of an upload.

## Limits

- **No sign-in.** Whoever knows the id of an upload can continue, read or delete it. Ids have 128 random bits, but the list at `/api/files` shows those of announced files to everybody. The server listens on 127.0.0.1 only.
- **One machine with a local disk.** `flock` and `fsync` cannot be trusted on network drives.
- **One process.** While it syncs, hashes a block or waits for PostgreSQL, all uploads wait. The benchmark shows what that means.
- **The last request reads the whole file again**, so for a very large file its answer takes a while.
- **A PATCH with a checksum is all or nothing.** The protocol wants it so. If it breaks, its bytes are sent again, so clients should send such requests in chunks.
- **Clients behind one address share the limit of open uploads**, because there are no users.
- **A proxy in front must not buffer requests**, and what it drops at a break is lost.
- **"Announced once" holds for this PostgreSQL.** A handler that calls another service may repeat the call after a crash.
- **PHP cannot sync a directory.** After a power cut right behind the creation, an upload can answer `410`, and the client starts again.
- **Power cuts are simulated** by a disk that forgets everything that was not synced. I did not pull a plug.

## Prior art

- The [tus protocol 1.0](https://tus.io/protocols/resumable-upload). I read the whole specification, and the tests follow its wording.
- [tusd](https://github.com/tus/tusd), the reference server in Go. I read its README, its documentation on storage, locks and hooks and part of the FAQ, and seven issues, but none of its code. Its page on locks explains the problem of the client that comes back while its old request hangs, and solves it by asking the old request to stop. [#1372](https://github.com/tus/tusd/issues/1372) is about lock files that outlive their process, [#1161](https://github.com/tus/tusd/issues/1161) about a `HEAD` that interrupts a running PATCH, [#697](https://github.com/tus/tusd/issues/697) about appending where writing at an offset is meant, [#1364](https://github.com/tus/tusd/issues/1364) about joining uploads twice, and [#1202](https://github.com/tus/tusd/issues/1202) about deleting a file that is still being processed. What differs here: the offset is in a database and not the size of the file, a new request takes over without asking the old one, a `HEAD` disturbs nobody, and a finished file is checked before it counts as finished. tusd does much more, such as S3, hooks and concatenation, and it is what I would use for real.
- [php-src](https://github.com/php/php-src/blob/PHP-8.3/main/fastcgi.c), to understand why FastCGI loses the last block.
- [tus-js-client](https://github.com/tus/tus-js-client) (MIT) is used unchanged on the demo page and in the tests.

No code was copied from tusd or PHP.

## Project structure

```
app/       Uploads (the core), Tus, Server, Http, Demo
database/  migrations
routes/    api, demo, and the commands for the server and the worker
public/    the demo page's CSS and JavaScript, and tus-js-client
tests/     one file per promise, and Support for processes and broken connections
bench/     the benchmark
scripts/   demo, mutate, smoke test, local PostgreSQL
docs/      DESIGN.md, adr/
```

## What I'd add next

- Sign-in, and limits per user instead of per address.
- The checksum of a finished file in a worker, so that a long check does not hold the last request.
- Object storage behind the `Disk` interface, for more than one machine.

Hamza Shafqat · https://hamza-shafqat.pages.dev
