# cpanel-kit

Tools for cPanel shared hosting: deploy files with a checked backup and rollback, drill a full backup on your own computer, and read the account through a read-only MCP server.

> **Status: version 0.1.0. It has never been run against a real cPanel server or hosting account.**
>
> - It is tested only against a fake UAPI server, a fake `ssh` and temporary local folders.
> - The response shapes come from the published cPanel OpenAPI document, not from a live account.
> - The layout inside real cPanel backup archives is not verified.
> - The tests pass in CI on Ubuntu and Windows with PHP 8.1 and 8.4 and Node.js 22 and 24. macOS is not tested.
>
> Make your first run a dry run on a test folder, and keep your own backup of the account.

## What is in it

| Part | What it does | Where it runs |
|---|---|---|
| `deploy`, `rollback`, `status` | Copies a folder of files into a folder of the account, with a backup first. | PHP 8.1+ on the hosting account, over SSH or from `.cpanel.yml`. |
| `drill` | Unpacks a cPanel full backup and checks what is in it. | PHP 8.1+ with `zlib`, on your own computer. |
| GitHub Action | Runs `deploy` or `rollback` over SSH from a workflow. | Linux runners. |
| MCP server | Gives an AI assistant eight read-only tools about the account. | Node.js 22+ on your computer, over stdio. |

The project has no PHP or JavaScript package dependencies.

## Why cpanel-kit

- **It works in an ordinary `public_html`.** It does not need symlink switching or `rsync` on the server.
- **It shows the plan first.** `deploy` and `rollback` change nothing without `--apply`.
- **It backs up before it changes.** Every file that will be replaced or removed is copied and checked by SHA-256 before the first change.
- **It removes only files that it created.** Other files on the server stay.
- **You can test a backup without a second server.** The drill unpacks it on your computer.

## Quick start

This try-out uses two new folders on your own computer. It needs `git`, a POSIX shell (Git Bash on Windows) and PHP 8.1 or newer. It does not contact any server.

```bash
git clone https://github.com/malik7mb7/cpanel-kit.git
cd cpanel-kit
mkdir -p ~/cpk-demo/home/public_html ~/cpk-demo/site
echo "Hello" > ~/cpk-demo/site/index.html
php php/cpanel-kit.php deploy --home ~/cpk-demo/home --source ~/cpk-demo/site --target public_html
```

The output, with the home folder shown as `/home/demo`:

```text
Target: /home/demo/cpk-demo/home/public_html
  create  index.html
1 to create, 0 to update, 0 to remove, 0 unchanged.
Dry run: nothing was changed. Add --apply to deploy.
```

Run the last command again with `--apply` to copy the file.

## Usage

The commands run where the website is, so on a real account you run them on the server.

```text
php cpanel-kit.php deploy   --source DIR --target DIR [--apply]
php cpanel-kit.php rollback --target DIR [--apply]
php cpanel-kit.php status   --target DIR
php cpanel-kit.php drill    BACKUP.tar.gz
php cpanel-kit.php --version
```

`--help` prints every option, and `--version` prints the version. Options can be written as `--name value` or `--name=value`.

| Exit code | Meaning |
|---|---|
| `0` | Success. |
| `1` | Refused, failed, a deploy with a `Stop:` line, or a drill that did not pass. |
| `2` | Wrong usage. |

### Options for deploy, rollback and status

| Option | Used by | Default | What it does |
|---|---|---|---|
| `--target DIR` | all three | required | Folder to deploy into, relative to the home folder or an absolute path inside it. It must already exist. |
| `--home DIR` | all three | `$HOME` | Home folder of the account. |
| `--state-dir DIR` | all three | `~/.cpanel-kit/<name>-<id>` | Where the backups and the file list are kept. Use the same value for later runs. A folder that already holds other files is refused. |
| `--json` | all three | off | Prints the result as JSON. Refusals and errors are still plain text on standard error. Lists longer than 2000 entries are cut, with `truncated` set and the real counts in `changes_total`, `notes_total` and so on. |
| `--apply` | `deploy`, `rollback` | off | Makes the changes. |
| `--source DIR` | `deploy` | required | Folder with the new files. |
| `--exclude PATTERN` | `deploy` | none | Leaves out matching names or paths. Repeatable. `*` also matches `/`. |
| `--adopt` | `deploy` | off | Replaces files that this tool did not deploy. |
| `--overwrite-changed` | `deploy` | off | Replaces files that were edited on the server. |
| `--allow-handler-loss` | `deploy` | off | Allows a new `.htaccess` without the PHP handler block that cPanel added. |
| `--keep N` | `deploy` | `5` | Number of backups to keep, a whole number from 1 to 999. |
| `--label TEXT` | `deploy` | none | Note stored with the deploy, such as a commit id. |
| `--discard-changes` | `rollback` | off | Also replaces files that were edited after the deploy. A copy is kept. |
| `--backup ID` | `rollback` | none | Rolls back only if this is the backup that would be used. |

