# Troubleshooting

## No job starts

Inspect the job state and whether the queue is paused:

```bat
CMDqat -l NEXT
CMDqat -ll
CMDqat -i 1
```

Confirm the scheduled task exists, the account can run `php.exe`, and the CLI reports the expected database version:

```powershell
Get-ScheduledTask -TaskName 'CMDqatWorker','CMDqatMonitor' |
  Select-Object TaskName, State
Get-ScheduledTaskInfo -TaskName 'CMDqatWorker'
```

`Ready` denotes a task waiting for an invocation, not an active worker. Check `LastTaskResult` separately from the child job's stored exit code (`RC`).

## File monitor stays in FILE

Use `CMDqat -i ID` to inspect `polling`, the cron expression, the next check and the most recent result. Check whether the monitored path is relative to the **job's saved working directory**. Verify that the producer releases the file and that native Windows file-readiness checking can open it.

## More than one worker-start request appears in trace

A request to launch a Windows task is not identical to acquiring worker ownership. Review `workerSessions`, `runner` and `traceEvents`. Confirm Windows scheduled tasks use `MultipleInstances = IgnoreNew`. The SQLite worker claim is authoritative for queue ownership.

## Command returns a nonzero exit code

Inspect the attempt and stderr:

```bat
CMDqat -i 1
CMDqat -o 1 stderr
CMDqat -d 1 100
```

A child process error is not automatically a CMDqat error. The job still becomes `DONE` with its nonzero exit code and is included in the `ERR` filter. Malformed commands, quoting and incorrect arguments are operator responsibilities.

## Unexpected database schema

Do not use `--f` to repair an existing installation unless you intentionally want to erase the database. Keep a backup and use a release that supports the exact schema or plan an explicit data conversion.

## Output incomplete or missing

Check `stdoutStored`, `stderrStored`, and truncation flags in the attempt metadata. A combined 64 MiB limit is enforced. Child applications that buffer their output may not produce visible chunks until they flush.

## Native feature errors

Check that PHP's `FFI` extension is installed and enabled for the CLI runtime used by Task Scheduler. Windows file monitoring uses `CreateFileW` and reports availability-related statuses (such as ABSENT, BUSY or a native error) rather than silently promoting a file.
