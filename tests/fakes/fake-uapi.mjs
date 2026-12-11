// A fake cPanel UAPI server for tests and examples. It listens on 127.0.0.1
// only, uses invented data and knows one made-up user and token.
// Run it by hand: node tests/fakes/fake-uapi.mjs

import http from "node:http";
import { realpathSync } from "node:fs";
import { fileURLToPath } from "node:url";

export const FAKE_USER = "demo";
export const FAKE_TOKEN = "FAKETOKENFORLOCALTESTSONLY000000";

export const FAKE_DATA = {
  "Quota/get_quota_info": { megabytes_used: 512.5, megabyte_limit: "2048.00", inodes_used: 1035, inode_limit: 0 },
  "ResourceUsage/get_usages": [
    { id: "mysql_databases", description: "MySQL Databases", usage: 1, maximum: 5, formatter: null, error: null, url: "sql/index.html" },
  ],
  "DomainInfo/domains_data": [
    { domain: "example.com", type: "main_domain", documentroot: "/home/demo/public_html", ip: "192.0.2.10", user: "demo" },
    { domain: "shop.example.com", type: "sub_domain", documentroot: "/home/demo/shop", ip: "192.0.2.10", user: "demo" },
  ],
  "SSL/installed_hosts": [
    {
      servername: "example.com",
      certificate_text: "-----BEGIN CERTIFICATE-----\nMUSTNOTAPPEAR\n-----END CERTIFICATE-----",
      certificate: {
        domains: ["example.com", "www.example.com"],
        issuer: { organizationName: "Example CA", commonName: "Example CA R1" },
        not_after: 1799452800,
        is_self_signed: 0,
        is_autossl: 1,
        modulus: "MUSTNOTAPPEAR",
      },
    },
  ],
  "Mysql/list_databases": [{ database: "demo_wp", disk_usage: 1048576, users: ["demo_wpuser"] }],
  "LangPHP/php_get_vhost_versions": [
    { vhost: "example.com", version: "ea-php83", php_fpm: 1, documentroot: "/home/demo/public_html", account: "demo" },
  ],
  "Backup/list_backups": ["2026-12-01", "2026-12-08"],
  "VersionControl/retrieve": [
    {
      name: "site",
      repository_root: "/home/demo/repositories/site",
      branch: "main",
      deployable: 1,
      clone_urls: { read_write: ["ssh://MUSTNOTAPPEAR@example.com/site"], read_only: [] },
      source_repository: { url: "https://user:MUSTNOTAPPEAR@git.example.com/site.git" },
      last_update: { identifier: "2fd4e1c67a2d28fced849ee1bb76e7391b93eb12", date: 1796774400, message: "MUSTNOTAPPEAR", author: "MUSTNOTAPPEAR" },
      last_deployment: { deployment_date: 1796860800 },
    },
  ],
};

/**
 * Start the fake. `override(name, request, response)` may answer a request itself
 * by returning true.
 */
export async function startFake({ override, port = 0, wrapped = false } = {}) {
  const requests = [];
  const server = http.createServer((request, response) => {
    const url = new URL(request.url, "http://127.0.0.1");
    const name = url.pathname.replace(/^\/execute\//, "");
    requests.push({ method: request.method, name, search: url.search, authorization: request.headers.authorization });
    if (override?.(name, request, response)) return;
    if (request.headers.authorization !== `cpanel ${FAKE_USER}:${FAKE_TOKEN}`) {
      response.writeHead(401).end("Access denied");
      return;
    }
    const found = Object.hasOwn(FAKE_DATA, name);
    const body = found
      ? { status: 1, data: FAKE_DATA[name], errors: null, warnings: null, messages: null, metadata: {} }
      : { status: 0, data: null, errors: [`Unknown function ${name}`] };
    response.writeHead(200, { "Content-Type": "application/json" });
    response.end(JSON.stringify(wrapped ? { apiversion: 3, result: body } : body));
  });
  await new Promise((resolve) => server.listen(port, "127.0.0.1", resolve));
  const env = {
    CPANEL_HOST: "127.0.0.1",
    CPANEL_PORT: String(server.address().port),
    CPANEL_USER: FAKE_USER,
    CPANEL_API_TOKEN: FAKE_TOKEN,
    CPANEL_KIT_INSECURE_LOOPBACK: "1",
  };
  const close = () =>
    new Promise((resolve) => {
      server.closeAllConnections();
      server.close(resolve);
    });
  return { env, requests, close };
}

function isMain() {
  try {
    return Boolean(process.argv[1]) && realpathSync(process.argv[1]) === realpathSync(fileURLToPath(import.meta.url));
  } catch {
    return false;
  }
}

if (isMain()) {
  const fake = await startFake({ port: Number(process.env.PORT ?? 8083) });
  console.log(`Fake cPanel on http://127.0.0.1:${fake.env.CPANEL_PORT} (invented data)`);
  console.log(`CPANEL_USER=${FAKE_USER} CPANEL_API_TOKEN=${FAKE_TOKEN} CPANEL_KIT_INSECURE_LOOPBACK=1`);
}