These names are never deployed, at any depth: `.git`, `.github`, `.gitignore`, `.gitattributes`, `.env`, `.env.*`, `.cpanel.yml`, `node_modules`, `.DS_Store` and `.cpk-tmp-*`.

Everything else in the source is published, including files such as `README.md`. Exclude what visitors should not see.

### Deploy

The examples below use an account whose site folder already has an `index.php` and an `.htaccess` file. The first dry run stops, because the tool did not create `index.php`:

```text
$ php php/cpanel-kit.php deploy --source /home/demo/repositories/site --target public_html --home /home/demo
Target: /home/demo/public_html
  create  about.html
  create  css/site.css
  update  index.php
2 to create, 1 to update, 0 to remove, 0 unchanged.
Stop: index.php: exists on the server and was not deployed by this tool (use --adopt to replace it).
Nothing was changed.
```

After you check the list, add `--adopt` and `--apply`:

```text
$ php php/cpanel-kit.php deploy --source /home/demo/repositories/site --target public_html --home /home/demo --adopt --apply --label first
Target: /home/demo/public_html
  create  about.html
  create  css/site.css
  update  index.php
2 to create, 1 to update, 0 to remove, 0 unchanged.
Done. Backup: 000001-20261210T234449Z-02ec358c
```

In the next version of the site, `about.html` is gone, `index.php` is different and `js/app.js` is new:

```text
$ php php/cpanel-kit.php deploy --source /home/demo/repositories/site --target public_html --home /home/demo --apply --label second
Target: /home/demo/public_html
  update  index.php
  create  js/app.js
  delete  about.html
1 to create, 1 to update, 1 to remove, 1 unchanged.
Done. Backup: 000002-20261210T234449Z-d545abcd
```

### Status

```text
$ php php/cpanel-kit.php status --target public_html --home /home/demo
Target:        /home/demo/public_html
State folder:  /home/demo/.cpanel-kit/public_html-bbf15045f1
Managed files: 3
Last deploy:   2026-12-10T23:44:49+00:00 (first)
Backups:       1
```

This was run after the first deploy. With `--json`, `status` also names the backup that `rollback` would use (`rollback_would_undo`) and says whether the last run did not finish (`unfinished_run`).

## Deploy safety rules

- Nothing changes without `--apply`.
- The target must be an existing folder strictly inside the home folder. It cannot be the home folder, a link, or a folder reached through a link.
- System folders of the account are refused as a target: every top-level folder whose name starts with a dot (such as `.ssh`, `.cpanel`, `.config` and `.cache`), and `etc`, `mail`, `Maildir`, `ssl`, `logs`, `tmp`, `public_ftp`, `lscache`, `perl5` and a few more.
- A `--state-dir` that already holds other files is refused, because the tool writes and removes backups there. Use an empty or new folder.
- The source, the target and the state folder must not contain one another. The state folder cannot be inside `public_html` or `www`. Do not put it inside another web folder either: only these two are checked.
- The PHP tool does nothing when a web server runs it, and `php/.htaccess` denies web access to its folder. Still, do not place the `php` folder inside `public_html`.
- Links in the source are refused. A link in the target on a path to be written stops the deploy.
- A file that differs from the source and was not deployed by this tool is replaced only with `--adopt`.
- A file that was already identical when first deployed is left as it is. A later change to it still needs `--adopt`, and the tool never removes it. Use `--adopt` once to hand such files over.
- A deployed file that was edited on the server stops the deploy, unless you use `--overwrite-changed`.
- A new `.htaccess` that drops the PHP handler block written by cPanel stops the deploy, unless you use `--allow-handler-loss`. The same applies when the deploy would remove a `.htaccess` that holds the block.
- A file is removed only if this tool created it and it still has the content that was deployed. Otherwise it stays, with a note.
- A deploy that fails part way is undone. A deploy that was killed blocks the next one until you run `rollback`. A backup that could not be finished is removed, and a half-written backup folder left by a killed run is ignored and cleaned up, so it never pushes a good backup out of `--keep`.
- Two locks stop two runs on the same target at the same time: one on the target folder, which also holds when the runs use different `--state-dir` folders, and one on the state folder. The target locks are files in `~/.cpanel-kit/locks` of the home folder given with `--home`. Two runs that use different `--home` values for the same real folder are not stopped by it.
- Files with names such as `*.sql`, `*.pem`, `*.key` or `*.bak` get a warning note. They are still deployed.

