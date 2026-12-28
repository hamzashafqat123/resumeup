# 4. Received is not finished

## Context

After the last byte three things are left: check the file, show it to others, and tell the rest of the application, once. The process can die between any two of them. The client may never see the answer and send the last request again, or never come back.

## Decision

The states are `open`, `received`, `finished` and `gone`.

- The last piece sets `received` in the same statement as the last offset. Nobody is shown this state as complete.
- `Finisher` then reads the whole file from the disk and computes its SHA-256. If its length and, if the client sent one, its checksum are right, one commit sets `finished` **and** inserts the event. Otherwise the upload is `gone`, its file is deleted, and the client gets a `460`.
- Anybody may call the finisher, any number of times: the last PATCH, a `HEAD`, a repeated PATCH, and the worker if nobody else came. The lock and the state let only the first one through.
- Events are rows with a unique `upload_id`. A worker takes one with `FOR UPDATE SKIP LOCKED`, and the effect of the handler and the mark "delivered" are one commit.

The client sends the total checksum in the metadata, as `sha256` with 64 hexadecimal digits. The protocol has no place for it, so this is an addition of this project. Clients that do not know it lose nothing.

## Alternatives

- **Finish in the last PATCH only.** Fails when the process dies after the last byte.
- **Compute the checksum while the bytes go by.** No second reading, but its state would have to survive every break, and it would say nothing about the file that is on the disk.
- **Put a job into a queue after the commit.** Between the commit and the queue, the process can die. Then nobody hears about the file.

## Consequences

- The last request takes as long as reading the file once. The benchmark has the number. If the client gives up waiting, the check goes on or is started again by the next one who asks.
- "Once" holds for effects in this PostgreSQL. A handler that sends an e-mail or calls another service can be repeated after a crash, and should use the event id to notice.
- A client may delete a finished upload before its event is delivered. The event still comes, and the file is gone.
