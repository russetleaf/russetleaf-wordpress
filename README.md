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
| `mu-plugins/harden-users/` | Blocks anonymous user enumeration: author archives and `?author=` answer 404, the REST users routes 401, no users sitemap, no author in `oEmbed` responses, one sign-in error message |
| `mu-plugins/metrics/` | `wordpress_cron_overdue_events`, `wordpress_object_cache_hit_ratio`, `wordpress_info` and three counts, on port 9118 only, cached for a minute |
| `mu-plugins/s3-endpoint/` | Points S3-Uploads at a test endpoint (Moto) when `S3_UPLOADS_ENDPOINT` is set |
| `mu-plugins/security-headers/` | The Content-Security-Policy in report-only mode, X-Content-Type-Options, X-Frame-Options, Referrer-Policy and Permissions-Policy (HSTS is set at the edge) |
| `mu-plugins/smtp-ses/` | WordPress's mail through the SES SMTP endpoint with STARTTLS, the credentials from files |
| `mu-plugins/trace-ids/` | Adds the active span's trace and span IDs to PHP's log lines, when tracing is on |
| `mu-plugins/xmlrpc-off/` | Turns XML-RPC off inside WordPress, as well as at the edge |
| `www/` | Served by Apache outside WordPress: `/healthz`, `/.well-known/security.txt`, and the metrics endpoint |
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

The object cache uses `INFO`, which the Valkey `wordpress` user needs allowed (`+info`, step 5.1's decision 6, a change to step 4.5's values in `russetleaf-gitops`). Behind the gateway, WordPress builds HTTPS links when `X-Forwarded-Proto` is `https`.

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

The smoke test does all of this, checks the image (TLS 1.3 and a refused wrong CA, the object cache, an upload with its thumbnails in the bucket and their deletion, the read-only code, the manifest, the headers and blocked endpoints, `mod_status`, metrics and tracing), and stops the setup:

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

## Front-end checks

The front-end quality gates ([step 5.11](https://docs.russetleaf.dev/specs/phase-1/5.11-front-end-quality-gates/)) run in job `image` of the pull-request workflow, after the smoke test, against the same Compose site. `scripts/test/front-end-test.sh` recreates the `wordpress` service with `tests/e2e/compose.e2e.yaml`, which sets its addresses to the services' names (`http://wordpress:8080`, and `http://moto:5000` for the media), loads fixed sample content (`tests/e2e/seed/seed.php`: four dated posts in the category `rl-e2e-notes`, an approved comment on the oldest, and two pictures drawn with GD), then runs the Playwright project in `tests/e2e/` in the pinned Playwright image (`PLAYWRIGHT_IMAGE` in the script, by tag and digest) on the Compose network, `russetleaf-wordpress_default`:

| Check | What fails a pull request |
|---|---|
| **Screenshots** (`visual.spec.js`) | The home page, the newest post (`/?name=rl-e2e-newest-post`) and the archive (`/?category_name=rl-e2e-notes`), full page, 390 and 1280 CSS pixels wide, light and dark, differing from the baselines in `tests/e2e/visual.spec.js-snapshots/` |
| **Accessibility** (`accessibility.spec.js`) | An axe-core violation of the WCAG 2.0 or 2.1 A or AA rules whose impact is `serious` or `critical`, on the same pages; `moderate` and `minor` ones are listed in the job summary |
| **Privacy** (`privacy.spec.js`, [step 5.12](https://docs.russetleaf.dev/specs/phase-1/5.12-compliance-and-privacy/)) | On the home page or the commented post (`/?name=rl-e2e-first-post`), an anonymous visit that requests a host other than the site's and the media's (`BASE_URL`, `MEDIA_URL`, `ALLOWED_HOSTS`), sets a cookie other than Cloudflare's `__cf_bm` and `cf_clearance` (and `CF_Authorization` with `ALLOW_CF_AUTHORIZATION=true`, for staging), or writes local or session storage or IndexedDB; three deliberate failures prove the check catches each. Also a page whose footer, or a comment form whose notes, lacks the privacy notice's link (`a.privacy-policy-link`); the seed publishes the privacy page only under the project's theme |
| **Budgets** (`lighthouserc.cjs`) | The median of three Lighthouse runs with mobile emulation over 2500 ms of Largest Contentful Paint, 199 ms of Total Blocking Time, or the page-weight budget |

On a failure, the job keeps `tests/e2e/reports/` as the artifact `front-end-reports`: Playwright's HTML report, with the expected, actual and diff screenshots, and the Lighthouse reports. The packages are pinned in `tests/e2e/package-lock.json`; Renovate moves `@playwright/test`, `@axe-core/playwright` and the image in one pull request, which needs new baselines. Run the checks locally after the smoke test, which leaves the site running with `--keep`:

```bash
sudo scripts/test/compose-smoke-test.sh --keep
sudo scripts/test/front-end-test.sh
sudo docker compose --profile install down -v
```

### Updating the baselines

A pull request that changes the look fails the screenshot check until its new baselines are committed in the same pull request, where the reviewer sees them. The baselines are made only in the pinned Playwright image, the environment CI compares them in, as Playwright's [Visual comparisons](https://playwright.dev/docs/test-snapshots) page asks ("run tests in the same environment where the baseline screenshots were generated"); a browser outside the image gives different pixels.

1. Download the failed run's artifact `front-end-reports`, open `playwright/index.html`, and check that each diff is the change the pull request intends, and nothing else.
2. On the pull request's branch, start the site and write the new baselines in the image (`sudo`, since the operator is not in the `docker` group; the files still belong to the operator):

    ```bash
    sudo scripts/test/compose-smoke-test.sh --keep
    sudo scripts/test/front-end-test.sh --update-snapshots --no-lighthouse
    sudo docker compose --profile install down -v
    git status --short tests/e2e/visual.spec.js-snapshots/
    ```

    **Expected:** the script ends with `Every check passed.`, and `git status` lists only the screenshots of the pages the change touches.

3. Commit the screenshots to the pull request (`git add tests/e2e/visual.spec.js-snapshots/<file>.png` for each), and push.

A new Playwright version (the Renovate group's pull request) changes the browser, so every screenshot is made again the same way in that pull request.

### Manual accessibility review

Automated checks find only some problems: Playwright's [Accessibility testing](https://playwright.dev/docs/accessibility-testing) page says "many accessibility problems can only be discovered through manual testing". Before a release that changes the theme or a page template, the operator checks the changed pages by hand: every action works with the keyboard alone, with a visible focus; the page reads in a sensible order with a screen reader (Orca on the workstation); the text stays readable at 200 per cent zoom; and images that carry meaning have alternative text that says it.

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
