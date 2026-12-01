# Architecture

## Components

- **CMDqat CLI:** validates its own options, stores new jobs and handles operator queries.
- **SQLite database:** durable job state, output chunks, telemetry, trace events and monitor settings; uses WAL mode.
- **`CMDqatWorker` scheduled task:** launches the CLI's `--worker` entry point at startup or on demand and drains eligible work.
- **`CMDqatMonitor` scheduled task:** invokes `--monitor` once per minute to evaluate due FILE monitors.
- **External child processes:** invoked by the worker, with stdout/stderr captured independently.

## Queue state machine

| State | Meaning |
| --- | --- |
| `F1ST` | Runnable, ahead of normal WAIT and LAST jobs |
| `WAIT` | Runnable, normal priority |
| `SUSP` | Held; not runnable until moved |
| `LAST` | Runnable after F1ST and WAIT |
| `FILE` | Waiting for the file monitor to release it |
| `RUN` | Job execution in progress |
| `KILLING` | Termination requested; pending result |
| `KILLED` | Terminated job, terminal |
| `DONE` | Finished job, terminal; inspect exit code to determine success |
| `UDEL` | User-marked terminal state, eligible for deletion |

The scheduler chooses `F1ST` before `WAIT` before `LAST`, then selects by queue timestamp and ID within the tier. It runs only one job at a time. `ERR` is a reporting filter for `DONE` jobs with nonzero known exit codes, not a stored state.

## Concurrency and recovery

The worker obtains ownership through a SQLite `BEGIN IMMEDIATE` transaction and a runner token. A heartbeat identifies the active worker. Additional spawn requests may be dispatched before a new worker claims the token; Task Scheduler's `IgnoreNew` and transactional claims prevent duplicate ownership in normal operation. Do not treat successful task dispatch as evidence that a second job runner acquired the queue.

If the worker appears stale, CMDqat checks process liveness before recovery; uncertainty is handled conservatively. Interrupted attempts and recovery diagnostics are recorded rather than silently discarded.

## Output capture

`stdout` and `stderr` are captured separately in SQLite output chunks, associated with a specific run/attempt. Bytes are preserved for display and tailing; progress output using carriage returns is supported. A combined 64 MiB output storage budget applies to each execution, and telemetry indicates truncation. Streaming is best-effort with periodic flush; CMDqat is not a replacement for the child application's own transactional output handling.

## Operational trust model

CMDqat runs arbitrary operator-supplied commands under the Windows scheduled-task account. It is neither a sandbox nor a multi-user authorization service. Manage permissions at the OS level, use a dedicated account where appropriate, and restrict database write access.
