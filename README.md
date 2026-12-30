# `russetleaf-wordpress`

The WordPress repo of the RussetLeaf project: the custom WordPress image, its Helm chart, and the project's theme and plugins. WordPress itself is licensed GPLv2 or later, which allows the project's own code to be GPL v3; third-party plugins keep their own licenses.

The project's documentation, plans and architecture decisions are published at [docs.russetleaf.dev](https://docs.russetleaf.dev/) from the [russetleaf-docs](https://github.com/russetleaf/russetleaf-docs) repo, which also lists every RussetLeaf repo. This repo's image and chart are built in Phase 1 [step 5.1](https://docs.russetleaf.dev/specs/phase-1/5.1-wordpress-image/) and deployed in [step 5.2](https://docs.russetleaf.dev/specs/phase-1/5.2-wordpress-deployment/).

## The image

`ghcr.io/russetleaf/russetleaf-wordpress`, built from the official `wordpress` image's Apache variant on PHP 8.5, pinned by tag and digest:

- **Fixed at build time:** WordPress, the plugins (from `composer.lock`) and the settings; nothing is installed or updated at runtime (`DISALLOW_FILE_MODS`).
- **Read-only:** served from `/usr/src/wordpress`, the official image's "Static image / updates-via-redeploy" pattern, with a read-only root filesystem; only `/tmp`, `/run/apache2`, `/var/lock/apache2` and `/var/lib/php/sessions` need to be writable (`emptyDir`s in the chart). Uploads go straight to S3, so there is no uploads folder.
- **Non-root:** UID and GID 10033 (`wordpress`), Apache on port **8080**, the metrics listener on **9118**.
- **Lean:** no compiler, `curl`, `wget`, `apt` or `dpkg`; the package database stays for Trivy and Syft.
- **Checked:** every downloaded file against its SHA-256 checksum; the files under the plugins folders listed with their checksums in `/opt/russetleaf/manifest/plugins.sha256`, which step 5.6 compares against.

What is in it:

| Part | What it does |
|---|---|
| `wp-content/db.php` | The database drop-in: MariaDB over TLS, the server's certificate checked against the CA bundle (`mysqli_ssl_set()`, `MYSQLI_CLIENT_SSL`); the `password` sign-in mode, with `iam` left for Phase 3 |
| `wp-content/object-cache.php` | Redis Object Cache's drop-in, placed at build time, using Valkey's `wordpress` ACL user through the bundled `Predis` client, traced when tracing is on |
| `wp-content/mu-plugins/russetleaf-loader.php` | Loads the must-use plugins below, and the two third-party ones (S3-Uploads, Redis Object Cache), so none can be turned off from the admin screens |
| `mu-plugins/harden-users/` | Blocks anonymous user enumeration: author archives and `?author=` answer 404, the REST users routes 401, no users sitemap, no author in `oEmbed` responses, one sign-in error message |
| `mu-plugins/metrics/` | `wordpress_cron_overdue_events`, `wordpress_object_cache_hit_ratio`, `wordpress_info` and three counts, on port 9118 only, cached for a minute |
| `mu-plugins/s3-endpoint/` | Points S3-Uploads at a test endpoint (Moto) when `S3_UPLOADS_ENDPOINT` is set |
| `mu-plugins/security-headers/` | The Content-Security-Policy in report-only mode, X-Content-Type-Options, X-Frame-Options, Referrer-Policy and Permissions-Policy (HSTS is set at the edge) |
| `mu-plugins/smtp-ses/` | WordPress's mail through the SES SMTP endpoint with STARTTLS, the credentials from files |
| `mu-plugins/trace-ids/` | Adds the active span's trace and span IDs to PHP's log lines, when tracing is on |
| `mu-plugins/xmlrpc-off/` | Turns XML-RPC off inside WordPress, as well as at the edge |
| `www/` | Served by Apache outside WordPress: `/healthz`, `/.well-known/security.txt`, and the metrics endpoint |
| `config/` | `wp-config.php`, PHP's settings, Apache's listeners and sites, and WP-CLI's configuration |
| OpenTelemetry | The PHP extension (built with PIE) and the SDK, OTLP exporter and WordPress, `curl` and Redis instrumentation from Composer, off unless `OTEL_PHP_AUTOLOAD_ENABLED=true` (see [Tracing](#tracing) and [Redis tracing](#redis-tracing)) |
| `wp` | WP-CLI, for the chart's CronJob and Jobs |

## Settings

Secrets are read from files, everything else from environment variables. Each `*_FILE` variable names a file; the chart mounts the files from the Secrets step 5.2 lists.

| Setting | Variable | Default |
|---|---|---|
| Database host and name | `WORDPRESS_DB_HOST`, `WORDPRESS_DB_NAME` | `mariadb`, `wordpress` |
| Database user and password (the Secret `wordpress-db-active`) | `WORDPRESS_DB_USER_FILE`, `WORDPRESS_DB_PASSWORD_FILE` | none |
| The CA bundle MariaDB's certificate is checked with | `WORDPRESS_DB_SSL_CA` | `/etc/russetleaf/internal-ca/ca.crt` (trust-manager's `internal-ca-bundle`); the RDS bundle for AWS is added in Phase 3 |
| Database sign-in mode | `WORDPRESS_DB_AUTH` | `password` |
| The eight keys and salts, one file each (`AUTH_KEY` and the others, at least 32 characters) | `WORDPRESS_SALTS_DIR` | `/run/secrets/wordpress-salts` |
| Valkey host, port and ACL user | `WORDPRESS_REDIS_HOST`, `WORDPRESS_REDIS_PORT`, `WORDPRESS_REDIS_USER` | `valkey`, `6379`, `wordpress` |
| Valkey password | `WORDPRESS_REDIS_PASSWORD_FILE` | none |
| Media bucket, region and URL | `S3_UPLOADS_BUCKET`, `S3_UPLOADS_REGION`, `S3_UPLOADS_BUCKET_URL` | none, `us-east-1`, none (`https://media.russetleaf.dev` on premises) |
| Media access key | `S3_UPLOADS_KEY_FILE`, `S3_UPLOADS_SECRET_FILE` | none |
| A test S3 endpoint (Moto) | `S3_UPLOADS_ENDPOINT` | unset in production |
| SMTP endpoint and port (unset turns the SMTP plugin off) | `WORDPRESS_SMTP_HOST`, `WORDPRESS_SMTP_PORT` | none, `587` |
| SMTP credentials | `WORDPRESS_SMTP_USER_FILE`, `WORDPRESS_SMTP_PASSWORD_FILE` | none |
| Sender address and name | `WORDPRESS_MAIL_FROM`, `WORDPRESS_MAIL_FROM_NAME` | WordPress's own |
| Site addresses | `WP_HOME`, `WP_SITEURL` | from the database |
| File changes and WP-Cron on page views | `DISALLOW_FILE_MODS`, `DISABLE_WP_CRON` | `true`, `false` |
| Apache workers (each holds one database connection) | `APACHE_MAX_REQUEST_WORKERS` | `10` |
| The addresses trusted to send `CF-Connecting-IP`, space-separated (see [the visitor's address](#the-visitors-address)) | `APACHE_REMOTEIP_TRUSTED_PROXIES` | `10.244.0.0/16`, the on-premises cluster's pod subnet (pending the operator's decision) |
| Tracing | `OTEL_PHP_AUTOLOAD_ENABLED` and the other `OTEL_*` variables | `false` |

The object cache uses `INFO`, which the Valkey `wordpress` user needs allowed (`+info`, step 5.1's decision 6, a change to step 4.5's values in `russetleaf-gitops`). Behind the gateway, WordPress builds HTTPS links when `X-Forwarded-Proto` is `https`.

### The visitor's address

Apache logs every request on the site's port to standard output in the `combined` format, and `mod_remoteip` sets the address that format's first field (`%a`), PHP's `REMOTE_ADDR` and WordPress see: the visitor's, from Cloudflare's `CF-Connecting-IP` header, when the request came from an address in the trusted range (`APACHE_REMOTEIP_TRUSTED_PROXIES`, by default the cluster's pod subnet, which includes the gateway's address and every other pod's). Step 7.9's CrowdSec reads this log.

- **Cloudflare's header:** "`CF-Connecting-IP` provides the client IP address connecting to Cloudflare to the origin web server", and "To restore the original visitor IP address at your origin web server, Cloudflare recommends that your logs or applications look at `CF-Connecting-IP` or `True-Client-IP` instead of `X-Forwarded-For`. `CF-Connecting-IP` and `True-Client-IP` both have a consistent format containing only one IP address" ([Cloudflare, HTTP headers](https://developers.cloudflare.com/fundamentals/reference/http-headers/)). The same page adds: "Alternatively, use Cloudflare Tunnel and block direct public access to your origin", which is how the site is reached.
- **Only the configured range is trusted:** Apache's documentation warns that "It is critical to only enable this behavior from intermediate hosts (proxies, etc) which are trusted by this server, since it is trivial for the remote useragent to impersonate another useragent" ([Apache, `mod_remoteip`](https://httpd.apache.org/docs/2.4/mod/mod_remoteip.html)). The official base image sets `RemoteIPHeader X-Forwarded-For` and `RemoteIPInternalProxy` for every private range, so any pod could set the address; `config/apache/remoteip.conf` replaces it with `RemoteIPHeader CF-Connecting-IP` and `RemoteIPTrustedProxy ${APACHE_REMOTEIP_TRUSTED_PROXIES}`. That narrows the trust from every private range to the configured range, but it does not limit it to the gateway: with the default, the whole pod subnet, any pod in the cluster that can reach WordPress can still set the logged address. Which range the image trusts is the operator's decision, still pending ([step 7.9 spec](https://docs.russetleaf.dev/specs/phase-1/7.9-crowdsec/), decision 4, in [the spec on russetleaf-docs `main`](https://github.com/russetleaf/russetleaf-docs/blob/main/docs/specs/phase-1/7.9-crowdsec.md)), and the image's interim default waits on that decision too: the recommended option is B, which trusts only the loopback address `127.0.0.1/32`; no request through the gateway comes from it, so the log would keep each connection's own address. The pod subnet in the Dockerfile is a placeholder until the decision is answered.
- **No private address from the header:** with `RemoteIPTrustedProxy`, "any intranet or private IP address reported by such proxies, including the 10/8, 172.16/12, 192.168/16, 169.254/16 and 127/8 blocks (or outside of the IPv6 public 2000::/3 block) are not trusted as the useragent IP" (the same page), so a forged header cannot claim an internal client. `mod_status` checks the connection's own address, `CONN_REMOTE_ADDR`, which this does not change.
- **The placeholder range:** the Dockerfile sets `APACHE_REMOTEIP_TRUSTED_PROXIES` to `10.244.0.0/16`, the on-premises cluster's pod subnet (`pod_subnet` in `russetleaf-infra`'s `envs/onprem`), only as a placeholder until step 7.9's decision 4 is answered; the recommended option, B, trusts loopback only, so no pod's header is trusted. Which address Cilium's Envoy sends its requests from is not stated for HTTP routes; for passthrough Cilium's documentation says "the source IP is Envoy (which is often the Node IP, depending on your Cilium config)" ([Cilium, Ingress](https://docs.cilium.io/en/stable/network/servicemesh/ingress/)), so any option that trusts the gateway would first be confirmed on the cluster (the first field of the access log for a request through the gateway, with Hubble's view of the same flow). An address that is not trusted only loses the visitor's address in the log; it never lets a header through.

### Tracing

PHP runs Composer's autoloader before every script, Apache's requests and WP-CLI's commands alike, through `auto_prepend_file = /opt/russetleaf/vendor/autoload.php` in `config/php/russetleaf.ini`. The WordPress instrumentation's README ([`open-telemetry/opentelemetry-auto-wordpress`](https://github.com/open-telemetry/opentelemetry-php-contrib/tree/main/src/Instrumentation/Wordpress)) asks for "a PHP prepend file to initialize composer" and explains: "As part of composer autoloading, the OpenTelemetry SDK autoloader runs, and registers this instrumentation. That needs `OTEL_PHP_AUTOLOAD_ENABLED=true`." Its example sets the prepend file in `.htaccess`; the image sets it in PHP's own settings instead, since the site allows no `.htaccess` (`AllowOverride None`). A container-structure-test check runs a script and confirms the autoloader ran first, and the smoke test turns tracing on and expects `wpdb.query` spans, which only the registered instrumentation writes.

- **Database spans:** the WordPress instrumentation writes a `wpdb.query` span for each query, and `wpdb.db_connect` for the connection. At the pinned 0.3.1 it records each query's full text in `db.query.text` (its source sets `DbAttributes::DB_QUERY_TEXT` to the query unconditionally), values included; the README's "`wpdb.query` spans leave out `db.query.text` by default" describes `main`, changed after 0.3.1 and not yet released. [ADR 1006](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1006-tempo-tracing/) allows metadata only, so until a release carries that change, step 7.4's deletion of `db.query.text` in Alloy is the only thing that keeps query text out of Tempo.
- **No `mysqli` instrumentation:** `open-telemetry/opentelemetry-auto-mysqli` is left out. WordPress runs every query through `mysqli_query()` inside `wpdb::query()`, so it would add a second client span under each `wpdb.query` span, and at 0.5.0 it records every query's text without an option to leave it out.

### Redis tracing

With tracing on, each command the object cache sends to Valkey is a span, from `open-telemetry/opentelemetry-auto-redis` ([README](https://github.com/open-telemetry/opentelemetry-php-contrib/tree/main/src/Instrumentation/Redis)), which "Creates a span for each command an application sends to Redis" and hooks the `Predis` client's "`Client::executeCommand()`, pipelines and transactions". Redis Object Cache uses `Predis` here (`WP_REDIS_CLIENT` is `predis` in `wp-config.php`), so the image needs no `redis` extension.

- **What the spans hold:** "**`db.query.text` never contains values.** The first argument is kept, as for most commands it is the key, and each later argument becomes `?`", which keeps to [ADR 1006](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1006-tempo-tracing/)'s metadata only; the package's README adds "Keys are kept, so do not put secrets in key names". `OTEL_PHP_INSTRUMENTATION_REDIS_CAPTURE_QUERY_TEXT=false` leaves the query text out altogether.
- **`Predis` is provided, not installed:** the instrumentation's `Predis` hooks are only registered when Composer reports `predis/predis` `^2.2 || ^3.0` as installed (its `PackageDependency` attribute), and Redis Object Cache bundles `Predis` 2.4.1 in its own `dependencies/` folder, where Composer does not see it. `composer.json` therefore lists `predis/predis` at version `2.4.1` in its `provide` section, so the bundled copy, which the plugin patches, stays the only `Predis` in the image. Nothing updates that version automatically: Renovate updates Redis Object Cache in `composer.json` and `composer.lock`, but not the `provide` entry. A container-structure-test check keeps the two in step: it compares the version Composer records as provided (`vendor/composer/installed.php`) with the bundled copy's `Predis\Client::VERSION` and fails the build when they differ, so a Renovate pull request whose new Redis Object Cache bundles another `Predis` fails until the `provide` entry is changed by hand to match and `composer update --lock` refreshes the lock file's hash.
- **No release yet (PENDING step 5.1 decision 16):** the package was added to `opentelemetry-php-contrib` on 2026-12-22 and has no tagged release on `packagist.org`, only `dev-main`. `composer.json` requires `dev-main` (a commit reference there would fail `composer validate --strict`), and `composer.lock` pins the commit; the constraint becomes a version range like the other OpenTelemetry packages' once a release is tagged. `composer.json` marks the entry pending under `extra.russetleaf-pending`, since JSON has no comments. Whether unreleased code stays in the image until then is the operator's decision, still pending ([step 5.1 spec](https://docs.russetleaf.dev/specs/phase-1/5.1-wordpress-image/), decision 16, in [russetleaf-docs pull request #785](https://github.com/russetleaf/russetleaf-docs/pull/785)): A keeps `dev-main` pinned by the lock (recommended), B waits for a tagged release, and C drops Redis tracing until one.

## Running it locally

`compose.yaml` runs the image read-only with MariaDB (TLS 1.3 required), Valkey (step 4.5's ACL users) and Moto (S3, with ACLs disabled); step 5.4's tests use the same file. Every credential in `tests/compose/secrets/` is a fake, test-only value. Docker with Compose is needed:

```bash
docker compose up --wait --detach --build
docker compose run --rm install
```

The site is then at `http://localhost:8080`. Stop it and delete its volumes with:

```bash
docker compose --profile install down -v
```

The smoke test does all of this, checks the image (TLS 1.3 and a refused wrong CA, the object cache, an upload with its thumbnails in the bucket and their deletion, the read-only code, the manifest, the headers and blocked endpoints, `mod_status`, metrics, the visitor's address in the access log, and tracing with WordPress's database spans and the object cache's Redis spans), and stops the setup. In `compose.yaml` the container's own `127.0.0.1` stands in for the gateway as a trusted proxy, so the test sends `CF-Connecting-IP` both from a trusted and from an untrusted address:

```bash
scripts/test/compose-smoke-test.sh
```

## Checks

The pull-request workflow (`.github/workflows/pull-request.yml`) runs these; each runs locally too, with the tools from `.mise.toml` (`mise install`):

```bash
docker build --target ci -t russetleaf-wordpress-ci:local .
docker run --rm --user "$(id -u):$(id -g)" -v "${PWD}:/app" russetleaf-wordpress-ci:local composer install
docker run --rm --user "$(id -u):$(id -g)" -v "${PWD}:/app" russetleaf-wordpress-ci:local composer run lint
docker run --rm --user "$(id -u):$(id -g)" -v "${PWD}:/app" russetleaf-wordpress-ci:local composer run test:unit
hadolint Dockerfile
opengrep scan --config .opengrep/php.yml --error config wp-content www
helm lint --strict chart
ct lint --charts chart --validate-maintainers=false --check-version-increment=false
docker build -t russetleaf-wordpress:local .
container-structure-test test --image russetleaf-wordpress:local --config tests/container-structure-test.yaml
python3 tools/merge_vex.py --out .vex/merged.openvex.json
trivy image --scanners vuln --severity CRITICAL --ignore-unfixed --vex .vex/merged.openvex.json russetleaf-wordpress:local
python3 -m unittest discover -s tools/tests
bats -r scripts
pre-commit run --all-files
```

`composer install` puts S3-Uploads and Redis Object Cache in `wp-content/mu-plugins/` in the checkout, where Git ignores them; the image installs them from `composer.lock` itself.

## Releases

Every push to `main` publishes a release (`.github/workflows/release.yml`), and so does the weekly rebuild (`rebuild.yml`). The base image is pinned by digest, so its operating-system and PHP patches arrive only when a Renovate pull request that moves the digest is merged; a rebuild alone uses the same base (whether those pull requests merge by themselves, or the weekly rebuild is dropped, is a decision pending). Only `refs/heads/main` publishes: a manual run from another branch publishes nothing.

- **Versions** are `v<major>.<minor>.<patch>`, set by the workflow: the next patch, or the next minor or major version when the merged pull request carries the label `release:minor` or `release:major`. Nobody edits a version in a pull request; the chart's `version` and `appVersion` and the image's tag are the same.
- **The build** runs in the reusable workflow `build.yml`. Its build jobs, which run the repository's code (the image's build, tests and scans, and the chart's lint and package), hold no publishing or signing credential; separate publish jobs, which run none of the repository's code, check that the artifact is the one tested (its SHA-256, and the image's config digest after the push), then push the image by digest (tags `v<version>` and `sha-<commit>`) and the chart to `oci://ghcr.io/russetleaf/charts`, signs both with cosign (keyless), attaches the SBOM (SPDX JSON) and the VEX document as signed attestations, adds the build provenance with `actions/attest`, verifies all of them on the pushed digests, and writes the release notes with the digests and the transparency-log entries.
- **The signer** is always `https://github.com/russetleaf/russetleaf-wordpress/.github/workflows/build.yml@refs/heads/main`. Verify a release with:

```bash
cosign verify \
  --certificate-identity https://github.com/russetleaf/russetleaf-wordpress/.github/workflows/build.yml@refs/heads/main \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com \
  --certificate-github-workflow-repository russetleaf/russetleaf-wordpress \
  ghcr.io/russetleaf/russetleaf-wordpress@<digest>
gh attestation verify oci://ghcr.io/russetleaf/russetleaf-wordpress@<digest> \
  --repo russetleaf/russetleaf-wordpress \
  --signer-workflow russetleaf/russetleaf-wordpress/.github/workflows/build.yml \
  --source-ref refs/heads/main --deny-self-hosted-runners
```

## Vulnerabilities

- **WPScan** checks WordPress and the plugins and themes from WordPress's directory (Twenty Twenty-Five is the one theme until step 5.10's `russetleaf` theme replaces it) (`tools/wpscan_check.py`), on pull requests that change `composer.lock` or the `Dockerfile`, and weekly (`wpscan.yml`), which posts to `#rl-security`; `composer audit` covers the other Composer packages.
- **Trivy** fails a pull request or a release on a critical vulnerability that has a fix (`--ignore-unfixed`), and on any secret; a critical with no fix yet gets a deadline issue, and a note in the risk register, from the weekly rebuild's scan, which covers every severity (a low or unrated vulnerability in CISA's KEV catalog still has the KEV deadline) and runs on the latest release even when the rebuild's build fails; the fix arrives with the Renovate pull request that moves the base image's digest. The CIS Docker Benchmark report is for information only: a pull request shows it in the job's log, and each release's build keeps it as the workflow artifact `evidence` (`cis-docker-benchmark-wordpress-<version>.json`, with its SHA-256 in a `.sha256` file beside it and in the run's summary), for 90 days; whether it is also published with the release is a decision pending in step 5.1's spec.
- **Deadlines:** each finding not fixed at once gets an issue titled `[<severity>, due <YYYY-MM-DD>] <ID>` (`tools/deadline_issues.py`), due as [ADR 1011](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1011-update-strategy/) sets, and labeled `deadline:<severity>`. WPScan's free plan gives no severity, so its findings are treated as critical (48 hours) and labeled `deadline:unrated`; each one's **Actual severity on review** line is filled in when it is closed, so the weekly review can see how many unrated findings were in fact minor.
- **Accepted findings** go in [`.vex/`](.vex/README.md) as OpenVEX statements, each with a review date.

## GHCR

The image (`ghcr.io/russetleaf/russetleaf-wordpress`) and the chart (`ghcr.io/russetleaf/charts/russetleaf-wordpress`) are linked to this repo by the workflow. The monthly cleanup (`ghcr-cleanup.yml`, `tools/ghcr_cleanup.py`) deletes untagged versions older than 90 days, never a release, a digest `russetleaf-gitops` used in the last 90 days, or a signature or attestation of a kept version; it is a dry run until the repository variable `GHCR_CLEANUP_APPLY` is `true`.

## Working in this repo

The conventions and checks are in [`AGENTS.md`](AGENTS.md). Install the hooks once per clone:

```bash
pre-commit install
vale sync
```

## License

Licensed under the GNU General Public License v3.0: see [`LICENSE`](LICENSE). The one exception is the RussetLeaf **name and logo**, which are reserved and kept only in `brand/` folders ([ADR 1049](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1049-licensing/)).
