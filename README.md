# botWarden — security and crawler policy management for Grav 2

**Version 1.3.2** — maintained continuation of GRVHulk 1.1 for Grav 2.

botWarden helps you block unwanted IP addresses, filter abusive requests and manage crawler access on your Grav site. Manage local blocks from Admin2 and optionally connect AbuseIPDB, CrowdSec or Known Agents.

## Features

- Local SQLite IP blocking, block history, manual blocks, URI filters, CIDR whitelist and trusted-proxy handling
- AbuseIPDB bulk blacklist and deferred IP reporting
- CrowdSec CTI/LAPI checks with quotas and caching
- Known Agents crawler User-Agent blocking
- **Opt-in** `robots.txt` rules with markers `# botWarden:START` / `# botWarden:END`
- **Opt-in** visit reporting to a Known Agents project
- Grav 2 API and Admin2 management page (sidebar, local blocks, history, statistics, legacy import)
- GRVHulk migration: detection, preview, explicit confirmation, backups and data import

This is an application-layer plugin, **not** a network firewall. `robots.txt` directives are voluntary requests to compliant crawlers and do not enforce access control.

## Requirements

- Grav CMS 2 (2.1.5 or later), with API 1.0.0 or later and Admin2 2.0.0 or later
- PHP 8.3 or later within the PHP 8 series
- PHP extensions: curl, sqlite3
- Write access for PHP to `user/data/botwarden/`
- An active Grav scheduler for list refreshes, maintenance and queued AbuseIPDB reports

No Composer installation is needed to use the plugin. Third-party services are optional; local IP blocking does not require an API key.

## Installation

