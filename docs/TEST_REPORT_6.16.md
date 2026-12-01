# CMDqat 6.16 — Windows integration test report

Date: 2026-12-01. Author-approved stable reference. PHP 8.4.28, SQLite 3.54, Windows 10 22H2 x64, schema v10. Source CRC32 2341BB7E.

## Observed results

- Clean 6.15 installation and upgrade to 6.16 with existing database: PASS.
- Explicit cmd.exe /C with separate arguments and a single command argument: PASS (jobs 9–10).
- Paths with spaces, explicit cmd.exe and internal type command: PASS (11–12).
- PHP stdout/stderr separation and exit code 7: PASS (13).
- FILE absent, ready confirmation, placeholder expansion and execution with spaces: PASS (14).
- Exclusive file lock: BUSY until release, then READY confirmation and successful execution: PASS (15).
- PHP timezone configuration: historical timestamps displayed correctly; fixed-hour cron next-due calculation correct (16).
- Cancellation and removal of both scheduled tasks; all 16 job records remained readable: PASS.

## Limits

Fixed-hour cron execution itself, /K on Windows, clean installation directly from 6.16, and broader regression/security tests were not demonstrated. Uninstaller initially names only the worker although both tasks are removed. This is a targeted integration report, not a comprehensive security audit. No machine-specific logs or database are included.
