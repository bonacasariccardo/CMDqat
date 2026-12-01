# Command-line reference — CMDqat 6.15

All commands below are invoked as `CMDqat ...` through the Windows launcher. Capitalization of status filters is accepted case-insensitively where the CLI supports it. The command messages in 6.15 are primarily Italian.

## Add and schedule

| Syntax | Effect |
| --- | --- |
| `-a[:F1ST\|WAIT\|SUSP\|LAST] COMMAND [ARGS...]` | Add a job; default `WAIT`. |
| `-a:FILE[,on\|off] FILE [-sas WAIT\|F1ST\|LAST] [-cron "CRON"] COMMAND [ARGS...]` | Monitor a file; release the command to the requested queue when ready. |
| `-cron ID` | Read a FILE job's cron expression. |
| `-cron ID "CRON"` | Change cron and recalculate next due check for an eligible FILE job. |
| `-r[:F1ST\|WAIT\|SUSP\|LAST] ID` | Requeue a terminal `DONE`, `KILLED`, or `UDEL` job. |
| `-m ID\|STATE\|FILE[,on\|off] TARGET` | Move an eligible queued job, or control FILE monitoring. |

`FILE` must appear immediately after `-a:FILE`. The `-sas` and `-cron` options must precede the executable. The special literal `$f` is replaced when the job is **created**, not at run time.

## Inspect and diagnose

| Syntax | Effect |
| --- | --- |
| `-l [STATUS\|NEXT]` | Verbose list; without a filter reports the running job if any. |
| `-ll [STATUS\|NEXT] [-lo:KEYS]` | Compact list; without a filter lists all jobs. |
| `-lo:[-]i\|[-]s\|[-]t[,...]` | Ordering for `-ll` only: job ID, state, last-try timestamp. Use `-` to reverse an ordering key; default is descending ID. |
| `-i ID [ATTEMPT]` | Job metadata, monitor details, run telemetry and history. |
| `-o [ID] [stdout\|stderr\|both] [ATTEMPT]` | Captured output, optionally for current running job. |
| `-j [ID] [stdout\|stderr\|both] [ATTEMPT]` | JSON representation of output and execution metadata. |
| `-d [ID] [N]` | Diagnostic trace, most recent N events (default 100). |
| `--t std\|err` | Follow the chosen channel of the current running job in real time. Leave with Escape, Space or Q; the job keeps running. |
| `--e FILE.json` | Create a consistent JSON export; fails if the destination already exists. |

Valid list filters: `F1ST`, `WAIT`, `SUSP`, `LAST`, `FILE`, `RUN`, `KILL`, `DONE`, `UDEL`, `ERR`, and `NEXT`. `ERR` means terminal `DONE` with a known nonzero return code; it is **not** a distinct persisted job state. `NEXT` includes suspended jobs in listings, but does not execute them.

## Queue control, termination and removal

| Syntax | Effect |
| --- | --- |
| `-p` | Pause the queue, without stopping an already running job. |
| `-g` | Resume the queue and request a worker if appropriate. |
| `--x [ID]` | Request termination of the currently running job, optionally verifying its ID. |
| `--z ID\|A-B\|DONE\|KILL\|UDEL\|ERR` | Permanently purge only eligible terminal jobs; check selection and confirmation safeguards. |
| `--f` | **Destructively reset** the entire database and all job history after explicit confirmation; no schema migration. |
| `--help` or `-h` | Extended help. |
| `--no-banner` | Suppress the environment banner. |

`-m` accepts queued state changes among `F1ST`, `WAIT`, `SUSP`, `LAST`, and marking eligible jobs `UDEL`; for an active `FILE` monitor, only `on`, `off`, and `UDEL` are supported. `-cron` updates are disallowed during the readiness confirmation phase (`READY_PENDING`).

## Internal entry points

| Syntax | Purpose |
| --- | --- |
| `--worker` | Task Scheduler worker entry point; not intended for routine manual execution. |
| `--monitor` | Check file monitors currently due; normally scheduled once per minute. |

## Examples

```bat
CMDqat -a php -v
CMDqat -a:SUSP php -v
CMDqat -ll NEXT
CMDqat -ll DONE -lo:-t
CMDqat -i 1
CMDqat -o 1 stderr
CMDqat -d 1 50
CMDqat -r:LAST 1
CMDqat -p
CMDqat -g
```

A minimal example of a file-triggered job:

```bat
CMDqat -a:FILE "incoming.dat" -cron "*/10 * * * *" -sas WAIT tool.exe --input "$f"
CMDqat -cron 2
CMDqat -i 2
CMDqat -m 2 off
CMDqat -m 2 on
```

The job ID `2` is illustrative; use the ID returned by CMDqat. The example assumes `tool.exe` exists and the current directory is appropriate.

## Exit codes and command validation

The CLI returns status codes for CMDqat operations; an external job's result is recorded independently as `RC`. In particular, a malformed external command is not automatically corrected: remove and recreate the job as needed. Check task metadata and captured `stderr` to distinguish a CMDqat setup failure from a child process failure.
