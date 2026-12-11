# Changelog

All notable changes to cpanel-kit are listed here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-11

### Added

- `deploy`, `rollback` and `status` commands with a verified backup, dry run by default.
- `drill` command that unpacks a cPanel backup on your computer and checks it.
- GitHub Action that deploys over SSH.
- Read-only MCP server with eight tools.
- A backup that fails half way is removed, and half-written backup folders no longer count towards `--keep`.
- The Action runs PHP with warnings sent to standard error and reads the result even if other text comes first, so an applied deploy is not reported as failed and the health check rollback still runs.
- The example workflow no longer lets a pull request check cancel a deploy that is waiting.
- The drill fails a dump without its end marker, an empty website and an empty required file.
- The target is locked as well as the state folder.
- Removing a `.htaccess` that holds the cPanel PHP handler block needs `--allow-handler-loss`.
- A `--state-dir` that holds other files is refused.
- Every top-level dot folder and more system folders are refused as a target.
- `--json` output is cut at 2000 entries per list, so huge deploys no longer overflow the runner buffer.
- The Action also reads the result when the server prints text after it, so an applied deploy is not reported as failed and the health check rollback still runs.
- The Action refuses a `source` outside the workspace, also through a link, so files of the runner are never sent.
- The Action reports a rollback as "Rolled back using backup …", like the PHP tool, instead of "Done. Backup: …".
- The Action ends an SSH connection that goes silent, and a failing cleanup no longer hides the error of the run.
- Cleaning up removes a link without changing the mode of the file it points to.
- The drill fails a tar extended header whose size is not plain digits, and refuses a `--max-gb` too large to hold.
- README checker: inline code cannot hide markup, a code block does not join the text around it, and links that leave the repository count as broken.
- CI checks out without keeping credentials and stops after 10 minutes. The example workflow does the same, with 30 minutes for a deploy.
- The PHP tool does nothing when a web server runs it, and `php/.htaccess` denies web access to its folder.
- `--version` prints the version of the PHP tool.
- `--keep` takes only a whole number from 1 to 999, the same rule as the Action.
- The drill fails a backup whose file name has a date more than one day in the future.
- The README states what CI tests, and the Action example uses the release tag `v0.1.0`.
