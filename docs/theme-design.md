# Theme design

How the `russetleaf` block theme is designed and changed (Phase 1 [step 5.10](https://docs.russetleaf.dev/specs/phase-1/5.10-site-design/), [ADR 1025](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1025-site-design-in-git/)): in the Site Editor of a local WordPress, never in production, and saved back into `wp-content/themes/russetleaf/` in Git. Outside the local design setup, the `lock-site-editor` must-use plugin denies `edit_theme_options`, so the Site Editor cannot change templates, template parts, styles, navigation or fonts in staging or production.

> **Click-path note:** the Site Editor and Create Block Theme change their screens without notice, and their documentation can lag behind. Check [Create Block Theme's page](https://wordpress.org/plugins/create-block-theme/) before following a step; where the screen differs, follow the screen and fix this guide.

## What the theme holds

| Path | What it is |
|---|---|
| `wp-content/themes/russetleaf/style.css` | The theme's header (name, versions, GPL v3.0); no styles |
| `wp-content/themes/russetleaf/theme.json` | The palette as `light-dark()` values with `color-scheme: light dark`, so each visitor's setting picks the mode; the system font stack; sizes, spacing and block styles |
| `wp-content/themes/russetleaf/functions.php` | No fallback navigation post; the privacy link under the comment form once step 5.12 sets a privacy page; WordPress's emoji script removed, since it loads images from another host |
| `wp-content/themes/russetleaf/templates/` | `index`, `home`, `single` (a post), `page`, `archive` and `404` |
| `wp-content/themes/russetleaf/parts/` | `header`, `footer` and `comments` |
| `wp-content/themes/russetleaf/patterns/` | `hero`, `post-cards` and `about-project`, and two hidden from the block list: `site-logo` and `footer-links` |
| `wp-content/themes/russetleaf/assets/brand/` | Not in Git: the image build copies `brand/web/` here, and the design setup mounts it read-only |

Rules the theme keeps, which `tests/unit/ThemeTest.php` checks:

- **The logo by its file only:** the `site-logo` pattern builds the logo's URL from the theme's folder with `get_theme_file_uri()`; no template, part or pattern contains SVG markup, and none uses the Site Logo block, which takes a media-library attachment from the database. The logo is reserved and kept only in `brand/` ([ADR 1049](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1049-licensing/)).
- **Navigation with fixed links,** written in the header part, never a reference (`"ref"`) to a `wp_navigation` post.
- **Nothing from another host:** no fonts, scripts, styles or images from any host but the site's own; links to other sites are allowed.

## Part 1: Start the design setup

`compose.design.yaml` is layered on `compose.yaml`: the theme folder is mounted writable, `brand/web/` read-only at `assets/brand/`, Create Block Theme 2.10.2 is downloaded into a volume and checked against its SHA-256 checksum, and `WP_ENVIRONMENT_TYPE` is `local`, the one environment the lock leaves open. `compose.yaml` sets `local` too, so the smoke test (`scripts/test/compose-smoke-test.sh`) checks the lock by making its writes with `WP_ENVIRONMENT_TYPE=production`. Docker with Compose is needed.

1. From the repo's root, start the setup and install WordPress:

    ```bash
    export RUSSETLEAF_UID="$(id -u)" RUSSETLEAF_GID="$(id -g)"
    docker compose -f compose.yaml -f compose.design.yaml up --wait --detach --build
    docker compose -f compose.yaml -f compose.design.yaml run --rm install
    docker compose -f compose.yaml -f compose.design.yaml exec wordpress wp plugin activate create-block-theme
    docker compose -f compose.yaml -f compose.design.yaml exec wordpress wp option get stylesheet
    ```

    **Expected:** `design-plugins` logs `/tmp/create-block-theme.zip: OK`; the install prints `WordPress installed`; `Plugin 'create-block-theme' activated.`; the last command prints `russetleaf`.

2. Give the throwaway administrator `rl-ci-admin-test`, whose generated password was never printed, a temporary password, read at a prompt so it stays out of the shell's history and the clipboard keeps it for the sign-in. The block is one line, so pasting it runs the whole line, and `read` waits for the password before the rest runs:

    ```bash
    read -rsp 'Temporary password for rl-ci-admin-test: ' RL_DESIGN_PASSWORD && echo && docker compose -f compose.yaml -f compose.design.yaml exec -T wordpress wp user update rl-ci-admin-test --user_pass="${RL_DESIGN_PASSWORD}" --skip-email; unset RL_DESIGN_PASSWORD
    ```

    Once the prompt `Temporary password for rl-ci-admin-test:` shows, open the Bitwarden desktop app's **Generator** tab and generate an **Account password**, as the account sign-in guide's [generated passwords and passphrases](https://docs.russetleaf.dev/phase-1-russetleaf-dev/setup/account-sign-in/#generated-passwords-and-passphrases) sets it: **Password**; **Length** 24; **A-Z**, **a-z**, **0-9** and **!@#$%^&\*** on; **Minimum numbers** 1, **Minimum special** 1. Copy it and paste it at the prompt, which shows nothing as it is pasted. It is not saved as a Bitwarden item: the setup listens on `127.0.0.1` only, and the account is deleted with the setup's volumes in Part 3.

    **Expected:** `Success: Updated user 1.` or the user's own ID.

3. Open `http://localhost:8080/wp-admin/site-editor.php` in a browser and sign in as `rl-ci-admin-test`, pasting the password the clipboard still holds. If Bitwarden has cleared the clipboard since, repeat step 2 with a new password.

    **Expected:** the Site Editor opens on the `russetleaf` theme's home template.

## Part 2: Change the design and save it to the theme

1. Make the change in the Site Editor (a template, a part, a pattern or the styles), and select **Save**.
2. Select Create Block Theme's icon, to the right of **Save** at the top of the editor, and choose **Save Changes** (also labelled **Save Changes To Theme**). Leave **Localize Images** off, so no image, the logo least of all, is copied into the theme's folder.

    **Expected:** the change is written into the files under `wp-content/themes/russetleaf/`, owned by the user who owns the checkout.

3. Check what changed before committing:

    ```bash
    git status --short wp-content/themes/russetleaf
    git diff wp-content/themes/russetleaf
    git grep -n --untracked -e '<svg' -e 'wp:site-logo' -e 'localhost:8080' -- wp-content/themes/russetleaf || echo "none"
    git grep -n --untracked -e '<!-- wp:pattern {"slug":"russetleaf/site-logo"}' -e '<!-- wp:pattern {"slug":"russetleaf/footer-links"}' -- wp-content/themes/russetleaf/parts
    ```

    `--untracked` makes `git grep` read the files the export created as well, which `git diff` does not show: `git status` lists them with `??`, and each is read before it is added.

    **Expected:** only the intended files changed; the third command prints `none`; the last prints the pattern lines of the header and the footer. If the export replaced a pattern line with the pattern's own markup (a URL with `localhost:8080`), restore the line from the previous commit: the pattern must stay a reference, so its PHP builds the URL on every page.

4. Run the unit tests and the checks:

    ```bash
    docker build --target ci -t russetleaf-wordpress-ci:local .
    docker run --rm --user "$(id -u):$(id -g)" -v "${PWD}:/app" russetleaf-wordpress-ci:local composer run lint
    docker run --rm --user "$(id -u):$(id -g)" -v "${PWD}:/app" russetleaf-wordpress-ci:local composer run test:unit
    ```

    **Expected:** PHPCS and PHPStan report no errors; the unit tests end with `OK`.

5. Commit the theme's files on a branch, and open a pull request as [`AGENTS.md`](../AGENTS.md) describes.

If Create Block Theme fails on this WordPress version (2.10.2 is tested up to WordPress 6.9.12; the site runs 7.2), copy the block markup from the Site Editor's code editor (**Options**, then **Code editor**) into the template's or part's file by hand.

## Part 3: Stop the setup

1. Stop it and delete its volumes:

    ```bash
    docker compose -f compose.yaml -f compose.design.yaml --profile install down -v
    ```

2. Docker creates the read-only mount point `wp-content/themes/russetleaf/assets/brand/` as an empty folder owned by root. Git ignores it; remove it without `sudo` with the setup's `design-cleanup` service, which runs `rmdir` on it and on `assets/` in the same pinned image as `design-plugins`:

    ```bash
    docker compose -f compose.yaml -f compose.design.yaml run --rm design-cleanup
    ls wp-content/themes/russetleaf
    ```

    **Expected:** the first command prints nothing; `ls` lists no `assets` folder. `rmdir` removes only empty folders, so an error that a folder is not empty means a file was written there: find it with `ls -la wp-content/themes/russetleaf/assets`.

## Changing the logo or the icons

The logo's sources are `brand/rl-logo.svg` and `brand/rl-logo-mark.svg`. After a change, regenerate `brand/web/` and commit both together; [`brand/README.md`](../brand/README.md) records the change, the tools' versions and the human work:

```bash
scripts/brand/generate-icons.sh
```

## References

- [Create Block Theme](https://wordpress.org/plugins/create-block-theme/), WordPress.org (version 2.10.2; checked 2026-12-28).
- [The Font Library](https://make.wordpress.org/core/2024/03/14/new-feature-font-library/), Make WordPress Core: `fontLibraryEnabled` in `block_editor_settings_all` (checked 2026-12-28).
- [`do_favicon()`](https://developer.wordpress.org/reference/functions/do_favicon/), WordPress Developer Resources: the `do_faviconico` action (checked 2026-12-28).
- [`wp theme is-active`](https://developer.wordpress.org/cli/commands/theme/is-active/), WP-CLI: "Returns exit code 0 when active, 1 when not active" (checked 2026-12-28).
