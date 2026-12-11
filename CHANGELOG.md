# Changelog

All notable changes to cpanel-kit are listed here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- `deploy`, `rollback` and `status` commands with a verified backup, dry run by default.
- `drill` command that unpacks a cPanel backup on your computer and checks it.
- GitHub Action that deploys over SSH.
- Read-only MCP server with eight tools.

### Fixed

- A backup that fails half way is removed, and half-written backup folders no longer count towards `--keep`.
- The Action runs PHP with warnings sent to standard error and reads the result even if other text comes first, so an applied deploy is not reported as failed and the health check rollback still runs.
- The example workflow no longer lets a pull request check cancel a deploy that is waiting.
- The drill fails a dump without its end marker, an empty website and an empty required file.
- The target is locked as well as the state folder.
- Removing a `.htaccess` that holds the cPanel PHP handler block needs `--allow-handler-loss`.
- A `--state-dir` that holds other files is refused.
- Every top-level dot folder and more system folders are refused as a target.
- `--json` output is cut at 2000 entries per list, so huge deploys no longer overflow the runner buffer.
