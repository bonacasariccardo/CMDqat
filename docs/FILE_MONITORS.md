# File monitors and cron scheduling

FILE jobs wait until a monitored file becomes available. Every monitor has its own five-field cron expression and can be individually enabled or disabled.

## Create a monitor

```bat
CMDqat -a:FILE "incoming.dat" -sas WAIT -cron "*/5 * * * *" tool.exe --input "$f"
```

Defaults: polling **on**, cron `*/5 * * * *`, and start-as `WAIT`. You can choose `F1ST` or `LAST` instead. Set `-a:FILE,off` to create the monitor with polling disabled.

`$f` expands to the **original FILE argument at creation time**. It is not a dynamic variable expansion in the worker. Always quote names containing spaces. Avoid typos in variable names: `$i` is not a supported alias for `$f`.

## Path resolution

Absolute drive-qualified paths and UNC paths are accepted. Relative paths resolve against the working directory captured when the job was queued, **not** against the Task Scheduler process directory. Avoid drive-relative forms such as `X:relative.txt`.

## Readiness algorithm

1. The scheduled monitor wakes every minute.
2. A FILE job becomes eligible when its cron-defined next-check time is due.
3. On Windows, CMDqat uses `CreateFileW` with `GENERIC_READ` and `FILE_SHARE_READ` to determine whether the file can be opened under a sharing arrangement indicating readiness.
4. The first successful readiness check enters an internal `READY_PENDING` phase.
5. At the first eligible minute **at least 60 seconds later**, readiness is checked again. If it is still ready, the job is moved into `F1ST`, `WAIT`, or `LAST` and the worker is requested.
6. If readiness fails, monitoring continues according to the next calculated cron time.

The confirmation is intentionally scheduled independently of the monitor's regular cron frequency. `READY_PENDING` is a monitor result, not a top-level job state.

## Cron grammar

Five whitespace-separated fields: `minute hour day-of-month month day-of-week`.

- Numeric values, `*`, ranges, comma-separated sets, and step expressions are supported.
- Days of week are `0`–`7`, with `0` and `7` representing Sunday.
- When both day-of-month and day-of-week are restricted, a match in **either** may qualify (standard cron OR semantics).
- A schedule without a future matching minute within two years is rejected.
- Time calculations use the PHP default time zone, which may differ from Windows. Configure `date.timezone` consistently for CLI and scheduled tasks.

Examples:

| Expression | Meaning |
| --- | --- |
| `*/5 * * * *` | Every five minutes |
| `0 * * * *` | Hourly, on the hour |
| `0 9 * * 1-5` | Weekdays at 09:00 |
| `30 2 * * *` | Every day at 02:30, subject to local daylight-saving behavior |

## Inspect and manage

```bat
CMDqat -ll FILE
CMDqat -i 2
CMDqat -cron 2
CMDqat -cron 2 "*/10 * * * *"
CMDqat -m 2 off
CMDqat -m 2 on
CMDqat -m 2 UDEL
```

A FILE monitor is **not** one Windows scheduled task. All FILE jobs are evaluated by the single `CMDqatMonitor` task, which runs every minute.

## Important constraints

- Polling off means no automatic readiness checks for that monitor.
- Changing the cron is permitted only while the job remains FILE and is not `READY_PENDING`.
- Do not use a FILE job as a guarantee that a producer has fully finished all external processing. The readiness check tests file access and a delay; use a producer-specific completion marker if stronger guarantees are required.
- Two independent jobs that target the same output file may still conflict; CMDqat does not infer application-level file dependencies.
