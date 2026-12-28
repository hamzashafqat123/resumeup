# Design notes

## Problem

Large uploads break: phones change networks, laptops go to sleep, servers are restarted. Starting again from zero may mean that the upload never succeeds. Going on needs an answer to "how much do you have?" that is right in every case, and a file that is put together from many requests must be exactly the file that was sent.

## Approach

**One rule for bytes.** The offset in PostgreSQL moves only after the bytes before it are synced. Bytes behind it do not count. See [ADR 1](adr/0001-the-offset-in-postgresql-is-the-truth.md).

**One rule for writers.** The newest request owns the upload, and every write checks this under a lock that is held for that write only. See [ADR 2](adr/0002-the-newest-request-wins-at-once.md).

**A server that keeps what arrives.** Ordinary PHP web servers drop some or all of a broken request. See [ADR 3](adr/0003-the-web-server-is-part-of-the-application.md).

**Two steps at the end.** Received, then checked and announced in one commit. See [ADR 4](adr/0004-received-is-not-finished.md).

**Cleaning.** A request holds a shared lock on the upload's `.use` file for as long as it lives. The cleaner needs this lock alone, does not wait for it, and skips the upload if it cannot get it. A process that dies frees it.

## Data model

```mermaid
erDiagram
    uploads ||--o| events : "when finished"
    events ||--o| files : "delivered"
    uploads {
        text id "128 random bits, also the file name"
        bigint length
        bigint stored "the offset, and the truth"
        text writer "the request that may write"
        text state "open, received, finished, gone"
        text metadata "from the client, only ever text"
        text expected_sha256
        timestamptz expires_at
    }
    events {
        bigint id
        text upload_id "unique"
        timestamptz delivered_at
    }
    files {
        text upload_id "what the application was told"
    }
```

## A connection hangs, and the client comes back

```mermaid
sequenceDiagram
    participant C as Client
    participant S as Server
    participant D as Disk
    participant P as PostgreSQL
    C->>S: PATCH from 0 (request A)
    S->>P: claim: writer = A
    S->>D: write 0 to 1 MB, sync
    S->>P: stored = 1 MB, if the writer is still A
    Note over C,S: the network is gone, A hangs
    C->>S: HEAD
    S-->>C: 1 MB
    C->>S: PATCH from 1 MB (request B)
    S->>P: claim: writer = B
    Note over S: late bytes of A arrive
    S->>P: is the writer still A? No
    Note over S: A ends and has stored nothing more
    S->>D: write the rest, sync
    S->>P: stored = length, state = received
    S->>D: read the file, SHA-256
    S->>P: finished, and the event: one commit
    S-->>C: 204
```

## When things go wrong

| Event | Result |
|---|---|
| The connection breaks | All bytes that reached the server are stored and counted |
| The server dies between write and record | The bytes are in the file but do not count. They are sent again and written over |
| The power goes | The same. Every confirmed byte was synced |
| The server dies after the last byte | The next `HEAD`, PATCH or the worker finishes the file |
| The answer to the last PATCH is lost | The client asks for the offset or sends it again, and gets the same answer. There is one event |
| The answer to the creation is lost | The client creates another upload. The first one expires |
| The disk is full | `507`. What was stored before stays, and the client can go on later |
| PostgreSQL is down | `503`. Nothing is counted, so nothing is lost |
| The file on the disk is damaged before it is finished | Its length or checksum is wrong, and it never appears. A damage that keeps the length is noticed only if the client sent a checksum |

## Trade-offs

- A sync and a commit for each piece make every confirmed byte safe and cost throughput.
- One process handles all uploads. That is cheap for many slow ones and a limit for fast ones.
- Reading the file again at the end doubles the disk traffic, and the hash is about the real file.

## At 100 times the traffic

- **Bytes into object storage.** Each piece would be a part of a multipart upload, and the offset the sum of the recorded parts. `flock` goes away: parts have numbers, so an old writer cannot overwrite a newer one, and the check of the token when recording is enough.
- **Many servers.** With the bytes in shared storage, any server can continue any upload.
- **The check at the end moves to workers.** The client would get a `202` or poll, and a large file would not keep a request open.
- **Limits per user.** Now they are per IP address, since there is no sign-in.
