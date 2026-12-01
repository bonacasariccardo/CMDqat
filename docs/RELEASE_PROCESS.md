# Release process

1. Start from the approved stable baseline and create a clean release branch.
2. Review code and tests against the documented SQLite schema and CLI behavior.
3. Run the publication checklist, including a complete identity/credential scan of every artifact and version-control metadata.
4. Run automated PHP syntax checks and Windows integration checks in a disposable environment.
5. Update CHANGELOG, supported-platform notes, source CRC and launcher references.
6. Package only required PHP, CMD, PowerShell and documentation files. Exclude real databases, job logs, exports and secrets.
7. Verify package contents, checksums, and that install/uninstall scripts create and remove only the intended scheduled tasks.
8. Publish the release with a concise compatibility note, verification steps and publicly generated checksums.

## Compatibility and schema policy

The release 6.15 baseline uses SQLite schema v10. CMDqat does not automatically migrate incompatible database schemas. Back up existing data and use a compatible release; `--f` is a destructive reset, not a migration. Any future change to this policy requires explicit approval and tests.

## Privacy note

Do not reuse filenames or paths that identify a prior internal installation when publishing release archives. Public release metadata should be generated in a clean environment.
