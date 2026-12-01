# Persistence and data formats

## SQLite schema

Release 6.15 requires **database schema v10**. The application rejects incompatible schema layouts rather than migrating them automatically. Core tables:

| Table | Purpose |
| --- | --- |
| `jobs` | Command, arguments, working directory, state and attempt summary |
| `runs` | Execution attempts, timestamps, PID, return code and output counters |
| `outputChunks` | Binary stdout/stderr segments linked to a run ID |
| `runner` | Exclusive worker token, PID and heartbeat |
| `control` | Pause state |
| `runTelemetry` | Detailed lifecycle observations for attempts |
| `traceEvents` | Diagnostic events |
| `workerSessions` | Worker acquisition and exit history |
| `fileMonitors` | File path, polling, cron, readiness and target queue state |
| `stateHistory` | State transitions |

SQLite WAL mode is used; protect the database plus any `-wal` and `-shm` sidecar files. Schema version 10 and JSON export format version 4.4 are **different version numbers** and should not be confused with application release 6.15.

## Export

```bat
CMDqat --e queue-export.json
```

The export represents a consistent read snapshot and includes job commands, work directories, executable paths, telemetry, trace details, and **Base64-encoded binary stdout/stderr**. Export files are created with exclusive-create mode and will not replace an existing file.

**Do not publish a real export.** It may contain usernames, absolute paths, internal hostnames, process command lines, application output, filenames, tokens or secrets originating from child processes. Create synthetic test fixtures instead.

## JSON command output

```bat
CMDqat -j 1 both
```

The JSON view includes the job, selected run, telemetry, resolved command and requested output channels. Unlike a database export, it is scoped to an individual job; nevertheless, **treat it as sensitive operational data**.

## Data retention

The application stores job history and diagnostic traces persistently. Administrators are responsible for retention, backups, access controls and irreversible purge actions. `--z` purges eligible terminal jobs; `--f` is destructive and resets the complete database after confirmation.
