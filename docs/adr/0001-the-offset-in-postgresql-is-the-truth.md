# 1. The offset in PostgreSQL is the truth, and it moves after the sync

## Context

A client that comes back asks one question: how many bytes do you have? If the answer is too high, the file gets a hole that nobody notices. If it is too low, bytes are sent twice, which is only slow. The bytes are in a file and everything else about an upload is in PostgreSQL, and a crash can come between any two steps.

## Decision

`uploads.stored` is the only offset. For each piece the order is: write the bytes, `fsync`, then `UPDATE uploads SET stored`. PostgreSQL syncs its own commit.

- What lies in the file behind the offset does not count. The next request writes over it, at the offset, never by appending.
- A piece is 1 MB. Bytes of a slow or silent client are stored after half a second, even if the piece is not full.
- When a request breaks, everything that arrived is stored first. Only a request with a checksum keeps nothing, because the protocol wants it whole or not at all.

## Alternatives

- **The size of the file is the offset.** One place less, and simple. But after a power cut a file can have its new size without its new content, and a full disk or an older request can leave bytes that were never confirmed. The size also cannot say who may write.
- **Record first, then write.** A crash in between leaves an offset without bytes: the one mistake that must not happen.
- **No `fsync`.** Killing the process would lose nothing, since the system still has the bytes. A power cut would. The benchmark in the README shows the price.
- **`fsync` once at the end of a request.** Faster, but a crash of the server would lose the whole request, and that can be hours of sending.

## Consequences

- After a crash at any step, the offset is at or below what is on the disk. At most one piece is sent again, and it was never confirmed.
- Every piece costs one sync, two small statements and one commit. With pieces much smaller than 1 MB that dominates.
- PHP can sync a file but not a directory. On Linux, a power cut right after the creation could lose the name of a new file, although its row exists. Such an upload answers `410`, and the client starts again. No wrong file comes out of it.
