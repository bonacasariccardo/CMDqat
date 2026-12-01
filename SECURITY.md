# Security policy

## Supported release

The stable reference release is **6.16**, with SQLite schema v10. This document does not promise a maintenance or response-time SLA. Future supported versions must be declared explicitly in the public repository.

## Security boundaries

CMDqat **executes arbitrary commands** supplied by authorized local operators. It does not sandbox jobs, validate the semantic correctness of external commands, or prevent them from accessing files available to the Windows task account. Treat task registration, database write access, CLI access and the installer account as privileged operations.

Recommendations:

- Run scheduled tasks with a dedicated, least-privilege Windows account where practical.
- Restrict write permissions on source files, batch launchers, the database directory and the Task Scheduler definitions.
- Keep PHP, Windows and relevant extensions patched; control the executable search path.
- Never store passwords, API keys or secrets directly in command arguments if they may appear in process listings or exported metadata.
- Treat SQLite files, stdout/stderr, JSON exports, and trace logs as sensitive. They may capture full command lines and child-process data.
- Back up databases securely and audit scripts before executing them with scheduled-task credentials.
- Avoid using this project as an exposed network-facing command execution API.

## Reporting a vulnerability

Use the repository's **private vulnerability reporting** feature if it is enabled. Otherwise, open a public issue **without exploit details, secrets, or identifying system information**, asking maintainers to enable a private reporting channel. Do not include production database exports or full logs in public issues.

## Disclosure

The maintainers will evaluate reports as resources permit. No security response or fix deadline is guaranteed until a specific policy is published.