For example, these two stops come together:

```text
$ php php/cpanel-kit.php deploy --source /home/demo/repositories/site --target public_html --home /home/demo --adopt
Target: /home/demo/public_html
  update  .htaccess
  update  index.php
  create  js/app.js
  delete  about.html
1 to create, 2 to update, 1 to remove, 1 unchanged.
Stop: .htaccess: the new file drops the PHP handler block that cPanel added, so the PHP version of the site could change (copy the block into your file, or use --allow-handler-loss).
Stop: index.php: was changed on the server after the last deploy (use --overwrite-changed to replace it).
Nothing was changed.
```

New files get mode 0644 and new folders 0755. A replaced file keeps its mode. The executable bit of the source is not copied, so check scripts that need it.

## Rollback

`rollback` undoes the last deploy, or the deploy that did not finish. Without `--apply` it only shows what it would do.

```text
$ php php/cpanel-kit.php rollback --target public_html --home /home/demo --apply
  restore index.php
  restore about.html
  remove  js/app.js
Rolled back using backup 000002-20261210T234449Z-d545abcd.
```

If a file was edited after the deploy, the rollback stops before any change:

```text
$ php php/cpanel-kit.php rollback --target public_html --home /home/demo --apply
Refused: These files changed after the deploy: index.php. Use --discard-changes to replace them (a copy is kept). Nothing was changed.
```

With `--discard-changes`, the edited files are first copied to `backups/<id>/discarded/` in the state folder.

- Each run goes one deploy back. Run it again to go further.
- You can go back only as far as the backups that are kept. Backups that were already used for a rollback do not count toward `--keep`. They are removed on a later deploy, unless they hold copies of discarded edits; those are never removed automatically.
- A damaged backup stops the rollback before any change.
- Folders that the deploy created are removed by the rollback if they are empty. A deploy itself never removes folders.

## Use it from .cpanel.yml

cPanel's Git Version Control can run the tool after you deploy a repository. Copy the `php` folder of this project to `~/cpanel-kit` on the account (do not place it inside `public_html` or another web folder), then add [examples/cpanel.yml](examples/cpanel.yml) as `.cpanel.yml` at the top of your website repository:

```yaml
---
deployment:
  tasks:
    - php $HOME/cpanel-kit/php/cpanel-kit.php deploy --source . --target public_html --apply
```

- First run the same command over SSH without `--apply`. If the site already has files, make the first deploy over SSH with `--adopt --apply`, so that `.cpanel.yml` does not need `--adopt`.
- `--source .` publishes the whole repository except the names listed above. Add `--exclude` options, or point `--source` at a subfolder.
- Check that `php` on the server is 8.1 or newer. If it is not, write the full path of a newer PHP.
- This setup has not been tried on a real account.

## GitHub Action

The Action packs your files on the runner, sends them over SSH to a temporary folder in the home folder of the account, runs the PHP tool there, and removes the temporary folder. It runs on Linux runners. The account needs SSH access with a shell, `mktemp`, `tar` and PHP 8.1 or newer.

Pin the Action to a release tag, such as `v0.1.0`, or to a commit you have read.

