# Changelog

All notable externally documented changes are tracked here. This changelog does not reconstruct unverified historical releases.

## [6.16] — 2026-12-01

- Fixed explicit cmd.exe invocation with dedicated /C and /K argument construction.
- Preserved ordinary executable quoting and database schema v10.
- Windows regression tests passed for /C, paths with spaces, FILE readiness, output capture and task removal.

## [6.15] — 2026-11-25 (stable reference designated 2026-11-28)

- Added `-cron ID` to inspect a FILE monitor's cron schedule.
- Added `-cron ID "EXPRESSION"` to update the schedule and recalculate the next check.
- Restricted cron updates to eligible FILE jobs outside the `READY_PENDING` confirmation phase.
- Validated five-field cron expressions and rejected schedules without a match within two years.
- Made cron changes atomic with monitor state checks and diagnostic tracing.
- Extended `-i ID` to display monitor configuration and status, including for previously completed monitors.
- Kept SQLite database schema **v10 unchanged**, without automatic migration.
- Preserved existing queue handling, capture, worker coordination and monitoring behavior.

**Compatibility:** Upgrade an existing schema-v10 database without using the destructive `--f` reset.
