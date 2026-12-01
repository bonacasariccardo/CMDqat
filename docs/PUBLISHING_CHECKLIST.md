# Publication checklist (maintainer review)

> **DO NOT consider a source release public-ready solely because the documentation is sanitized.** Audit the actual source tree, all tracked files, Git history, release archives and metadata before making a repository public.

## 1. Rights and licensing

- [x] Author confirmed rights to distribute CMDqat under MIT (2026-12-01).
- [x] MIT license approved by the author.
- [ ] Confirm copyright attribution wording complies with the actual rights holder's preferences and legal obligations.
- [ ] Check for copied code, bundled third-party binaries, proprietary fonts and external configuration artifacts.

## 2. Source and configuration audit

- [ ] Inspect each PHP, CMD and PowerShell file for hard-coded credentials, keys, usernames, organization names, network paths, IPs, domains, email addresses and internal URLs.
- [ ] Scan comments, copyright headers, default constants, example values and exception messages.
- [ ] Check installer scripts for account names and machine-specific assumptions.
- [ ] Ensure test fixtures, CI configuration and screenshots are entirely synthetic.
- [ ] Remove personal metadata from images, PDFs, binaries, ZIPs and generated artifacts.
- [x] All eight software files independently SHA256-verified against the original manifest at initial commit `cb3101dfdea9e87d5760cfcd8fccf46dac861d75`; launchers reference the expected source.

## 3. Git and release artifacts

- [ ] Initialize a **fresh** clean repository if old commits might include private information.
- [ ] Check every committed file and tag, not merely the working tree; deleting a secret from the newest commit is insufficient.
- [ ] Confirm `.gitignore` covers databases, WAL/SHM files, output captures, exports, local environment files and temporary material.
- [ ] Do not upload existing production job history or database snapshots.
- [ ] Rebuild ZIP archives from audited source files; inspect ZIP member names, comments and embedded metadata.
- [ ] Run a secrets scanner and manually examine matches and false negatives.

## 4. Functional release readiness

- [ ] Test a clean install in an isolated Windows virtual machine with synthetic data.
- [ ] Test startup/on-demand worker task, one-minute monitor task and `IgnoreNew` settings.
- [ ] Verify clean shutdown, pause/resume, priority ordering and no duplicate job claims.
- [ ] Verify FILE readiness and 60-second confirmation, cron change rejection in READY_PENDING and off/on controls.
- [ ] Verify output preservation, stderr capture, JSON outputs, 64 MiB truncation, safe deletion and reset confirmation.
- [ ] Verify schema-v10 upgrade behavior and refusal to load incompatible schema without destructive reset.
- [ ] Reconcile all documentation and examples with the final public source.

## 5. Public repository configuration

- [ ] Publish README, license, change log, contribution and security policies.
- [ ] Enable issue templates and private vulnerability reporting where supported.
- [ ] Decide whether to enable GitHub Discussions and an automated test workflow.
- [ ] Keep personal contact details out of repository metadata, badges, templates and releases.
- [ ] Review the public Git author/committer identities and email addresses **before the first push**.
- [ ] Use the approved public author identity, Riccardo Bonacasa; keep unrelated private information out of the repository.

## 6. Final release audit

- [ ] Verify no real directory paths, usernames, hostnames, IP addresses, emails, secrets or production filenames remain in the public package.
- [ ] Confirm published source code and release archive match the audited version.
- [ ] Publish release notes and checksums from the public artifact, not from a private installation archive.

**Review status:** Original software CRCs and PHP syntax verified; preliminary source scan performed. MIT license approved by the author. Distribution rights confirmed by the author; all eight remote software hashes verified. Targeted Windows integration tests for 6.16 passed (see TEST_REPORT_6.16.md). Broader integration coverage, exhaustive source/security review and final Git history review remain pending.
