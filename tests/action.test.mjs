// The Action is run against a fake server: "ssh" runs the commands in a local
// shell whose home folder is a temporary folder. Nothing leaves this computer.

import { spawnSync } from "node:child_process";
import { existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, realpathSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import test from "node:test";
import assert from "node:assert/strict";
import { InputError, parseResult, phpCommand, quote, readInputs, report, run, sourceFolder, sshArgs } from "../action/run.mjs";

// On Windows a bare "bash" may be the Linux subsystem, so name Git's shell.
const SHELL = process.platform === "win32" ? "C:/Program Files/Git/bin/bash.exe" : "bash";
const hasTools = spawnSync(SHELL, ["-c", "command -v php && command -v tar"]).status === 0;
const skip = hasTools ? false : "needs bash, tar and php";

const base = {
  CPK_HOST: "server.example.com",
  CPK_USER: "demo",
  CPK_SSH_KEY: "FAKE-KEY-FOR-TESTS",
  CPK_KNOWN_HOSTS: "server.example.com ssh-ed25519 AAAAFAKE",
  CPK_TARGET: "public_html",
};

function setup() {
  const root = realpathSync(mkdtempSync(join(tmpdir(), "cpk-gh-"))).replaceAll("\\", "/");
  const home = `${root}/home`;
  const workspace = `${root}/workspace`;
  mkdirSync(`${home}/public_html`, { recursive: true });
  mkdirSync(`${workspace}/.git`, { recursive: true });
  writeFileSync(`${workspace}/index.html`, "new page");
  writeFileSync(`${workspace}/.env`, "SECRET=do-not-send");
  writeFileSync(`${workspace}/.git/config`, "x");

  const commands = [];
  const lines = [];
  const connect = () => (command, input) => {
    commands.push(command);
    const result = spawnSync(SHELL, ["-c", command], { input, env: { ...process.env, HOME: home } });
    return { code: result.status, stdout: result.stdout.toString(), stderr: result.stderr.toString() };
  };
  const go = (extra = {}, options = {}) =>
    run({ ...base, GITHUB_WORKSPACE: workspace, ...extra }, { connect, log: (line) => lines.push(line), ...options });
  const uploads = () => readdirSync(home).filter((name) => name.startsWith(".cpanel-kit-upload"));
  const cleanup = () => rmSync(root, { recursive: true, force: true });
  return { home, workspace, commands, lines, go, uploads, cleanup };
}

test("dry run by default: shows the plan, changes nothing, removes the upload", { skip }, async () => {
  const s = setup();
  try {
    assert.equal(await s.go(), 0);
    assert.deepEqual(readdirSync(`${s.home}/public_html`), []);
    assert.ok(s.lines.includes("  create  index.html"), s.lines.join("\n"));
    assert.ok(!s.lines.some((line) => line.includes(".env")));
    assert.match(s.lines.at(-1), /Dry run/);
    assert.deepEqual(s.uploads(), []);
    assert.ok(!s.commands.some((c) => c.includes("--apply")));
  } finally {
    s.cleanup();
  }
});

test("apply deploys, and the rollback command puts the files back", { skip }, async () => {
  const s = setup();
  try {
    writeFileSync(`${s.home}/public_html/index.html`, "old page");
    assert.equal(await s.go({ CPK_APPLY: "true" }), 1);
    assert.equal(readFileSync(`${s.home}/public_html/index.html`, "utf8"), "old page");
    assert.ok(s.lines.some((line) => line.startsWith("Stop:") && line.includes("--adopt")));

    assert.equal(await s.go({ CPK_APPLY: "true", CPK_ADOPT: "true", CPK_LABEL: "abc123" }), 0, s.lines.join("\n"));
    assert.equal(readFileSync(`${s.home}/public_html/index.html`, "utf8"), "new page");
    assert.ok(!existsSync(`${s.home}/public_html/.env`));

    writeFileSync(`${s.home}/public_html/index.html`, "edited on the server");
    assert.equal(await s.go({ CPK_COMMAND: "rollback" }), 0);
    assert.ok(s.lines.some((line) => line.includes("index.html was changed after the deploy")), s.lines.join("\n"));
    writeFileSync(`${s.home}/public_html/index.html`, "new page");
    assert.equal(await s.go({ CPK_COMMAND: "rollback", CPK_APPLY: "true" }), 0, s.lines.join("\n"));
    assert.match(s.lines.at(-1), /^Rolled back using backup \d{6}-/, "a rollback does not claim to make a backup");
    assert.equal(readFileSync(`${s.home}/public_html/index.html`, "utf8"), "old page");
    assert.deepEqual(s.uploads(), []);
  } finally {
    s.cleanup();
  }
});

test("a failed health check rolls the deploy back", { skip }, async () => {
  const s = setup();
  try {
    const bad = async () => ({ ok: false });
    const code = await s.go({ CPK_APPLY: "true", CPK_HEALTH_URL: "https://example.com/health" }, { fetcher: bad });
    assert.equal(code, 1);
    assert.ok(s.lines.includes("Rolled back."), s.lines.join("\n"));
    assert.deepEqual(readdirSync(`${s.home}/public_html`), []);
    const good = async () => ({ ok: true });
    assert.equal(await s.go({ CPK_APPLY: "true", CPK_HEALTH_URL: "https://example.com/health" }, { fetcher: good }), 0);
    assert.equal(readFileSync(`${s.home}/public_html/index.html`, "utf8"), "new page");
  } finally {
    s.cleanup();
  }
});

test("a refusal on the server fails the step and still cleans up", { skip }, async () => {
  const s = setup();
  try {
    await assert.rejects(() => s.go({ CPK_TARGET: "missing-folder" }), /does not exist/);
    assert.deepEqual(s.uploads(), []);
  } finally {
    s.cleanup();
  }
});

test("an unexpected upload folder name is never removed", async () => {
  const commands = [];
  const connect = () => (command) => {
    commands.push(command);
    return { code: 0, stdout: "/home/demo\n", stderr: "" };
  };
  await assert.rejects(() => run({ ...base, CPK_COMMAND: "rollback" }, { connect, log() {} }), /expected upload folder/);
  assert.equal(commands.length, 1);
});

test("inputs that could reach the shell or the home folder are refused", () => {
  const cases = {
    CPK_HOST: ["-oProxyCommand=x", "a b", "a;b", "user@host", ""],
    CPK_USER: ["-l", "a b", "a;b"],
    CPK_TARGET: ["/", "/home/demo", "../x", "public_html/..", ".", "--apply", "a;rm", "$(id)", "~", ""],
    CPK_PHP: ["php; id", "-r"],
    CPK_PORT: ["22 -x"],
    CPK_APPLY: ["yes", "1"],
    CPK_EXCLUDE: ["$(id)", "a\n`id`"],
    CPK_KEEP: ["0", "-1"],
    CPK_COMMAND: ["status; id"],
    CPK_HEALTH_URL: ["http://example.com", "file:///etc/passwd"],
    CPK_KNOWN_HOSTS: [""],
  };
  for (const [name, values] of Object.entries(cases)) {
    for (const value of values) {
      assert.throws(() => readInputs({ ...base, [name]: value }), InputError, `${name}=${value}`);
    }
  }
  const inputs = readInputs(base);
  assert.equal(inputs.apply, false);
  assert.equal(inputs.port, "22");
});

test("ssh checks the host key and never asks for a password", () => {
  const args = sshArgs(readInputs(base), "/tmp/key", "/tmp/hosts", "true");
  for (const option of ["BatchMode=yes", "StrictHostKeyChecking=yes", "UserKnownHostsFile=/tmp/hosts", "IdentitiesOnly=yes"]) {
    assert.ok(args.includes(option), option);
  }
  assert.deepEqual(args.slice(-2), ["demo@server.example.com", "true"]);
  assert.equal(quote("it's"), "'it'\\''s'");
});

test("PHP is told to keep warnings off stdout", () => {
  const inputs = readInputs(base);
  const command = phpCommand(inputs, "/home/demo/.cpanel-kit-upload.abcd1234", ["status", "--json"]);
  assert.match(command, /'-d' 'display_errors=stderr' '-d' 'display_startup_errors=0'/);
});

test("the result is found even when something else is printed before it", () => {
  const json = JSON.stringify({ applied: true, backup: "000001-x" }, null, 2);
  assert.deepEqual(parseResult(json).backup, "000001-x");
  assert.deepEqual(parseResult(`\nWarning: Undefined variable $x in /a/b.php on line 3\n${json}\n`).backup, "000001-x");
  assert.deepEqual(parseResult(`{ not json }\nNotice: {x}\n${json}\n`).backup, "000001-x");
  assert.equal(parseResult("Warning only"), null);
  assert.equal(parseResult(""), null);
  assert.equal(parseResult("[1,2]"), null);
});

test("a PHP warning on stdout does not make an applied deploy look failed, and the health rollback still runs", { skip }, async () => {
  const s = setup();
  try {
    const noisy = () => (command, input) => {
      s.commands.push(command);
      const result = spawnSync(SHELL, ["-c", command], { input, env: { ...process.env, HOME: s.home } });
      let stdout = result.stdout.toString();
      if (command.includes("cpanel-kit.php")) stdout = `PHP Warning:  Undefined array key "x" in /tool/a.php on line 9\nDeprecated: y\n${stdout}`;
      return { code: result.status, stdout, stderr: result.stderr.toString() };
    };
    const bad = async () => ({ ok: false });
    const code = await s.go({ CPK_APPLY: "true", CPK_HEALTH_URL: "https://example.com/health" }, { connect: noisy, fetcher: bad });
    assert.equal(code, 1);
    assert.ok(s.lines.includes("Rolled back."), s.lines.join("\n"));
    assert.deepEqual(readdirSync(`${s.home}/public_html`), []);
    assert.equal(await s.go({ CPK_APPLY: "true" }, { connect: noisy }), 0, s.lines.join("\n"));
    assert.equal(readFileSync(`${s.home}/public_html/index.html`, "utf8"), "new page");
    assert.ok(s.commands.every((c) => !c.includes("cpanel-kit.php") || c.includes("display_errors=stderr")));
  } finally {
    s.cleanup();
  }
});

test("the result is found even when something else is printed after it", () => {
  const json = JSON.stringify({ applied: true, backup: "000001-x", changes: [{ path: "a", action: "create" }] }, null, 2);
  assert.equal(parseResult(`${json}\nlogout\n`).backup, "000001-x");
  assert.equal(parseResult(`Banner {x}\n${json}\nConnection to host closed.\n}\n`).backup, "000001-x");
  assert.equal(parseResult(`{\n"a": 1\n}\nnoise\n${json}\nbye\n`).backup, "000001-x", "the last block wins");
});

test("text after the JSON does not make an applied deploy look failed", { skip }, async () => {
  const s = setup();
  try {
    const trailing = () => (command, input) => {
      s.commands.push(command);
      const result = spawnSync(SHELL, ["-c", command], { input, env: { ...process.env, HOME: s.home } });
      let stdout = result.stdout.toString();
      if (command.includes("cpanel-kit.php")) stdout += "Thank you for using this host.\n";
      return { code: result.status, stdout, stderr: result.stderr.toString() };
    };
    const bad = async () => ({ ok: false });
    const code = await s.go({ CPK_APPLY: "true", CPK_HEALTH_URL: "https://example.com/health" }, { connect: trailing, fetcher: bad });
    assert.equal(code, 1);
    assert.ok(s.lines.includes("Rolled back."), s.lines.join("\n"));
    assert.deepEqual(readdirSync(`${s.home}/public_html`), []);
  } finally {
    s.cleanup();
  }
});

test("a rollback report names the backup it used, in the words of the PHP tool", () => {
  const lines = [];
  report({ applied: true, backup: "000002-b", restored: ["index.html"], removed: [], discarded: [] }, (l) => lines.push(l), "rollback");
  assert.deepEqual(lines, ["  restore index.html", "Rolled back using backup 000002-b."]);
  lines.length = 0;
  report({ applied: false, backup: "000002-b", restored: [], removed: [], discarded: [] }, (l) => lines.push(l), "rollback");
  assert.match(lines.at(-1), /^Dry run for backup 000002-b: nothing was changed/);
});

test("the source must stay inside the workspace", () => {
  const root = realpathSync(mkdtempSync(join(tmpdir(), "cpk-src-")));
  try {
    mkdirSync(join(root, "workspace", "site"), { recursive: true });
    mkdirSync(join(root, "outside"));
    const env = { GITHUB_WORKSPACE: join(root, "workspace") };
    assert.equal(sourceFolder(env, "site"), join(root, "workspace", "site"));
    assert.equal(sourceFolder(env, "."), join(root, "workspace"));
    for (const bad of ["..", "../outside", join(root, "outside"), "site/../../outside"]) {
      assert.throws(() => sourceFolder(env, bad), /inside the workspace/, bad);
    }
    assert.throws(() => sourceFolder(env, "missing"), /not a folder/);
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});

test("a deploy from outside the workspace is refused before anything is sent", async () => {
  const commands = [];
  const connect = () => (command) => {
    commands.push(command);
    return { code: 0, stdout: "", stderr: "" };
  };
  await assert.rejects(() => run({ ...base, GITHUB_WORKSPACE: process.cwd(), CPK_SOURCE: ".." }, { connect, log() {} }), /inside the workspace/);
  assert.equal(commands.length, 0);
});

test("ssh gives up on a connection that goes silent", () => {
  const args = sshArgs(readInputs(base), "/tmp/key", "/tmp/hosts", "true");
  assert.ok(args.includes("ServerAliveInterval=30"));
  assert.ok(args.includes("ServerAliveCountMax=4"));
});

test("a cleanup that cannot run does not hide the error of the run", async () => {
  let calls = 0;
  const connect = () => (command) => {
    calls++;
    if (command.startsWith("umask")) return { code: 0, stdout: "/home/demo/.cpanel-kit-upload.abcd1234\n", stderr: "" };
    if (command.startsWith("rm ")) throw new Error("Cannot run ssh: EPIPE");
    return { code: 3, stdout: "", stderr: "tar: broken" };
  };
  const lines = [];
  await assert.rejects(() => run({ ...base, CPK_COMMAND: "rollback" }, { connect, log: (l) => lines.push(l) }), /exit 3\): tar: broken/);
  assert.ok(lines.some((l) => l.startsWith("Warning: the upload folder could not be removed")));
  assert.equal(calls, 3);
});
