// A small, read-only client for the cPanel UAPI. Zero dependencies.

import http from "node:http";
import https from "node:https";

/** The only calls this client can make. All of them read. */
export const ALLOWED_CALLS = Object.freeze([
  "Quota/get_quota_info",
  "ResourceUsage/get_usages",
  "DomainInfo/domains_data",
  "SSL/installed_hosts",
  "Mysql/list_databases",
  "LangPHP/php_get_vhost_versions",
  "Backup/list_backups",
  "VersionControl/retrieve",
]);

const LOOPBACK = new Set(["127.0.0.1", "localhost"]);
const MAX_BYTES = 5 * 1024 * 1024;

/** An error whose message is safe to show to the user. */
export class UapiError extends Error {}

/** Read the connection settings from environment variables. */
export function configFromEnv(env) {
  const host = env.CPANEL_HOST ?? "";
  const user = env.CPANEL_USER ?? "";
  const token = env.CPANEL_API_TOKEN ?? "";
  const missing = [
    ["CPANEL_HOST", host],
    ["CPANEL_USER", user],
    ["CPANEL_API_TOKEN", token],
  ]
    .filter(([, value]) => !value)
    .map(([name]) => name);
  if (missing.length) throw new UapiError(`Not configured. Set ${missing.join(", ")}.`);
  if (!/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/.test(host)) {
    throw new UapiError("CPANEL_HOST must be a host name only, without https://, port or path.");
  }
  if (!/^[A-Za-z0-9_.-]+$/.test(user)) throw new UapiError("CPANEL_USER has characters that a cPanel user name cannot have.");
  if (!/^[A-Za-z0-9]{8,}$/.test(token)) throw new UapiError("CPANEL_API_TOKEN does not look like a cPanel API token.");
  const port = Number(env.CPANEL_PORT ?? 2083);
  if (!Number.isInteger(port) || port < 1 || port > 65535) throw new UapiError("CPANEL_PORT must be a port number.");
  // Plain HTTP exists only so that tests can use a fake server on this computer.
  const insecure = env.CPANEL_KIT_INSECURE_LOOPBACK === "1" && LOOPBACK.has(host);
  return { host, user, token, port, insecure };
}

/** Remove control characters, cut long text, and hide the token. */
export function safeText(value, token, limit = 300) {
  let text = String(value);
  if (token) text = text.replaceAll(token, "[hidden]");
  return text.replace(/[\u0000-\u001f\u007f-\u009f]+/g, " ").slice(0, limit);
}

function get(config, path, timeoutMs) {
  const transport = config.insecure ? http : https;
  return new Promise((resolve, reject) => {
    const request = transport.request(
      {
        host: config.host,
        port: config.port,
        method: "GET",
        path,
        headers: { Authorization: `cpanel ${config.user}:${config.token}`, Accept: "application/json" },
        // Stays on even if NODE_TLS_REJECT_UNAUTHORIZED=0 is set.
        rejectUnauthorized: true,
        signal: AbortSignal.timeout(timeoutMs),
      },
      (response) => {
        // Redirects are not followed, so the token only ever goes to this host.
        if (response.statusCode !== 200) {
          response.resume();
          const hint = response.statusCode === 401 || response.statusCode === 403 ? " Check the user name and token." : "";
          reject(new UapiError(`The server answered with HTTP ${response.statusCode}.${hint}`));
          return;
        }
        const chunks = [];
        let size = 0;
        response.on("data", (chunk) => {
          size += chunk.length;
          if (size > MAX_BYTES) {
            reject(new UapiError("The server answer is too large."));
            request.destroy();
            return;
          }
          chunks.push(chunk);
        });
        response.on("end", () => resolve(Buffer.concat(chunks).toString("utf8")));
        response.on("error", () => reject(new UapiError("The connection was cut.")));
      },
    );
    request.on("error", (error) => {
      const reason = error.name === "AbortError" ? "timed out" : (error.code ?? "failed");
      reject(new UapiError(`The request to ${config.host}:${config.port} ${reason}.`));
    });
    request.end();
  });
}

/** Call one allowed UAPI function and return its data. */
export async function call(config, name, params = {}, { timeoutMs = 30000 } = {}) {
  if (!ALLOWED_CALLS.includes(name)) throw new UapiError(`This call is not allowed: ${name}`);
  const query = new URLSearchParams(params).toString();
  const body = await get(config, `/execute/${name}${query ? `?${query}` : ""}`, timeoutMs);
  let json;
  try {
    json = JSON.parse(body);
  } catch {
    throw new UapiError("The server did not answer with JSON. Check the host and port.");
  }
  // The published schema wraps the answer in "result"; accept it with or without.
  const result = json?.result ?? json;
  if (result?.status !== 1) {
    const errors = Array.isArray(result?.errors) ? result.errors.join("; ") : "no details";
    throw new UapiError(`cPanel refused ${name}: ${safeText(errors, config.token)}`);
  }
  return result.data;
}