```yaml
name: Deploy

on:
  pull_request:
  push:
    branches: [main]

permissions:
  contents: read

# Pushes share one group; a pull request check has its own group, so it can
# never replace a deploy that is waiting.
concurrency:
  group: ${{ github.event_name == 'push' && 'deploy-website' || format('plan-{0}', github.ref) }}
  cancel-in-progress: false

jobs:
  deploy:
    # Secrets are not given to pull requests from forks, so skip them.
    if: github.event_name == 'push' || github.event.pull_request.head.repo.full_name == github.repository
    runs-on: ubuntu-latest
    timeout-minutes: 30
    steps:
      - uses: actions/checkout@v5
        with:
          persist-credentials: false
      - uses: malik7mb7/cpanel-kit@v0.1.0 # a release tag or a commit you have read
        with:
          host: ${{ secrets.CPANEL_SSH_HOST }}
          port: ${{ secrets.CPANEL_SSH_PORT }}
          user: ${{ secrets.CPANEL_SSH_USER }}
          ssh-key: ${{ secrets.CPANEL_SSH_KEY }}
          known-hosts: ${{ secrets.CPANEL_KNOWN_HOSTS }}
          target: public_html
          source: .
          exclude: |
            README.md
            docs
          apply: ${{ github.event_name == 'push' }}
```

This workflow shows the plan on pull requests and deploys on pushes to `main`. The same file is in [examples/deploy.yml](examples/deploy.yml).

### Inputs

| Input | Required | Default | What it does |
|---|---|---|---|
| `host` | yes | | SSH host name of the account. |
| `port` | no | `22` | SSH port. |
| `user` | yes | | cPanel user name. |
| `ssh-key` | yes | | Private SSH key, from a repository secret. |
| `known-hosts` | yes | | Host key lines of the server, as in a `known_hosts` file. |
| `target` | yes | | Folder relative to the home folder, such as `public_html`. Letters, digits, `_ . / -` only. |
| `source` | no | `.` | Folder of your repository to deploy. It must be inside the workspace, also after links are followed. |
| `command` | no | `deploy` | `deploy` or `rollback`. |
| `apply` | no | `false` | `true` makes the changes. |
| `adopt` | no | `false` | Replaces files that this tool did not deploy. |
| `overwrite-changed` | no | `false` | Replaces files that were edited on the server. |
| `allow-handler-loss` | no | `false` | Allows dropping the PHP handler block in `.htaccess`. |
| `discard-changes` | no | `false` | For rollback, also replaces files edited after the deploy. A copy is kept. |
| `exclude` | no | | Patterns that are never deployed, one per line. |
| `keep` | no | `5` | Number of backups to keep, from 1 to 999. |
| `php` | no | `php` | PHP command on the server, such as `/usr/local/bin/php`. |
| `health-url` | no | | An `https://` URL checked after the deploy. |

The backups stay on the account, in the default state folder. With `health-url`, the Action asks the URL up to three times after a deploy that changed files. If no answer is successful, it rolls that deploy back and fails the step.

### Set up the key and the host key

1. Make a key that is used only for this deploy. The Action cannot type a passphrase, so the key has none.

   ```bash
   ssh-keygen -t ed25519 -f cpanel-deploy -N ""
   ```

2. Add `cpanel-deploy.pub` to the account and authorize it (in cPanel, under SSH Access). Put the content of `cpanel-deploy` in the secret `CPANEL_SSH_KEY`, then delete your local copy.
3. Read the host key of the server and show its fingerprint. Replace the port and the host name.

   ```bash
   ssh-keyscan -p 22 server.example.com > known_hosts.txt
   ssh-keygen -lf known_hosts.txt
   ```

4. **Compare the fingerprint with one that your host gives you**, from its documentation, its control panel or its support. `ssh-keyscan` alone is not proof: it accepts whatever answers on that address.
5. If they match, put the content of `known_hosts.txt` in the secret `CPANEL_KNOWN_HOSTS`.

### What the log looks like

This is the output of the Action script run on one computer, with a local shell in place of `ssh`:

```text
  create  css/site.css
  update  index.html
Stop: index.html: exists on the server and was not deployed by this tool (use --adopt to replace it).
Nothing was changed.
```

After `adopt` and `apply`, with a `health-url` that did not answer:

```text
  create  css/site.css
  update  index.html
Done. Backup: 000001-20261210T234512Z-456c131c
Health check failed. Rolling back this deploy.
Rolled back.
```

A dry run that has a `Stop:` line fails the step. A dry run of `rollback` names the files that were edited after the deploy. A real rollback refuses to replace them, unless `discard-changes` is `true`.

## MCP server

The server lets an AI assistant read facts about one cPanel account. It has no tool that changes anything, and no tool that calls a function of your choice.

**Setup**

