// The tools of the MCP server. Each one makes a fixed read call and returns
// only the fields listed here, so nothing else from the account leaks out.

import { call, safeText } from "./uapi.mjs";

const list = (value) => (Array.isArray(value) ? value : []);
const text = (value) => (value === undefined || value === null ? null : safeText(value, "", 300));
const num = (value) => (value === undefined || value === null || value === "" || !Number.isFinite(Number(value)) ? null : Number(value));
/** cPanel writes 0 for "no limit". */
const limit = (value) => num(value) || null;
const date = (seconds) => {
  const value = num(seconds);
  return value ? new Date(value * 1000).toISOString() : null;
};

function domains(data) {
  // "list" format returns an array; the default format groups by kind.
  const entries = Array.isArray(data)
    ? data
    : [data?.main_domain, ...list(data?.addon_domains), ...list(data?.parked_domains), ...list(data?.sub_domains)].filter(Boolean);
  return entries.map((entry) =>
    typeof entry === "string"
      ? { domain: text(entry) }
      : { domain: text(entry.domain), type: text(entry.type), document_root: text(entry.documentroot) },
  );
}

export const TOOLS = [
  {
    name: "cpanel_quota",
    title: "Disk and file quota",
    description: "Disk space and file (inode) use of the hosting account, with limits. A null limit means unlimited.",
    call: "Quota/get_quota_info",
    shape: (d) => ({
      disk_used_mb: num(d?.megabytes_used),
      disk_limit_mb: limit(d?.megabyte_limit),
      files_used: num(d?.inodes_used),
      files_limit: limit(d?.inode_limit),
    }),
  },
  {
    name: "cpanel_resource_usage",
    title: "Account resource usage",
    description: "Usage and maximum of account resources such as databases, email accounts and bandwidth.",
    call: "ResourceUsage/get_usages",
    shape: (d) =>
      list(d).map((u) => ({
        id: text(u.id),
        description: text(u.description),
        usage: num(u.usage),
        maximum: num(u.maximum),
        unit_format: text(u.formatter),
        error: text(u.error),
      })),
  },
  {
    name: "cpanel_domains",
    title: "Domains and document roots",
    description: "The account's main, addon, parked and sub domains and the folder each one serves.",
    call: "DomainInfo/domains_data",
    params: { format: "list" },
    shape: domains,
  },
  {
    name: "cpanel_ssl",
    title: "SSL certificates",
    description: "The certificate installed for each website: domains, issuer, expiry date and days left.",
    call: "SSL/installed_hosts",
    shape: (d, now) =>
      list(d).map((host) => {
        const cert = host.certificate ?? {};
        const expires = num(cert.not_after);
        return {
          website: text(host.servername),
          certificate_domains: list(cert.domains).map(text),
          issuer: text(cert.issuer?.organizationName ?? cert.issuer?.commonName),
          expires: date(expires),
          days_left: expires ? Math.floor((expires * 1000 - now) / 86400000) : null,
          self_signed: Boolean(num(cert.is_self_signed)),
          auto_ssl: Boolean(num(cert.is_autossl)),
        };
      }),
  },
  {
    name: "cpanel_databases",
    title: "MySQL databases",
    description: "MySQL database names, size on disk and number of database users.",
    call: "Mysql/list_databases",
    shape: (d) => list(d).map((db) => ({ database: text(db.database), size_bytes: num(db.disk_usage), users: list(db.users).length })),
  },
  {
    name: "cpanel_php_versions",
    title: "PHP versions",
    description: "The PHP version of each website of the account, and whether PHP-FPM is on.",
    call: "LangPHP/php_get_vhost_versions",
    shape: (d) =>
      list(d).map((v) => ({
        website: text(v.vhost),
        php: text(v.version),
        php_fpm: Boolean(num(v.php_fpm)),
        document_root: text(v.documentroot),
      })),
  },
  {
    name: "cpanel_backups",
    title: "Backups on the server",
    description: "Dates of the backups that cPanel lists for the account. It does not prove that they can be restored.",
    call: "Backup/list_backups",
    shape: (d) => list(d).map(text),
  },
  {
    name: "cpanel_git_repositories",
    title: "Git repositories",
    description: "Git repositories managed by cPanel: branch, latest commit id and last deployment date.",
    call: "VersionControl/retrieve",
    // Clone URLs can hold passwords, and commit messages are free text: neither is returned.
    shape: (d) =>
      list(d).map((repo) => ({
        name: text(repo.name),
        path: text(repo.repository_root),
        branch: text(repo.branch),
        deployable: Boolean(num(repo.deployable)),
        latest_commit: text(repo.last_update?.identifier),
        latest_commit_date: date(repo.last_update?.date),
        last_deployment: date(repo.last_deployment?.deployment_date),
      })),
  },
];

export async function runTool(tool, config, now = Date.now()) {
  const data = await call(config, tool.call, tool.params);
  return tool.shape(data, now);
}
