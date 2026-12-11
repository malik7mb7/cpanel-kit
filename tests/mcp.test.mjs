import { spawn } from "node:child_process";
import { createInterface } from "node:readline";
import { fileURLToPath } from "node:url";
import test, { after, before } from "node:test";
import assert from "node:assert/strict";
import { handleLine } from "../mcp/server.mjs";
import { TOOLS } from "../mcp/tools.mjs";
import { ALLOWED_CALLS, call, configFromEnv } from "../mcp/uapi.mjs";
import { FAKE_DATA, FAKE_TOKEN, startFake } from "./fakes/fake-uapi.mjs";

let fake;
before(async () => {
  fake = await startFake();
});
after(() => fake.close());

const meta = {
  "io.modelcontextprotocol/protocolVersion": "2026-07-28",
  "io.modelcontextprotocol/clientCapabilities": {},
};
const send = async (method, params, env = fake.env, id = 1) =>
  JSON.parse(await handleLine(JSON.stringify({ jsonrpc: "2.0", id, method, params }), env));
const callTool = async (name, env) => (await send("tools/call", { name, arguments: {} }, env)).result;

test("legacy clients: initialize, then list the tools", async () => {
  const init = await send("initialize", { protocolVersion: "2025-06-18", capabilities: {} });
  assert.equal(init.result.protocolVersion, "2025-06-18");
  assert.equal(init.result.serverInfo.name, "cpanel-kit");
  assert.equal((await send("initialize", { protocolVersion: "1999-01-01" })).result.protocolVersion, "2025-11-25");
  assert.equal((await send("initialize", { protocolVersion: "2025-03-26" })).result.protocolVersion, "2025-11-25");
  const { result } = await send("tools/list");
  assert.equal(result.tools.length, TOOLS.length);
  assert.equal(result.resultType, undefined);
  assert.ok(result.tools.every((t) => t.annotations.readOnlyHint === true && t.inputSchema.additionalProperties === false));
  assert.deepEqual((await send("ping")).result, {});
});

test("2026-07-28 clients: discover, per-request version, result type", async () => {
  const { result } = await send("server/discover", { _meta: meta });
  assert.deepEqual(result.supportedVersions, ["2026-07-28"]);
  assert.equal(result.resultType, "complete");
  assert.equal(result._meta["io.modelcontextprotocol/serverInfo"].name, "cpanel-kit");
  assert.equal(result.cacheScope, "private");
  const listed = (await send("tools/list", { _meta: meta })).result;
  assert.equal(listed.resultType, "complete");
  assert.equal(listed.ttlMs, 3600000);
  const old = await send("tools/list", { _meta: { ...meta, "io.modelcontextprotocol/protocolVersion": "1900-01-01" } });
  assert.equal(old.error.code, -32022);
  assert.deepEqual(old.error.data.supported, ["2026-07-28"]);
  const bare = await send("tools/list", { _meta: { "io.modelcontextprotocol/protocolVersion": "2026-07-28" } });
  assert.equal(bare.error.code, -32602);
  assert.equal((await send("server/discover")).error.code, -32602);
  assert.equal((await send("initialize", { _meta: meta })).error.code, -32601);
});

test("protocol errors", async () => {
  assert.equal(JSON.parse(await handleLine("{nope", fake.env)).error.code, -32700);
  assert.equal(JSON.parse(await handleLine("[1]", fake.env)).error.code, -32600);
  assert.equal(JSON.parse(await handleLine("null", fake.env)).error.code, -32600);
  assert.equal(await handleLine('{"jsonrpc":"2.0","method":"notifications/initialized"}', fake.env), null);
  assert.equal((await send("resources/list")).error.code, -32601);
  assert.equal((await send("tools/call", { name: "cpanel_delete" })).error.code, -32602);
  assert.equal((await send("tools/call", { name: "cpanel_quota", arguments: { user: "root" } })).error.code, -32602);
});

test("every tool works, makes only its GET call and returns only chosen fields", async () => {
  fake.requests.length = 0;
  const outputs = {};
  for (const tool of TOOLS) {
    const result = await callTool(tool.name);
    assert.equal(result.isError, false, `${tool.name}: ${result.content[0].text}`);
    assert.ok(!result.content[0].text.includes("MUSTNOTAPPEAR"), tool.name);
    assert.ok(!result.content[0].text.includes(FAKE_TOKEN), tool.name);
    outputs[tool.name] = JSON.parse(result.content[0].text);
  }
  assert.ok(fake.requests.every((r) => r.method === "GET"));
  assert.deepEqual(fake.requests.map((r) => r.name), TOOLS.map((t) => t.call));
  assert.deepEqual(outputs.cpanel_quota, { disk_used_mb: 512.5, disk_limit_mb: 2048, files_used: 1035, files_limit: null });
  assert.equal(outputs.cpanel_domains[1].document_root, "/home/demo/shop");
  assert.equal(outputs.cpanel_databases[0].users, 1);
  assert.equal(outputs.cpanel_ssl[0].issuer, "Example CA");
  assert.match(outputs.cpanel_ssl[0].expires, /^2027-01-09T/);
  assert.equal(outputs.cpanel_git_repositories[0].latest_commit.length, 40);
  assert.deepEqual(outputs.cpanel_backups, FAKE_DATA["Backup/list_backups"]);
});

test("the call list only holds read functions", async () => {
  assert.deepEqual([...ALLOWED_CALLS].sort(), TOOLS.map((t) => t.call).sort());
  for (const name of ALLOWED_CALLS) {
    assert.match(name.split("/")[1], /^(get_|list_|installed_|retrieve$|domains_data$|php_get_)/);
  }
  const config = configFromEnv(fake.env);
  await assert.rejects(() => call(config, "Fileman/delete_file"), /not allowed/);
  await assert.rejects(() => call(config, "Quota/get_quota_info/../../Tokens/create_full_access"), /not allowed/);
});

