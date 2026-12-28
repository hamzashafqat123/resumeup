# 2. The newest request wins, at once

## Context

A phone changes from Wi-Fi to mobile data. Its old connection is dead, but the server does not know: for the server it is a request that sends nothing at the moment. The client connects again and wants to go on. If the old request holds a lock, the client waits for a timeout that somebody guessed. If there is no lock, two requests may write into one file.

## Decision

A PATCH does two things, and they are separate.

1. It **claims** the upload: one `UPDATE` puts its random token into `uploads.writer`, if the offset is right. This never waits for the older request.
2. For each piece it takes the **lock** of the upload, checks that its token is still there, writes, syncs, records and lets go. The lock is an `flock` on a file. It is never held while waiting for the network.

So an old request that hangs holds nothing. If it wakes up, it finds a different token, stores nothing more and gets a `409`. If it is in the middle of a write, the new one waits for that write only. If its process dies there, the operating system frees the lock.

Recording the offset repeats the check: `WHERE writer = ? AND stored = ?`. A `HEAD` claims nothing, so asking for the offset does not disturb a running upload.

## Alternatives

- **One lock for the whole request.** Simple, and usual. Then somebody has to decide when a silent request is dead. The documentation of tusd describes a good answer: a new request asks the holder to stop. It needs a channel between processes, and a holder that can still listen.
- **A lease with an end time in the database.** That is the guessed timeout again, plus clocks.
- **An advisory lock of PostgreSQL instead of `flock`.** It is freed when the connection ends, and that is not always when the process ends. The file lock is where the bytes are.

## Consequences

- Taking over costs one statement, whatever the old request does.
- Two healthy clients that send the same upload push each other out. The file stays whole and the offset only grows, but they waste traffic. In the test where three writers retry without any pause, most requests store nothing. Real clients wait before they try again.
- `flock` works on one machine with a local disk. Several servers on different machines would need the bytes elsewhere, see the [design notes](../DESIGN.md#at-100-times-the-traffic).