1. Clone this repository. Node.js 22 or newer is needed. There is nothing to install.
2. In cPanel, make an API token under Manage API Tokens.
3. Add the server to your MCP client ([examples/mcp.json](examples/mcp.json)). Use the full path to `server.mjs`.

```json
{
  "mcpServers": {
    "cpanel": {
      "command": "node",
      "args": ["/path/to/cpanel-kit/mcp/server.mjs"],
      "env": {
        "CPANEL_HOST": "server.example.com",
        "CPANEL_USER": "your-cpanel-user",
        "CPANEL_API_TOKEN": "paste-your-token-here"
      }
    }
  }
}
```

| Variable | Required | Default | Value |
|---|---|---|---|
| `CPANEL_HOST` | yes | | Host name only, without `https://`, port or path. It must match the server's certificate. |
| `CPANEL_USER` | yes | | cPanel user name. |
| `CPANEL_API_TOKEN` | yes | | API token of that user. |
| `CPANEL_PORT` | no | `2083` | Port of the cPanel interface. |

**Tools** (none takes arguments)

| Tool | UAPI call | What it returns |
|---|---|---|
| `cpanel_quota` | `Quota/get_quota_info` | Disk space and file count used, with limits. A `null` limit means unlimited. |
| `cpanel_resource_usage` | `ResourceUsage/get_usages` | Usage and maximum of account resources. |
| `cpanel_domains` | `DomainInfo/domains_data` | Domains and the folder that each one serves. |
| `cpanel_ssl` | `SSL/installed_hosts` | Certificate domains, issuer, expiry date and days left for each website. |
| `cpanel_databases` | `Mysql/list_databases` | Database names, size and number of database users. |
| `cpanel_php_versions` | `LangPHP/php_get_vhost_versions` | PHP version and PHP-FPM state of each website. |
| `cpanel_backups` | `Backup/list_backups` | Dates of the backups that cPanel lists. |
| `cpanel_git_repositories` | `VersionControl/retrieve` | Repository path, branch, latest commit id and deployment date. |

**Security notes**

- **A cPanel API token is not read-only.** The server only reads, but the token itself can change the account. Keep it private, give it an expiry date if you can, and revoke it when you stop using it.
- **Text from the account reaches the AI model**: domain names, folder paths, database names, branch names and similar. Do not use the server if that data must not leave your computer.
- Requests use HTTPS with certificate checks, and redirects are not followed.
- Certificates, clone URLs and commit messages are not returned. The token is removed from output and errors.

The server speaks MCP `2026-07-28` and the older revisions that start with `initialize`. It does not accept JSON-RPC batch requests.

### Try it without an account

The test folder has a fake cPanel with invented data. Start it in one terminal:

```bash
node tests/fakes/fake-uapi.mjs
```

Then send one request from a second terminal. The token below is the made-up one of the fake server. `CPANEL_KIT_INSECURE_LOOPBACK=1` allows plain HTTP to this computer only; do not set it for real use.

```bash
echo '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"cpanel_quota","arguments":{}}}' |
  CPANEL_HOST=127.0.0.1 CPANEL_PORT=8083 CPANEL_USER=demo CPANEL_API_TOKEN=FAKETOKENFORLOCALTESTSONLY000000 CPANEL_KIT_INSECURE_LOOPBACK=1 node mcp/server.mjs
```

```text
{"jsonrpc":"2.0","id":1,"result":{"content":[{"type":"text","text":"{\n  \"disk_used_mb\": 512.5,\n  \"disk_limit_mb\": 2048,\n  \"files_used\": 1035,\n  \"files_limit\": null\n}"}],"isError":false}}
```

## Restore drill

A backup that nobody has opened is only a hope. Create a full backup in cPanel, download it, and run the drill on your own computer:

```text
$ php php/cpanel-kit.php drill /home/demo/backups/backup-12.10.2026_02-00-00_demo.tar.gz --require homedir/public_html/wp-config.php --max-age-days 7
Restore drill: backup-12.10.2026_02-00-00_demo.tar.gz
  PASS  archive: Read to the end: 3 files, 4 folders, 69 bytes.
  PASS  home folder: homedir is present.
  PASS  web files: 2 files in homedir/public_html.
  PASS  databases: Every dump ends with its "Dump completed" line (1 found).
  PASS  required: homedir/public_html/wp-config.php is present.
  PASS  age: Made 0.9 days ago (limit 7).
PASSED
```