**Upgrading from GRVHulk?** Install botWarden alongside it, keeping the `grvhulk` folder intact. Follow [Migrating from GRVHulk](#migrating-from-grvhulk) before saving botWarden settings or adding blocks; the importer needs an unused destination.

1. Check the requirements above and back up your site before installing.
2. Download the plugin ZIP from [GitHub Releases](https://github.com/stevenjaycohen/grav-plugin-botwarden/releases).
3. Extract it into your Grav installation as `user/plugins/botwarden/`. The file `botwarden.php` must be directly inside that folder, rather than inside another nested directory.
4. From your Grav root, clear the cache:

   ```bash
   php bin/grav cache
   ```

5. Sign in to Admin2 with an account that has `api.super` permission. Open **botWarden** in the sidebar, then follow **Plugin settings** to configure it.

On a fresh installation, botWarden is enabled with local IP blocking and a default block response of **403 Forbidden**. External sources, URI filtering, reporting and `robots.txt` publication are off until you enable them.

## Configuration

Default configuration is in `botwarden.yaml`. Grav stores overrides in `user/config/plugins/botwarden.yaml`.
The new SQLite database is `user/data/botwarden/botwarden.sqlite`, independent of GRVHulk.

Use **Plugin settings** in the dashboard, or merge overrides into `user/config/plugins/botwarden.yaml`. Keep custom settings in that override file so plugin updates do not replace them.

### Local blocking and request filtering

- Use the dashboard's **Local IP blacklist** to block an address with a reason or remove a local block. Exact-IP search and manual/automatic, active/expired labels distinguish stored rows from effective blocks. Removal affects only the local source. Block history has independent Previous/Next controls; manual promotions and reason edits are recorded as `promote` and `edit`. History distinguishes manual and automatic changes, without storing an individual operator identity.
- Add IP addresses or CIDR ranges to **Whitelisted IPs / CIDRs** to exempt them from blocking. Enter one per line.
- If your site uses a reverse proxy or CDN, configure **Trusted Proxies** with its IP addresses or CIDR ranges. Forwarded client-IP headers are used only when the direct connection is from a trusted proxy; otherwise botWarden uses the direct connection's address.
- For a Cloudflare-fronted site, explicitly select **Trusted Proxy Preset → Cloudflare (IPv4 and IPv6)**. The preset adds Cloudflare's published ranges to any custom **Trusted Proxies** entries; **None** is the default. It uses bundled ranges verified on 2026-11-01 against Cloudflare's [IPv4 list](https://www.cloudflare.com/ips-v4/) and [IPv6 list](https://www.cloudflare.com/ips-v6/), without request-time downloads. Review the published lists when updating the plugin.
- The dashboard shows a conditional setup warning when no effective trusted proxies are configured, or a warning when its current request carries forwarding headers from an untrusted peer. The warning does not automatically trust headers or change settings.
- Enable **URI Filtering** to match requests against the configured regular expressions. Review the patterns for your site first. Matching requests add the client IP to the local blacklist; **Enable Blacklisting** controls whether they are rejected.

When a request carries `CF-Connecting-IP`, `X-Forwarded-For` or `X-Real-IP` from a peer outside **Trusted Proxies**, a URI-filter match does not create a local block or queue an AbuseIPDB report. **Enable Blacklisting** still controls rejection of that request. Configure trusted proxies to identify visitors correctly behind a CDN or reverse proxy.

Automatic insertion and reporting are also skipped when the detected address is still the connecting trusted proxy. This covers missing or unusable visitor headers and forwarded chains containing only trusted proxies, so the shared peer is not banned or reported as a visitor. Equivalent IPv6 spellings are treated as the same address. Ensure your proxy supplies a usable visitor address; the matching request is still rejected when **Enable Blacklisting** is enabled, and existing manual blocks remain enforced.

URI-filter matches also create no local block or AbuseIPDB report when `Sec-Fetch-Site` is `cross-site`, `same-site` or any unrecognized value. Automatic insertion and reporting require the header to be absent, `none` or `same-origin`, as well as the proxy check above. This protects readers of cross-site embeds or links when their browsers send that metadata; the matching request is still rejected when **Enable Blacklisting** is enabled. [Fetch Metadata](https://www.w3.org/TR/fetch-metadata/#sec-fetch-site-header) defines these origin relationships; this header is a safeguard, not proof that a client is trustworthy.

Manual dashboard blocks are permanent until removed. Automatically added local entries expire after 24 hours by default (`local_ttl: 86400`); set `local_ttl: 0` for no automatic expiry. Removing a local block does not override another enabled source that still blocks the address.

botWarden exempts Admin2 and the versioned API from request blocking, using `plugins.admin2.route`, `plugins.api.route` and `plugins.api.version_prefix`. These are complete path-prefix matches: `/admin` does not exempt `/administrator`, and `/api/v1` does not exempt `/api/v10`. Changing the configured routes moves the exemptions; the old defaults are not additional exemptions. Blocked IPs can still reach the configured Admin2 login and API authentication endpoints. Those endpoints retain their own authentication and permission checks; the exemption does not grant access to protected operations.

### Optional threat sources

| Source | Setup |
| --- | --- |
| AbuseIPDB | Save an AbuseIPDB API key, select the bulk blacklist in **Active Sources**, and enable **Auto-refresh AbuseIPDB Bulk List**. Optional **Auto-report Filtered IPs to AbuseIPDB** queues URI-filter matches for reporting. |
| CrowdSec CTI | Select CrowdSec in **Active Sources**, choose CTI mode, and enter your CTI API key. Configure the score threshold and cache duration for your account. |
| CrowdSec LAPI | Select CrowdSec in **Active Sources**, choose LAPI mode, and enter your self-hosted LAPI URL and API key. |
| Known Agents | Save your project's access token, select Known Agents in **Active Sources**, and choose the agent types to block. See the separate options for crawler rules and visit reporting below. |

### Known Agents crawler rules

Known Agents blocking is configured through `sources.dark_visitors` (preserving the legacy key).
**Agent Types to Block** offers AI Assistant, AI Data Scraper, **AI Data Provider** (third-party AI data suppliers), AI Search Crawler, and Undocumented AI Agent. Fresh-install defaults include all five. Existing explicit selections, including four-category lists and checkbox maps, are preserved; upgrading does not opt an existing selection into AI Data Provider. The legacy empty/all-false fallback remains the original four categories.

The intended policy for `stevenjaycohen.com` and `spokenrealms.com` is shown below for deliberate configuration, not automatic application:

| Category | Block |
| --- | --- |
| AI Assistant | No |
| AI Data Scraper | Yes |
| AI Data Provider | Yes |
| AI Search Crawler | No |
| Undocumented AI Agent | Yes |

Select categories in Admin2 and save. The existing Known Agents refresh sends their exact names to `/robots-txts`; returned rules feed both HTTP User-Agent blocking and the managed robots.txt block. Existing cache TTL and refresh frequency apply, and failed fetches preserve the last good rules. This option does not by itself establish coverage of every bot in a Known Agents missing-bot report.

Publishing `robots.txt` rules is a separate opt-in setting:

```yaml
robots_txt:
  enabled: true
```

This uses the Known Agents project access token in `dark_visitors.api_key` and requires PHP write access to the Grav root `robots.txt` and its directory. The scheduled update writes between `# botWarden:START` and `# botWarden:END`, appending the section when absent and preserving content outside it, including separate Known Hosts rules. Existing files are backed up before changes in `user/data/botwarden/backups/`. Invalid or duplicate markers stop publication without changing the file. Publishing rules and enabling User-Agent blocking are separate settings. To withdraw the published policy, disable publication, then use **Preview robots.txt policy removal** on the dashboard and confirm the displayed content. Only the marked block is removed; a changed preview is refused. Backups are retained without automatic deletion. botWarden writers share a bounded lock and compare owner content before replacement. External editors should use the same lock (`user/data/botwarden/backups/.robots.lock`) or pause publication: an uncoordinated edit in the final comparison/rename window cannot be guaranteed against.

### Known Agents visit reporting

The former one-time connection action has been removed. Project setup uses the opt-in **Report Visits** setting and actual public-site traffic:

1. In Known Agents, open the project for this site, open **Settings**, and copy its project access token.
2. Save that token in botWarden's **Known Agents Project Access Token** field (`dark_visitors.api_key`). The existing crawler-rule API uses this field too.
3. Enable **Report Visits to Known Agents** and save. This opts the site into traffic reporting and defaults to off. Crawler blocking and `robots.txt` publishing remain independent.
4. Visit a public page, then check the project's **Realtime** timeline and connection status in Known Agents.

```yaml
dark_visitors:
  api_key: YOUR_PROJECT_ACCESS_TOKEN
  report_visits: true
```

Automatic visit reporting captures public-site request metadata after Grav emits the response, without making an outbound request from the visitor's PHP worker. Configured Admin2 and versioned API routes remain excluded. Visits are held in the existing botWarden SQLite database and delivered by `botwarden-flush-visits`, registered every minute when reporting and its token are enabled. A working Grav scheduler trigger is required. Disabling reporting stops delivery as well as new capture.

The queue holds at most 10,000 visits, each at most 8 KiB of JSON (about 78 MiB of queued payload, excluding SQLite/index/WAL overhead). Oversized, invalid, or full-queue captures are rejected and counted. Queued visits expire after 24 hours and are removed before delivery and during maintenance; cleanup requires requests or scheduled jobs to run. Enqueue waits at most 100 ms for writer contention; a longer lock skips capture at debug level. Storage/migration uses the existing schema-version mechanism and preserves previous data. The queue is not created by a shutdown hook when the database is absent, preserving legacy migration safeguards.

Each flush has a 20-second work budget, attempts at most 200 visits in batches of at most 25, and retains the existing three-second per-request timeout. A recoverable, fenced database lease prevents simultaneous workers from delivering the same queue. Only a 204 response acknowledges and removes a batch. Failures retain visits, stop the flush, and back off for 5, 10, 20, 40, then 60 minutes; a longer provider Retry-After is honored up to the 24-hour retention window. Capture continues during backoff. Delivery is at least once: a timeout or crash after provider acceptance but before acknowledgement can cause duplicate analytics events on retry. TTL and capacity limits mean this is not a lossless audit log.

The first failed batch logs a warning, continuing failures produce at most one summary per hour, and successful delivery logs one recovery notice. Retryable provider failures are represented as degraded delivery on the dashboard, rather than repeated scheduler exceptions. The dashboard shows pending, accepted, failed, expired, rejected, retry time, last success, and the last safe diagnostic snapshot. Diagnostics contain HTTP/cURL codes, DNS/connect/TLS/first-byte/total timings, and only allowlisted `server`, `via`, `cf-ray`, `x-request-id`, and `retry-after` response headers. They omit request headers and response bodies and redact the configured project token. Counters and acknowledgements are committed atomically. HTTP acceptance does not establish a connected provider project.

The request format and 204 acknowledgement match the [Known Agents REST API](https://knownagents.com/docs/analytics/rest-api), which recommends background tasks or a queue. No live provider call is needed for local validation.

Events include the path without its query string, HTTP method, selected headers (including User-Agent and client-IP information), response status, available content type and elapsed time. Authorization headers, cookies, API keys, request bodies and response bodies are excluded. Referer URLs have credentials, query strings and fragments removed.

## Scheduled updates

Configure Grav's scheduler to run regularly through your hosting environment. Enabling a plugin setting alone does not run scheduled work. The plugin registers these jobs when their settings are active:

| Job | Schedule | Required setting |
| --- | --- | --- |
| Local blacklist trimming and database vacuum | Daily at 02:35 | `auto_clean` |
| AbuseIPDB bulk refresh | Daily at 02:45 | `auto_cache`, AbuseIPDB bulk source and API key |
| Known Agents crawler refresh / robots.txt publication | Every 15 minutes; downloads only when the configured TTL has elapsed | Known Agents source or robots.txt publication, plus project token |
| Expired cache/local entries and block history cleanup | Daily at 03:30 | Always registered while botWarden is enabled, after any required migration |
| Queued AbuseIPDB reports | Every 30 minutes | `enable_reporting` and AbuseIPDB API key |
| Queued Known Agents visits | Every minute; delivery observes failure backoff | `dark_visitors.report_visits` and project token |

After enabling a list source, run its job from Grav's scheduler or wait for its scheduled refresh, then check the dashboard counts and scheduler results.

The dashboard reports feed readiness separately from stored counts: disabled, missing credentials, automatic refresh disabled, never refreshed, stale, failed, or fresh. Its refresh controls run the existing scheduler jobs for configured feeds; AbuseIPDB also requires **Auto-refresh AbuseIPDB Bulk List**. Known Agents uses `dark_visitors.cache_ttl` (minimum one hour, default 24 hours), including saved and migrated values. A freshness check can publish cached rules when robots.txt publication is newly enabled. A fresh list describes cached rules, not verification of credentials or a provider account. Selecting zero Known Agents categories retains the four defaults for compatibility; disable the source and publication to stop the policy.

AbuseIPDB reporting deduplicates pending IP/path pairs and accepts at most 10,000 pending rows. New duplicate/full-queue events are counted rather than appended. Flushes and daily maintenance discard reports older than seven days and trim pre-existing oversized queues to the oldest 10,000 rows. Each flush attempts at most 200 rows within a 20-second network budget, with a maximum three-second timeout per send. No report is sent from the blocking hook. Scheduler registration and configuration are unchanged.

The report job treats successful queue management separately from delivery: persisting a provider failure and scheduling its retry completes normally; database, persistence, lease and unexpected programming failures still fail the scheduler run. HTTP 429, network errors, timeouts, provider outages and credential/configuration failures retain reports without consuming their individual retry allowance. A provider-wide failure pauses the flush. Usable `Retry-After` seconds or HTTP dates are honored, as is a future `X-RateLimit-Reset` on rate limits. Without usable retry guidance, delays grow from five minutes to one hour (HTTP 429 starts at one hour). The unchanged 30-minute scheduler cadence can make actual retries later than the eligibility time.

HTTP 422 rejects an invalid individual report immediately and continues with subsequent rows; a validation error identifying `categories` instead degrades configuration because the category is shared. HTTP 400 is treated conservatively as a report-specific retryable failure, retaining the existing five-attempt allowance; exhausted reports are dropped and subsequent rows can proceed. Other unexpected HTTP statuses are retained as configuration problems for investigation. These policies use AbuseIPDB's [documented status/error and retry conventions](https://docs.abuseipdb.com/); the documented per-IP 15-minute HTTP 429 is also deferred without consuming retries. Permanent rejection, exhaustion and expiration have distinct counters; dropped totals include rejected, exhausted and capacity-trimmed reports, with expiration counted separately.

The dashboard shows pending, successful, failed, dropped, expired, rejected and exhausted reports, last attempt/success/failure, persistent delivery state, safe HTTP/cURL diagnostics and next eligible retry time. Authentication/configuration errors direct owners to Plugin settings to check their key, permissions and account access. Backoff, empty queues and expiration never clear a recorded delivery failure. Only a confirmed HTTP 200 submission records recovery. The first failure is logged, continuing failure summaries are limited to once an hour, and recovery is logged after successful submission. Diagnostics exclude response bodies, request data and arbitrary response headers; only numeric transport metrics and validated retry headers are retained.

A 60-second ownership-fenced lease prevents overlapping report flushes from acknowledging each other's work; short SQLite transactions persist queue changes, counters and health together, with no write transaction held during HTTP requests. Existing queue rows, attempt counts and metadata are preserved; new health fields are added lazily in the existing metadata table without a schema migration or data reset. An ambiguous timeout or provider success followed by a local persistence failure can cause a later duplicate submission; delivery cannot be guaranteed exactly once across HTTP and SQLite.

Outbound responses are capped at 32 MiB during transfer. Invalid URI expressions are skipped without emitting PHP warnings to visitors and are identified on the dashboard; diagnostic URIs omit query strings. Existing filter matching and expensive-pattern rejection semantics are retained.

The `botwarden-prune-history` job removes expired IP cache rows (including expired CrowdSec single-flight sentinels), expired automatic local blocks, and old or excess history rows even with `auto_clean: false`. It preserves unexpired cache/local entries and manual blocks; `local_ttl: 0` keeps automatic local blocks permanent. Size-based blacklist trimming and `VACUUM` remain in the optional `auto_clean` job, which also prunes before reclaiming database space. History age and row limits are available in Plugin settings. These tasks require a running Grav scheduler; registration alone does not execute them.

## Migrating from GRVHulk

The plugin detects old installation artifacts:

- `user/plugins/grvhulk/`
- `user/config/plugins/grvhulk.yaml`
- `user/data/grvhulk/grvhulk.sqlite`

Go to **Admin2 → botWarden → GRVHulk migration**, review the detection result, and confirm the import. Or run the CLI from your Grav root (preview by default):

```bash
php user/plugins/botwarden/cli/migrate.php
php user/plugins/botwarden/cli/migrate.php --confirm
```

The migration copies compatible YAML settings **with botWarden disabled**, and uses SQLite's online backup API to snapshot the original database (safe for WAL). Backups are stored under `user/data/botwarden/backups`. It does not delete, disable or overwrite the older GRVHulk installation and will not overwrite existing botWarden settings or data.

If an existing destination prevents import, the dashboard and CLI preview explain recovery: back up both configurations and SQLite databases, compare or merge intentionally, or move the backed-up destination aside before normal import. Configuration-only and database-only imports are supported when their sources are readable and destinations empty. Do not manufacture a completion marker. Disabling GRVHulk without completing migration does not clear the legacy guard. A manual merge alone also leaves that guard active while legacy artifacts remain; deliberately archive/remove those artifacts only after disabling GRVHulk, backing up and verifying both datasets. The normal importer provides the supported completion marker.

**After verifying the imported data, disable GRVHulk before enabling botWarden.** A partially completed migration rolls back newly created destination files; backups are retained for review. Review configuration keys and scheduler settings before production activation.

## Emergency unblock

Run these commands from your Grav root. Replace the example address with the IP you want to unblock:

```bash
php user/plugins/botwarden/cli/unblock.php --list
php user/plugins/botwarden/cli/unblock.php 203.0.113.7 --whitelist
```

`--whitelist` also adds the address to `user/config/plugins/botwarden.yaml` so it takes priority over other blocking sources. It supports absent keys, multiline strings and YAML sequences/inline lists, checks only the whitelist for duplicates, and preserves unrelated settings and comments. It also supports whitelist-only recovery when no database is available. Exit 0 means the requested whitelist is present (or a plain unblock removed a row); exit 1 reports failure, including partial recovery when the block was removed but whitelisting failed. Run `php bin/grav cache` before retrying access, then remove temporary whitelist entries once recovery is complete. CLI removals use the same audit path as the API.

## Updating botWarden

Back up `user/config/plugins/botwarden.yaml` and `user/data/botwarden/`, then replace the files in `user/plugins/botwarden/` with the new release. Preserve your configuration overrides and data. Run `php bin/grav cache` from the Grav root, then check a public page and the botWarden dashboard. Read [CHANGELOG.md](CHANGELOG.md) for release changes.

## Optional MCP access

If you use Grav's MCP Server plugin, botWarden provides tools to inspect status, local blocks and history, add or remove local blocks, preview or confirm a GRVHulk import, run an authorized feed refresh, and preview or confirm withdrawal of the marked robots.txt policy. There are nine management tools; writes retain superuser and session-origin protections. These tools require `api.super` permission. MCP Server is not required for installation or dashboard use.

## Support

Report problems through [GitHub Issues](https://github.com/stevenjaycohen/grav-plugin-botwarden/issues). Include your Grav, PHP and plugin versions, the relevant settings with credentials removed, and steps to reproduce the problem.

## Original authors and license

Maintained by Steven Jay Cohen. Derived from [GRVHulk by horiken1216](https://github.com/horiken1216/grav-plugin-grvhulk), whose architecture credits [Ari Cooper-Davis's grav-plugin-ip-blacklist](https://github.com/aricooperdavis/grav-plugin-ip-blacklist). The original copyright notice and MIT license remain in [LICENSE](LICENSE).
