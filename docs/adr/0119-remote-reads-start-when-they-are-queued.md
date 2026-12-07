# Remote reads start when they are queued

A deferred remote read used to go out only when its include level settled, after the level's local queries, so the owner's time added to the database's. The HTTP transport now starts each read as the remote provider queues it, through the bundle's optional `StartsRemoteReadsInterface`, and the include walk ticks it between steps through `ProgressesDeferredInterface`, because Symfony's client only connects, sends and reads while something streams it. A started read's `timeout` and `max_duration` count from when the level settles and the request starts waiting, the point the read used to be sent, so a long local level never fails a read the owner answered in time.

## Considered options

- A change to core's `RemoteTransportInterface`. It is list in, list out and shared with Laravel; starting early is an optimisation of one transport, so a transport that can do it opts in and every other one keeps today's path.
- Leaving `max_duration` to the client. curl counts it from the first tick, so local work longer than the limit failed a read whose answer was already waiting.
