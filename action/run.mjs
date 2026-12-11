// The runner side of the GitHub Action: pack the files, send them over SSH,
// run the PHP tool on the hosting account, and clean up. Zero dependencies.

import { spawnSync } from "node:child_process";
import { chmodSync, mkdtempSync, readFileSync, realpathSync, rmSync, statSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const PHP_DIR = fileURLToPath(new URL("../php", import.meta.url));
/** The only remote folder this script ever removes: the one it asked mktemp to create. */
const UPLOAD_DIR = /^[A-Za-z0-9 _.:/~-]*\/\.cpanel-kit-upload\.[A-Za-z0-9]{8}$/;

/** The most output kept from one server command. The PHP tool keeps its --json output far below this. */
const MAX_OUTPUT = 64 * 1024 * 1024;

export class InputError extends Error {}

/** Quote a value for the shell on the server. */
export const quote = (value) => `'${String(value).replaceAll("'", "'\\''")}'`;

function match(name, value, pattern) {
  if (!pattern.test(value)) throw new InputError(`Input "${name}" has a value that is not allowed.`);
  return value;
}

function flag(name, value) {
  if (value === "" || value === "false") return false;
  if (value === "true") return true;
  throw new InputError(`Input "${name}" must be true or false.`);
}

/** A path below the home folder, without "." or ".." segments and not an option. */
function relativePath(name, value) {
  match(name, value, /^[A-Za-z0-9_.][A-Za-z0-9_./-]*$/);
  if (value.split("/").some((part) => part === "." || part === "..")) {
    throw new InputError(`Input "${name}" must not contain "." or "..".`);
  }
  return value;
}

/** Read and check the inputs. Nothing here is ever passed to a shell unquoted. */
export function readInputs(env) {
  const get = (name, fallback = "") => (env[`CPK_${name}`] ?? "").trim() || fallback;
  const required = (name) => {
    const value = get(name);
    if (!value) throw new InputError(`Input "${name.toLowerCase().replaceAll("_", "-")}" is required.`);
    return value;
  };
  const command = match("command", get("COMMAND", "deploy"), /^(deploy|rollback)$/);
  const inputs = {
    command,
    host: match("host", required("HOST"), /^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/),
    port: match("port", get("PORT", "22"), /^\d{1,5}$/),
    user: match("user", required("USER"), /^[A-Za-z0-9_][A-Za-z0-9_.-]*$/),
    key: required("SSH_KEY"),
    knownHosts: required("KNOWN_HOSTS"),
    target: relativePath("target", required("TARGET")),
    source: get("SOURCE", "."),
    php: match("php", get("PHP", "php"), /^[A-Za-z0-9_/][A-Za-z0-9_./-]*$/),
    apply: flag("apply", get("APPLY")),
    adopt: flag("adopt", get("ADOPT")),
    overwriteChanged: flag("overwrite-changed", get("OVERWRITE_CHANGED")),
    allowHandlerLoss: flag("allow-handler-loss", get("ALLOW_HANDLER_LOSS")),
    discardChanges: flag("discard-changes", get("DISCARD_CHANGES")),
    exclude: get("EXCLUDE")
      .split("\n")
      .map((line) => line.trim())
      .filter(Boolean)
      .map((line) => match("exclude", line, /^[A-Za-z0-9_.*?/ -]+$/)),
    keep: match("keep", get("KEEP", "5"), /^[1-9]\d{0,2}$/),
    label: match("label", get("LABEL"), /^[A-Za-z0-9._-]{0,80}$/),
    healthUrl: get("HEALTH_URL"),
  };
  if (inputs.healthUrl && !/^https:\/\/[^\s]+$/.test(inputs.healthUrl)) {
    throw new InputError('Input "health-url" must start with https://.');
  }
  return inputs;
}

export function sshArgs(inputs, keyFile, hostsFile, command) {
  return [
    "-i", keyFile,
    "-p", inputs.port,
    "-o", "BatchMode=yes",
    "-o", "IdentitiesOnly=yes",
    "-o", "StrictHostKeyChecking=yes",
    "-o", `UserKnownHostsFile=${hostsFile}`,
    "-o", "GlobalKnownHostsFile=/dev/null",
    "-o", "ConnectTimeout=30",
    `${inputs.user}@${inputs.host}`,
    command,
  ];
}

function openSsh(inputs, folder) {
  const keyFile = join(folder, "key");
  const hostsFile = join(folder, "known_hosts");
  writeFileSync(keyFile, `${inputs.key.replaceAll("\r", "")}\n`, { mode: 0o600 });
  chmodSync(keyFile, 0o600);
  writeFileSync(hostsFile, `${inputs.knownHosts.replaceAll("\r", "")}\n`, { mode: 0o600 });
  return (command, input) => {
    const result = spawnSync("ssh", sshArgs(inputs, keyFile, hostsFile, command), { input, maxBuffer: MAX_OUTPUT });
    if (result.error?.code === "ENOBUFS") {
      throw new Error("The server printed more than the runner can hold. If this was a deploy, it may have been applied: check the status on the server.");
    }
    if (result.error) throw new Error(`Cannot run ssh: ${result.error.code}`);
    return { code: result.status ?? 255, stdout: result.stdout.toString(), stderr: result.stderr.toString() };
  };
}

/** Pack the content of a folder. Runs tar inside the temporary folder. */
function pack(from, name, folder) {
  const args = ["-czf", name, "--exclude=.git", "--exclude=.env", "--exclude=.env.*", "--exclude=node_modules", "-C", from, "."];
  const result = spawnSync("tar", args, { cwd: folder });
  if (result.status !== 0) throw new Error(`tar failed: ${result.stderr?.toString().trim() ?? result.error?.code}`);
  return readFileSync(join(folder, name));
}

/**
 * Run PHP without printing warnings or notices on stdout: they would land in the
 * JSON that is read back. They go to stderr instead.
 */
export function phpCommand(inputs, dir, args) {
  return [inputs.php, "-d", "display_errors=stderr", "-d", "display_startup_errors=0", `${dir}/tool/cpanel-kit.php`, ...args]
    .map(quote)
    .join(" ");
}

/**
 * Read the JSON result from what the tool printed. If something else was printed
 * before it (a PHP warning that got through, a login banner), the last block that
 * starts at the beginning of a line and parses as an object is used.
 */
export function parseResult(text) {
  const whole = tryParse(text.trim());
  if (whole) return whole;
  const starts = [...text.matchAll(/^\{/gm)].map((m) => m.index).reverse();
  for (const start of starts) {
    const found = tryParse(text.slice(start).trim());
    if (found) return found;
  }
  return null;
}

function tryParse(text) {
  try {
    const value = JSON.parse(text);
    return value && typeof value === "object" && !Array.isArray(value) ? value : null;
  } catch {
    return null;
  }
}

function remoteCommand(inputs, dir) {
  const args = [inputs.command, "--target", inputs.target, "--json"];
  if (inputs.command === "deploy") {
    args.push("--source", `${dir}/release`, "--keep", inputs.keep);
    if (inputs.label) args.push("--label", inputs.label);
    for (const pattern of inputs.exclude) args.push("--exclude", pattern);
    if (inputs.adopt) args.push("--adopt");
    if (inputs.overwriteChanged) args.push("--overwrite-changed");
    if (inputs.allowHandlerLoss) args.push("--allow-handler-loss");
  } else if (inputs.discardChanges) {
    args.push("--discard-changes");
  }
  if (inputs.apply) args.push("--apply");
  return phpCommand(inputs, dir, args);
}

function report(result, log) {
  for (const change of result.changes ?? []) log(`  ${change.action.padEnd(7)} ${change.path}`);
  if (result.truncated) log(`Only the first part of long lists is shown (${result.changes_total ?? 0} changes in total).`);
  for (const path of result.restored ?? []) log(`  restore ${path}`);
  for (const path of result.removed ?? []) log(`  remove  ${path}`);
  for (const path of result.discarded ?? []) {
    log(`Note: ${path} was changed after the deploy${result.applied ? " (a copy was saved)." : ", so discard-changes would be needed."}`);
  }
  for (const note of result.notes ?? []) log(`Note: ${note}`);
  for (const problem of result.problems ?? []) log(`Stop: ${problem}`);
  if (result.problems?.length) log("Nothing was changed.");
  else if (!result.applied) log("Dry run: nothing was changed. Set apply to true to make the changes.");
  else log(result.backup ? `Done. Backup: ${result.backup}` : "Done. No files needed to change.");
}

async function healthy(url, fetcher) {
  for (let attempt = 0; attempt < 3; attempt++) {
    try {
      const response = await fetcher(url, { redirect: "follow", signal: AbortSignal.timeout(20000) });
      if (response.ok) return true;
    } catch {
      // Try again.
    }
    await new Promise((done) => setTimeout(done, attempt < 2 ? 2000 : 0));
  }
  return false;
}

/**
 * Run one deploy or rollback. `connect(inputs, folder)` returns a function that
 * runs a command on the server; tests pass a local fake.
 */
export async function run(env, { connect = openSsh, log = console.log, fetcher = fetch } = {}) {
  const inputs = readInputs(env);
  const folder = mkdtempSync(join(tmpdir(), "cpk-action-"));
  try {
    let release;
    if (inputs.command === "deploy") {
      const source = resolve(env.GITHUB_WORKSPACE ?? ".", inputs.source);
      if (!statSync(source, { throwIfNoEntry: false })?.isDirectory()) throw new InputError('Input "source" is not a folder.');
      release = pack(source, "release.tgz", folder);
    }
    const tool = pack(PHP_DIR, "tool.tgz", folder);
    const ssh = connect(inputs, folder);
    const must = (command, input) => {
      const result = ssh(command, input);
      if (result.code !== 0) throw new Error(`The server command failed (exit ${result.code}): ${result.stderr.trim().slice(0, 500)}`);
      return result.stdout.trim();
    };

    const dir = must('umask 077 && mktemp -d "$HOME/.cpanel-kit-upload.XXXXXXXX"').split("\n").at(-1);
    if (!UPLOAD_DIR.test(dir)) throw new Error("The server did not return the expected upload folder.");
    try {
      const unpack = (name) => `mkdir ${quote(`${dir}/${name}`)} && tar -xzf - -C ${quote(`${dir}/${name}`)}`;
      must(unpack("tool"), tool);
      if (release) must(unpack("release"), release);

      const answer = ssh(remoteCommand(inputs, dir));
      const result = parseResult(answer.stdout);
      if (result === null) {
        log(answer.stdout.trim());
        throw new Error(answer.stderr.trim().slice(0, 1000) || `The tool failed with exit ${answer.code}.`);
      }
      report(result, log);
      if (answer.code !== 0) return 1;

      if (inputs.command === "deploy" && inputs.healthUrl && result.applied && result.backup) {
        if (await healthy(inputs.healthUrl, fetcher)) {
          log("Health check passed.");
        } else {
          log("Health check failed. Rolling back this deploy.");
          const undone = ssh(phpCommand(inputs, dir, ["rollback", "--target", inputs.target, "--backup", result.backup, "--apply", "--json"]));
          log(undone.code === 0 ? "Rolled back." : `Rollback failed: ${undone.stderr.trim().slice(0, 1000)}`);
          return 1;
        }
      }
      return 0;
    } finally {
      const cleanup = ssh(`rm -rf -- ${quote(dir)}`);
      if (cleanup.code !== 0) log(`Warning: the upload folder could not be removed: ${dir}`);
    }
  } finally {
    rmSync(folder, { recursive: true, force: true });
  }
}

function isMain() {
  try {
    return Boolean(process.argv[1]) && realpathSync(process.argv[1]) === realpathSync(fileURLToPath(import.meta.url));
  } catch {
    return false;
  }
}

if (isMain()) {
  run(process.env).then(
    (code) => (process.exitCode = code),
    (error) => {
      console.error(`cpanel-kit: ${error.message}`);
      process.exitCode = 1;
    },
  );
}
