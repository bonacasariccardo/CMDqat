# CMDqat

A lightweight, persistent command queue for Windows, implemented in PHP CLI and SQLite.

**Stable reference release:** 6.16 · **Database schema:** v10 · **Platform:** Windows

CMDqat runs external commands one at a time, persists job status and captured output, and can watch for files before placing a command in the execution queue. It integrates with Windows Task Scheduler for unattended execution.

> **Project status:** Stable reference release 6.16. Distribution rights have been confirmed by the author. Targeted Windows integration tests passed; see [test report](docs/TEST_REPORT_6.16.md).

## Features

- Persistent, single-worker execution queue using SQLite in WAL mode.
- Queue priorities: `F1ST`, `WAIT`, and `LAST`; `SUSP` holds jobs without running them.
- File-triggered jobs with independent five-field cron expressions and optional polling control.
- File readiness confirmed twice, at least 60 seconds apart, to reduce the risk of starting on files still being written.
- Separate captured stdout and stderr, with attempt-specific history, truncation indicators and a combined 64 MiB per-run storage limit.
- Live output tailing, JSON output, diagnostics, execution history, and consistent JSON database export.
- Pause and resume; requeue, terminate, mark for deletion and purge with safeguards.
- Windows `IDLE_PRIORITY_CLASS` for queued commands, allowing foreground work to retain priority.
- Scheduled task integration: on-demand/startup worker, one-minute file monitor.

## Requirements

- Windows with Task Scheduler and PowerShell (Windows-only unattended operation).
- PHP CLI with the `SQLite3` extension; PHP 8.4 is the validated runtime family for release 6.16.
- PHP `FFI` enabled for native Windows file-readiness checking and platform-specific process handling.
- `php.exe` available via `PATH` to the scheduled-task account.
- A writable directory for the local `cmdqat.que` SQLite database.

See [Installation](docs/INSTALLATION.md) for setup details and permissions.

## Download

[Download the latest release](https://github.com/bonacasariccardo/CMDqat/releases/latest)

## Quick start

Extract the release files to a dedicated directory and install the two Windows scheduled tasks using an elevated Command Prompt:

```bat
CMDqat_setup.cmd
```

Then use a normal Command Prompt with `CMDqat.cmd` available on `PATH` or invoke it by its full path:

```bat
CMDqat -a php -v
CMDqat -l
CMDqat -ll
CMDqat -i 1
CMDqat -o 1 both
```

Example: run a tool after an input file has finished being written:

```bat
CMDqat -a:FILE "input.dat" -cron "*/5 * * * *" tool.exe --input "$f"
```

The `"$f"` placeholder is expanded into the monitored file path when the job is created. If your working directory might change, use an absolute file path.

**Important:** CMDqat does not infer a user's intended command or automatically repair malformed quoting. Correct or recreate malformed jobs explicitly.

## How scheduling works

```text
CLI -> SQLite database -> Task Scheduler -> CMDqatWorker -> external command
                   ^                               |
                   |                               v
             CMDqatMonitor <--- FILE monitor state / stdout / stderr / diagnostics
```

The worker owns the queue through a transactional SQLite claim. Windows tasks are configured with `MultipleInstances = IgnoreNew`; this is an additional safeguard rather than a replacement for database-level coordination.

## Documentation

- [Installation and upgrades](docs/INSTALLATION.md)
- [Command-line reference](docs/CLI_REFERENCE.md)
- [File monitoring and cron](docs/FILE_MONITORS.md)
- [Architecture and lifecycle](docs/ARCHITECTURE.md)
- [Database and output formats](docs/DATA_FORMATS.md)
- [Security and privacy](SECURITY.md)
- [Troubleshooting](docs/TROUBLESHOOTING.md)
- [Release and publication checklist](docs/PUBLISHING_CHECKLIST.md)
- [Contributing](CONTRIBUTING.md) · [Code of Conduct](CODE_OF_CONDUCT.md) · [Changelog](CHANGELOG.md)

## Limitations

CMDqat is a **local command executor**, not a sandbox, an access-control boundary, or a distributed queue. A scheduled-task account must be trusted, and jobs execute with its permissions. The CLI and current diagnostic messages are in Italian; this documentation is in English. A completed job can have a nonzero process exit code and still be in the terminal `DONE` state: check `RC` or use the `ERR` list filter.

## Author

**Riccardo Bonacasa** — creator and maintainer of CMDqat.

[GitHub profile](https://github.com/bonacasariccardo)

Bug reports, technical discussion, suggestions and contributions are welcome.

## License

CMDqat is licensed under the [MIT License](LICENSE). Copyright (c) 2026 Riccardo Bonacasa.