test("answers wrapped in a result object are read too", async () => {
  const wrapped = await startFake({ wrapped: true });
  try {
    const result = await callTool("cpanel_quota", wrapped.env);
    assert.equal(JSON.parse(result.content[0].text).files_used, 1035);
  } finally {
    await wrapped.close();
  }
});

test("the token never shows in errors", async () => {
  const echo = await startFake({
    override(name, request, response) {
      response.writeHead(200, { "Content-Type": "application/json" });
      response.end(JSON.stringify({ status: 0, errors: [`bad header ${request.headers.authorization}\u001b[31m`] }));
      return true;
    },
  });
  try {
    const result = await callTool("cpanel_quota", echo.env);
    assert.equal(result.isError, true);
    assert.match(result.content[0].text, /refused Quota\/get_quota_info: bad header cpanel demo:\[hidden\]/);
    assert.ok(!JSON.stringify(result).includes(FAKE_TOKEN));
    assert.ok(!result.content[0].text.includes("\u001b"));
  } finally {
    await echo.close();
  }
  // Even a request that carries the token is answered without it.
  const line = await handleLine(JSON.stringify({ jsonrpc: "2.0", id: FAKE_TOKEN, method: "x" }), fake.env);
  assert.ok(!line.includes(FAKE_TOKEN));
});

test("a token hidden in returned data is removed from the output", async () => {
  const leaky = await startFake({
    override(name, request, response) {
      response.writeHead(200, { "Content-Type": "application/json" });
      response.end(JSON.stringify({ status: 1, data: [FAKE_TOKEN] }));
      return true;
    },
  });
  try {
    const line = await handleLine(
      JSON.stringify({ jsonrpc: "2.0", id: 1, method: "tools/call", params: { name: "cpanel_backups" } }),
      leaky.env,
    );
    assert.ok(!line.includes(FAKE_TOKEN));
    assert.ok(line.includes("[hidden]"));
  } finally {
    await leaky.close();
  }
});

test("bad answers become short errors: redirect, 401, HTML, too large", async () => {
  const cases = [
    [(res) => res.writeHead(302, { Location: "http://127.0.0.1:1/steal" }).end(), /HTTP 302/],
    [(res) => res.writeHead(401).end("MUSTNOTAPPEAR"), /HTTP 401\. Check/],
    [(res) => res.writeHead(200).end("<html>MUSTNOTAPPEAR login</html>"), /did not answer with JSON/],
    [(res) => res.writeHead(200).end("x".repeat(6 * 1024 * 1024)), /too large/],
  ];
  for (const [answer, expected] of cases) {
    const server = await startFake({
      override(name, request, response) {
        answer(response);
        return true;
      },
    });
    try {
      const result = await callTool("cpanel_quota", server.env);
      assert.equal(result.isError, true);
      assert.match(result.content[0].text, expected);
      assert.ok(!result.content[0].text.includes("MUSTNOTAPPEAR"));
      assert.equal(server.requests.length, 1);
    } finally {
      await server.close();
    }
  }
});

test("settings are checked, and plain HTTP is only for loopback tests", async () => {
  const base = { CPANEL_HOST: "host.example.com", CPANEL_USER: "demo", CPANEL_API_TOKEN: FAKE_TOKEN };
  assert.equal(configFromEnv(base).port, 2083);
  assert.equal(configFromEnv({ ...base, CPANEL_KIT_INSECURE_LOOPBACK: "1" }).insecure, false);
  assert.throws(() => configFromEnv({}), /CPANEL_HOST, CPANEL_USER, CPANEL_API_TOKEN/);
  for (const host of ["https://x.com", "x.com/path", "x.com:2083", "user@x.com", "a b", "-x"]) {
    assert.throws(() => configFromEnv({ ...base, CPANEL_HOST: host }), /host name only/, host);
  }
  assert.throws(() => configFromEnv({ ...base, CPANEL_USER: "a:b" }), /CPANEL_USER/);
  assert.throws(() => configFromEnv({ ...base, CPANEL_API_TOKEN: "abc\r\nX: 1" }), /API token/);
  assert.throws(() => configFromEnv({ ...base, CPANEL_PORT: "70000" }), /port/);
  const missing = await callTool("cpanel_quota", {});
  assert.equal(missing.isError, true);
  assert.match(missing.content[0].text, /Not configured/);
});

test("runs over stdio as a real process", async () => {
  const script = fileURLToPath(new URL("../mcp/server.mjs", import.meta.url));
  const child = spawn(process.execPath, [script], { env: { ...process.env, ...fake.env } });
  let stderr = "";
  child.stderr.on("data", (chunk) => (stderr += chunk));
  const answers = createInterface({ input: child.stdout })[Symbol.asyncIterator]();
  try {
    child.stdin.write('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}\n');
    assert.equal(JSON.parse((await answers.next()).value).id, 1);
    child.stdin.write('{"jsonrpc":"2.0","method":"notifications/initialized"}\n');
    child.stdin.write('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"cpanel_php_versions"}}\n');
    const answer = JSON.parse((await answers.next()).value);
    assert.match(answer.result.content[0].text, /ea-php83/);
  } finally {
    child.stdin.end();
  }
  await new Promise((resolve) => child.on("close", resolve));
  assert.equal(child.exitCode, 0);
  assert.equal(stderr, "");
});
