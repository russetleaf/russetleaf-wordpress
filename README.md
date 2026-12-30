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
| `wp-content/object-cache.php` | Redis Object Cache's drop-in, placed at build time, using Valkey's `wordpress` ACL user through the bundled `Predis` client |
| `wp-content/mu-plugins/russetleaf-loader.php` | Loads the must-use plugins below, and the two third-party ones (S3-Uploads, Redis Object Cache), so none can be turned off from the admin screens |
| `themes/russetleaf/` | The site's block theme (step 5.10): `theme.json` with a light and a dark palette picked by each visitor's own setting, the system font stack, the templates, parts and patterns; designed locally and saved to Git ([theme design](docs/theme-design.md), [design brief](docs/design-brief.md)). The image build copies the logo and icons from `brand/web/` into its `assets/brand/` |
| `mu-plugins/comment-cleanup/` | A daily WP-Cron event (step 5.12): pending, spam and trashed comments deleted after 30 days, approved comments' IP address and user agent cleared after 30 days |
| `mu-plugins/comment-privacy/` | The privacy notice's link under the comment form (`comment_form_defaults`, step 5.12), added only once a privacy page is set, whatever theme is active |
| `mu-plugins/erasure-log/` | `wp russetleaf erasure-log hash <email>` and `apply [--dry-run]` (step 5.12): keyed hashes (HMAC-SHA-256) of erased addresses, matched against the site's comments and users after a restore, which runs WordPress's erasers again; the log and key from files (`RUSSETLEAF_ERASURE_LOG_FILE`, `RUSSETLEAF_ERASURE_LOG_KEY_FILE`) |
| `mu-plugins/harden-users/` | Blocks anonymous user enumeration: author archives and `?author=` answer 404, the REST users routes 401, no users sitemap, no author in `oEmbed` responses, one sign-in error message |
| `mu-plugins/lock-site-editor/` | Denies `edit_theme_options` to every user unless `WP_ENVIRONMENT_TYPE` is `local`, so templates, styles, navigation and fonts cannot be changed in the Site Editor or the REST API in staging or production, and turns the Font Library off |
| `mu-plugins/metrics/` | `wordpress_cron_overdue_events`, `wordpress_object_cache_hit_ratio`, `wordpress_info` and three counts, on port 9118 only, cached for a minute; and, from the worker that answers, `wordpress_php_memory_limit_bytes` and `wordpress_php_memory_limit_changeable` (0 while Apache fixes `memory_limit` with `php_admin_value`) |
| `mu-plugins/s3-endpoint/` | Points S3-Uploads at a test endpoint (Moto) when `S3_UPLOADS_ENDPOINT` is set |
| `mu-plugins/security-headers/` | The Content-Security-Policy in report-only mode, X-Content-Type-Options, X-Frame-Options, Referrer-Policy and Permissions-Policy (HSTS is set at the edge) |
| `mu-plugins/privacy-exports/` | The site always counts as HTTPS, and the admin pages require it (step 5.2's decision 9B; the chart's `site.forceHttps`) | `RUSSETLEAF_FORCE_HTTPS` | `true`; `false` only for plain-HTTP sites (Compose, kind) |
| Where personal-data exports are written, for [step 5.2](https://docs.russetleaf.dev/specs/phase-1/5.2-wordpress-deployment/)'s decision 8, which is still pending, so there is no default: `RUSSETLEAF_PRIVACY_EXPORTS=bucket-root` (option A) writes them to the media bucket's root, `wp-personal-data-exports/`, outside the `uploads/` prefix the media distribution reads; `uploads` (option B) keeps WordPress's folder; unset or any other value, while S3-Uploads is on, refuses every export with an error before WordPress writes the file |
| `mu-plugins/privacy-settings/` | The Discussion settings fixed in code (step 5.12): no avatars (so no request to the avatar service), every comment held for moderation, no comment emails, the commenter-cookie opt-in, name and email required |
| `mu-plugins/site-meta/` | The icons' `<link>` tags and the Open Graph tags (the 1200 by 630 share image), from the theme's `assets/brand/`, so no site icon is kept in the database; `/favicon.ico` redirects to the theme's |
| `mu-plugins/smtp-ses/` | WordPress's mail through the SES SMTP endpoint with STARTTLS, the credentials from files |
| `mu-plugins/trace-ids/` | Adds the active span's trace and span IDs to PHP's log lines, when tracing is on |
| `mu-plugins/xmlrpc-off/` | Turns XML-RPC off inside WordPress, as well as at the edge |
| `www/` | Served by Apache outside WordPress: `/healthz` (liveness), `/readyz` (readiness: WordPress installed and its database answering; refused, `403`, to requests from the internet; a pod that reaches the gateway can still pass while the image trusts every private range, until step 5.1's remote-address override and step 6.3's gateway policy), `/.well-known/security.txt`, and the metrics endpoint |
| `config/` | `wp-config.php`, PHP's settings, Apache's listeners and sites, and WP-CLI's configuration |
| OpenTelemetry | The PHP extension (built with PIE) and the SDK, OTLP exporter and WordPress and `curl` instrumentation from Composer, off unless `OTEL_PHP_AUTOLOAD_ENABLED=true` |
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
| Tracing | `OTEL_PHP_AUTOLOAD_ENABLED` and the other `OTEL_*` variables | `false` |
| Where personal-data exports are written (step 5.2's decision 8, pending) | `RUSSETLEAF_PRIVACY_EXPORTS` | none: exports are refused until it is `bucket-root` (option A) or `uploads` (option B); the chart refuses to render without `privacyExports.location` |

The object cache uses `INFO`, which the Valkey `wordpress` user needs allowed (`+info`, step 5.1's decision 6, a change to step 4.5's values in `russetleaf-gitops`). The site always counts as HTTPS and the admin pages require it (`FORCE_SSL_ADMIN`), because every public request arrives through Cloudflare over HTTPS while the gateway replaces `X-Forwarded-Proto` with `http` (step 5.2's decision on `X-Forwarded-Proto`, option B); `RUSSETLEAF_FORCE_HTTPS=false` turns this off where the site is served over plain HTTP: the local Compose setup, and the chart's kind test through the chart value `site.forceHttps: false` (true by default, and on premises).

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

The theme is designed in a separate setup layered on this one, `compose.design.yaml`, with the theme folder writable and the Site Editor unlocked: see [theme design](docs/theme-design.md).

The smoke test does all of this, checks the image (TLS 1.3 and a refused wrong CA, the object cache, an upload with its thumbnails in the bucket and their deletion, the read-only code, the manifest, the headers and blocked endpoints, `mod_status`, metrics and tracing, and the Site Editor lock: an administrator's REST writes to templates, template parts, navigation, font families and global styles refused with `403` when run with `WP_ENVIRONMENT_TYPE=production`, a read of global styles answering `200`, and the same writes allowed in `compose.yaml`'s `local`), and stops the setup:

```bash
scripts/test/compose-smoke-test.sh
```

## The chart

`chart/` deploys the image (step 5.2); `russetleaf-gitops` holds each site's values and Secrets, and Argo CD deploys the published chart by digest. Every value is in `chart/values.yaml`, with its meaning, and `chart/values.schema.json` refuses an unknown or wrongly typed key at every level. The chart refuses to render without an image digest (or, for kind only, a tag), so every check renders it with the values in `chart/ci/`: `production-values.yaml`, shaped like the on-premises overlay, and `kind-values.yaml`, for step 5.4's `ct install`.

| Object | What it does |
|---|---|
| Deployment `<fullname>` | Two replicas spread over the nodes labeled `role=main` and `role=secondary`, rolled with a surge of one; the `apache_exporter` sidecar on 9117; readiness on `/readyz`, liveness on `/healthz`; the Secrets as files, no service account token |
| Job `<fullname>-install` | An Argo CD `Sync` hook in sync wave 0: when `install.enabled`, `wp core install --quiet --skip-email` on an empty database (nothing once installed) and, on every sync, the permalink structure; when `theme.activateOnSync`, on every sync, the active theme (`theme.active`), even with `install.enabled` false (staging); each setting written only when it differs |
| CronJob `<fullname>-cron` | `wp cron event run --due-now` every 5 minutes |
| HTTPRoute `<fullname>` | The site's hostnames on the public Gateway, in sync wave 1, after the Job |
| CiliumNetworkPolicy `<fullname>` | Ingress from the Gateway (8080) and Prometheus (9117, 9118) only, the kubelet's probes being allowed by Cilium itself; egress to DNS, MariaDB, Valkey, S3, SES and the OTLP collector only |
| Service, ServiceAccount, PodDisruptionBudget, ServiceMonitor | The site on port 80 and the two metrics ports; no token; one replica kept through a drain; Prometheus's scrape of 9117 and 9118 |

The `helm-unittest` suites in `chart/tests/` check these objects.

## Checks

The pull-request workflow (`.github/workflows/pull-request.yml`) runs these; each runs locally too, with the tools from `.mise.toml` (`mise install`):

```bash
docker build --target ci -t russetleaf-wordpress-ci:local .
docker run --rm --user "$(id -u):$(id -g)" -v "${PWD}:/app" russetleaf-wordpress-ci:local composer install
docker run --rm --user "$(id -u):$(id -g)" -v "${PWD}:/app" russetleaf-wordpress-ci:local composer run lint
docker run --rm --user "$(id -u):$(id -g)" -v "${PWD}:/app" russetleaf-wordpress-ci:local composer run test:unit
hadolint Dockerfile
opengrep scan --config .opengrep/php.yml --error config wp-content www
helm lint --strict chart --values chart/ci/production-values.yaml
helm lint --strict chart --values chart/ci/kind-values.yaml
ct lint --charts chart --validate-maintainers=false --check-version-increment=false
helm unittest chart
mkdir -p rendered
helm template wordpress chart --namespace wordpress --values chart/ci/production-values.yaml >rendered/production.yaml
checkov -d rendered --framework kubernetes --compact
trivy config --config-data .trivy/data --ignorefile .trivyignore.yaml --exit-code 1 .
docker build -t russetleaf-wordpress:local .
container-structure-test test --image russetleaf-wordpress:local --config tests/container-structure-test.yaml
python3 tools/merge_vex.py --out .vex/merged.openvex.json
trivy image --scanners vuln --severity CRITICAL --ignore-unfixed --vex .vex/merged.openvex.json russetleaf-wordpress:local
python3 -m unittest discover -s tools/tests
bats -r scripts
pre-commit run --all-files
```

Until the logo is approved and `scripts/brand/generate-icons.sh` has generated `brand/web/`'s PNG icons, `favicon.ico` and the share image, the structure test's checks for those five files fail (step 5.10), and the smoke test's check for the share image's tag passes while the file it names is missing; step 5.10's pull request stays a draft until then.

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

- **WPScan** checks WordPress and the plugins and themes from WordPress's directory (the project's own `russetleaf` theme, step 5.10, is not in the directory, so no theme is queried) (`tools/wpscan_check.py`), on pull requests that change `composer.lock` or the `Dockerfile`, and weekly (`wpscan.yml`), which posts to `#rl-security`; `composer audit` covers the other Composer packages.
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

Licensed under the GNU General Public License v3.0: see [`LICENSE`](LICENSE). The one exception is the RussetLeaf **name and logo**, which are reserved and kept only in `brand/` folders ([`brand/README.md`](brand/README.md)) ([ADR 1049](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1049-licensing/)).
