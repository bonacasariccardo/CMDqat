# Installation and upgrades

## Supported environment

CMDqat 6.16 targets **Windows**. It uses PHP CLI and SQLite3, Windows Task Scheduler, and platform-specific Windows functionality. PHP 8.4, SQLite 3.54, and database schema v10 are the validated reference environment, not minimum compatibility guarantees.

Ensure `php.exe` is on `PATH` for the account used to run scheduled tasks. Required PHP components include `SQLite3`; Windows file readiness and other Windows integrations use `FFI`. PowerShell and standard Windows utilities must be available.

Set PHP CLI `date.timezone` to the desired IANA time zone (for example `Europe/Rome`) consistently for interactive and scheduled processes. PHP defaults to UTC if not configured. This affects displayed timestamps and cron calculations; no database conversion is needed.

## Install

1. Extract the official release archive into a dedicated, writable folder such as `C:\Tools\CMDqat` (an **illustrative** location; choose your own).
2. Open an **elevated** Command Prompt in that directory.
3. Run `CMDqat_setup.cmd`.
4. Supply the current Windows account's password when prompted. A non-empty Windows account password is mandatory; the installer rejects empty passwords. The standard launcher uses the current account; an alternative account can be specified with the PowerShell installer's `-Account` parameter.
5. Confirm that `CMDqatWorker` and `CMDqatMonitor` exist and are enabled.
6. Run a harmless job, then inspect its exit code and captured output.

```bat
CMDqat_setup.cmd
CMDqat -a php -v
CMDqat -l
```

The installation script registers:

| Task | Trigger and purpose | Multiple instances |
| --- | --- | --- |
| `CMDqatWorker` | At startup, plus on-demand launches via `schtasks /Run`; processes queued jobs until idle | `IgnoreNew` |
| `CMDqatMonitor` | Repeats every 1 minute (configured for 3,650 days); checks eligible FILE jobs | `IgnoreNew` |

Both tasks launch `CMDqat.cmd`; PHP is resolved dynamically via `PATH`. The task installer uses a stored Windows task credential for unattended operation. Protect this account and its local files.

## Verify scheduled tasks

```powershell
Get-ScheduledTask -TaskName 'CMDqatWorker','CMDqatMonitor' |
  Select-Object TaskName, State

Get-ScheduledTaskInfo -TaskName 'CMDqatMonitor'
```

`Ready` means the task can run; it does not mean a worker process is currently running. A successful `LastTaskResult` does not prove that every external job exited successfully: inspect each job's `RC`.

## Database location and permissions

The database filename is `cmdqat.que` and SQLite uses WAL mode; backup or move the **complete** set of database files safely. Avoid placing the database in a web-accessible directory or on a shared filesystem whose SQLite locking behavior is uncertain. Restrict access to the scheduled-task account and trusted administrators. Do not commit any `*.que`, WAL, SHM, JSON exports or diagnostic logs.

The database is stored alongside the PHP source (`__DIR__`), regardless of the current working directory.

## Upgrade from an existing schema-v10 installation

1. Complete all active jobs and let both scheduled tasks become idle.
2. Back up `cmdqat.que` and its related SQLite files consistently.
3. Replace the release files together. Keep the launcher pointing to the correct CRC-named PHP file.
4. Do **not** run `--f`: it destroys the database and all history.
5. Confirm the banner reports release 6.16 and DB v10.
6. Recheck both Windows tasks; rerun setup only if their configuration needs replacing.

CMDqat does **not** silently migrate an incompatible database schema. Investigate any schema mismatch before starting a worker.

## Uninstall scheduled tasks

Run in an elevated Command Prompt:

```bat
CMDqat_setup.cmd -uninstall
```

The provided uninstall script removes the two scheduled tasks after confirmation; it does not delete the database, command files, job outputs, or the CMDqat installation folder. Verify tasks are stopped first.