A download that was cut short fails:

```text
$ php php/cpanel-kit.php drill /home/demo/backups/cut.tar.gz
Restore drill: cut.tar.gz
  FAIL  archive: The archive is cut short: the compressed data does not end properly.
FAILED
```

These two archives were small test files made for this page, not backups from cPanel.

| Option | Default | What it does |
|---|---|---|
| `--require PATH` | none | A path that must be in the backup. Repeatable. |
| `--max-age-days N` | off | Fails if the date in the file name is older, or more than one day in the future. The date is read as UTC. |
| `--max-gb N` | `20` | Limit for everything the drill unpacks, including an inner `homedir.tar` and its content. At most `1000000`. |
| `--workdir DIR` | system temp folder | Where to unpack. A folder inside `public_html` or `www` is refused. |
| `--strict` | off | Treats warnings as failures. |
| `--allow-empty-web` | off | Does not fail when `homedir/public_html` has no files (an account without a website). |
| `--allow-unmarked-dumps` | off | Does not fail a dump that lacks the "Dump completed" line, for dumps made without it. It then gives a warning. |
| `--keep-files` | off | Keeps the unpacked folder. |
| `--json` | off | Prints JSON, which also has the SHA-256 of the archive and the size of each database dump. |

**What is checked**

- The archive can be read to the end, and its header and compression checksums are right.
- There is a `homedir` folder or a `homedir.tar`, and `homedir/public_html` has files. An empty website fails, unless you use `--allow-empty-web`.
- Each `mysql/*.sql` file is not empty and ends with the "Dump completed" line that `mysqldump` writes last. An empty dump, a cut dump, or a dump without that line fails (a dump without the line only warns with `--allow-unmarked-dumps`, and an empty one always fails). No dump at all is a warning.
- The paths from `--require` are present, and a required file is not empty (a required folder must hold something).
- Entries that try to write outside the folder fail the drill and are not written. Links and device entries are never created.

**What a pass does not mean.** It does not prove that cPanel can restore the backup. Database dumps are not imported into a database server. Mail, DNS zones, SSL files and cron jobs are unpacked but not checked.

The unpacked files hold private data. They are deleted after the drill unless you use `--keep-files`. On Windows, names that Windows cannot store are changed.

## Limits

- **Not tried on a real account.** See the status note at the top.
- **A deploy is not atomic.** Each file is replaced by a rename, so a single file is never half written. The deploy as a whole takes the files one by one, so visitors can see a mix of old and new files for a moment.
- **Rollback is one deploy at a time**, and only as far as the backups kept.
- **Databases are not touched.** `deploy` does not change or back up any database.
- **Folders are not removed by a deploy**, even when it removes every file in them.
- **The backups are on the same account** and use its disk quota. They are not a replacement for a full backup kept somewhere else.
- **No FTP and no WHM.** The tools do not run build steps or migrations on the server.

## FAQ

### Does a dry run write anything?

The command line tool writes nothing in a dry run. The Action uploads its files to a temporary folder in the home folder of the account and removes it afterwards, also in a dry run.

### Why does my first deploy stop?

The target already has files with other content. Read the list, then add `--adopt` (in the Action, set `adopt` to `true`). The old content goes into the backup.

### The last run did not finish. What now?

Run `rollback` to see the plan, then `rollback --apply`.

### Do I need SSH?

`deploy` needs a way to run PHP on the account: SSH or cPanel's Git deployment. The Action needs SSH. The drill and the MCP server do not.

## Tests

```bash
npm test               # Node.js tests, then PHP tests
npm run readme:check   # checks this page
```

There is nothing to install first. The tests need Node.js, PHP with `zlib`, `bash` and `tar`, and they never contact a hosting server. On Windows they expect Git Bash in its default folder. One drill test needs a short temporary folder path; if it fails, set `TMP` and `TEMP` to a shorter folder.

## Contributing

Bug reports and pull requests are welcome, and reports from a real cPanel account are very useful. Remove private data before you share any output. Read [CONTRIBUTING.md](CONTRIBUTING.md) before you start, and see [CHANGELOG.md](CHANGELOG.md) for what changed.

For security problems, follow [SECURITY.md](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).

Made by [malik7mb7](https://malik7mb7.com/en/).
