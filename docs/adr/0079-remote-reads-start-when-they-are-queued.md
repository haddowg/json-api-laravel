# Remote reads start when they are queued

An include level's remote reads used to go out in one `Http::pool()` when the level settled, after every local step of the level had run, so a request paid for its local queries and its slowest owner one after the other. The HTTP transport now starts each read as the remote provider queues it, on a curl multi handle of its own, and the batcher polls the provider after every step of the level, which ticks that handle. The answers are read when the level settles. Core's `RemoteTransportInterface` stays list-in, list-out: starting early is an adapter interface, `StartsRemoteReadsInterface`, that the HTTP transport and the owner router implement, and `PollsDeferredInterface`, beside `DefersBatchesInterface`, is how the batcher reaches the provider between steps. A transport without it, the in-process one included, gets the level's reads in one `send()` at settle as before.

curl moves a transfer only inside a tick and checks a transfer's timeout before it reads what arrived, so a local step longer than an owner's `timeout` can time out a read whose answer is already waiting. A read that timed out by the time the level settles is sent again with the owner's full timeouts. Only curl's timeout (error 28) is retried. A refused or failed connection answers status `0` as before.

## Considered options

- Ticking with Guzzle's default `select_timeout` of one second. A tick waits for socket activity, so a poll between local steps would block for up to a second while an owner works. The handle never blocks in a tick, and the settle waits in a loop that sleeps a millisecond between ticks instead.
- Dropping curl's per-owner timeouts on an early read and timing it from the settle. The connect timeout depends on curl's connection state, which the Http client doesn't expose, so the transport could not tell a slow connection from a slow answer.
- A promise in `RemoteTransportInterface` itself. Core and the bundle would need the change together, and core's in-process transport has nothing to start early.
