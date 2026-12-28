# 3. The web server is part of the application

## Context

The promise is that bytes which arrived before a break are kept. In an ordinary PHP setup that is not up to the application, because the web server and PHP itself stand between it and the network. I measured it on Windows with PHP 8.3.37 and nginx 1.30.9: a PATCH announces 5 MB, sends 1,000,000 bytes, and breaks.

| Setup | Bytes that the script got |
|---|---|
| `php -S` | 0, the script never ran |
| nginx and FastCGI, default settings | 0, nginx waits for the whole request first |
| nginx and FastCGI, `fastcgi_request_buffering off` | 999,424 |
| the same, but only 7 of 50 bytes were sent | 0 |

The third row looks good, and the fourth shows what is wrong with it. PHP reads the body in blocks of up to 16 KB, and when the connection breaks inside a block, that block is dropped. 999,424 is 61 whole blocks. A client whose connection breaks after less than 16 KB each time would never get anywhere. PHP-FPM shares this code with the `php-cgi` that I measured ([`fcgi_read`](https://github.com/php/php-src/blob/PHP-8.3/main/fastcgi.c)); I did not run PHP-FPM itself.

Two more costs of the usual way: `php://input` copies the body to a temporary file while it is read, and every upload occupies one PHP process for as long as it takes.

## Decision

`php artisan uploads:serve` is a web server in one PHP process, built on [amphp/http-server](https://github.com/amphp/http-server). It gives the application each byte as it arrives, and all of them after a break. Each request is a fiber, so a slow upload costs memory for one piece and no process. The demo, the tests and Docker use the same server. Requests that are not uploads go through Laravel in the same process.

## Alternatives

- **PHP-FPM behind nginx with buffering off.** Everybody knows how to run it. It loses the last block of every break and needs one worker per upload. The same routes exist in Laravel, so it can be used this way, and the offset is still right. It only keeps less.
- **FrankenPHP, Swoole or RoadRunner.** They may do better. I did not measure them, and two of them are not available for PHP on Windows, where this project is developed.
- **A small server in Go in front.** tusd is one, and for real use it is the sensible choice.

## Consequences

- Breaking at any byte keeps every byte. A test does it for each position.
- One process means one core. While it syncs, hashes a block or waits for PostgreSQL, all its uploads wait. The hash of a finished file is computed in blocks of 1 MB with a pause after each.
- The application stays in memory between requests, so state must not leak from one to the next. The core classes are all `readonly`.
- `post_max_size` and `max_execution_time` do not apply here. The limits are those of the application.
- A proxy in front must not buffer requests. What it drops when a connection breaks is lost, whatever this server does.
