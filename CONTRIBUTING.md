# Contributing to CMDqat

Contributions that preserve the project's reliability and simplicity are welcome after the public repository is established.

## Before submitting

1. Search for an existing issue or proposal.
2. Describe the affected release and observed behavior.
3. Reproduce the issue with a **synthetic**, non-sensitive workload.
4. Include expected and actual behavior, the precise CLI command, and relevant sanitized diagnostics.
5. Verify the change does not alter database schema or job lifecycle semantics unintentionally.
6. For code changes, include focused regression tests and update documentation as needed.

## Development principles

- Preserve the stable 6.15 behavior unless a change is explicitly proposed.
- Keep worker ownership atomic and ensure jobs are not run twice due to competing starts.
- Maintain clear distinctions between operator errors, child-process errors and CMDqat errors.
- Never auto-correct malformed external commands without an explicit design change.
- Do not silently migrate or wipe databases.
- Preserve captured output bytes, including carriage returns, and keep stdout/stderr separate.
- Test Windows Task Scheduler and native integrations on Windows, not only PHP syntax.

## Privacy and reproducibility

Do not commit actual databases, exports, trace logs, output media, screenshots showing account information, network configurations or credentials. Replace all identifiers and filenames with fabricated examples. See `docs/PUBLISHING_CHECKLIST.md`.

## Pull requests

Use a clear title, linked issue where available, a short technical rationale, a testing summary, and an explicit note about any compatibility or schema impact. Keep patches narrowly scoped.
