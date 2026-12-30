# Theme design

How the `russetleaf` block theme is designed and changed (Phase 1 [step 5.10](https://docs.russetleaf.dev/specs/phase-1/5.10-site-design/), [ADR 1025](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1025-site-design-in-git/)): in the Site Editor of a local WordPress, never in production, and saved back into `wp-content/themes/russetleaf/` in Git. Outside the local design setup, the `lock-site-editor` must-use plugin denies `edit_theme_options`, so the Site Editor cannot change templates, template parts, styles, navigation or fonts in staging or production.

> **Click-path note:** the Site Editor and Create Block Theme change their screens without notice, and their documentation can lag behind. Check [Create Block Theme's page](https://wordpress.org/plugins/create-block-theme/) before following a step; where the screen differs, follow the screen and fix this guide.

## What the theme holds

| Path | What it is |
|---|---|
| `wp-content/themes/russetleaf/style.css` | The theme's header (name, versions, GPL v3.0); no styles |
| `wp-content/themes/russetleaf/theme.json` | The palette as `light-dark()` values with `color-scheme: light dark`, so each visitor's setting picks the mode; the system font stack; sizes, spacing and block styles |
| `wp-content/themes/russetleaf/functions.php` | No fallback navigation post (the privacy link under the comment form is added by the `comment-privacy` must-use plugin, and WordPress's emoji script, which loads images from another host, is removed by the `privacy-settings` must-use plugin, both step 5.12, so both hold whatever theme is active) |
| `wp-content/themes/russetleaf/templates/` | `index`, `home`, `single` (a post), `page`, `archive`, `404` and `privacy-policy` (the privacy notice, step 5.12) |
| `wp-content/themes/russetleaf/parts/` | `header`, `footer` and `comments` |
| `wp-content/themes/russetleaf/patterns/` | `hero`, `post-cards` and `about-project`, and two hidden from the block list: `site-logo` and `footer-links` |
| `wp-content/themes/russetleaf/assets/brand/` | Not in Git: the image build copies `brand/web/` here, and the design setup mounts it read-only |

Rules the theme keeps, which `tests/unit/ThemeTest.php` checks:

- **The logo by its file only:** the `site-logo` pattern builds the logo's URL from the theme's folder with `get_theme_file_uri()`; no template, part or pattern contains SVG markup, and none uses the Site Logo block, which takes a media-library attachment from the database. The logo is reserved and kept only in `brand/` ([ADR 1049](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1049-licensing/)).
- **Navigation with fixed links,** written in the header part, never a reference (`"ref"`) to a `wp_navigation` post.
- **Nothing from another host:** no fonts, scripts, styles or images from any host but the site's own; links to other sites are allowed.
- **No internal notes in a template:** an HTML comment in a template is sent in every page's source, so notes about the templates are kept here, never in the theme's files.

## Pending answers in the privacy notice

Two lines of `wp-content/themes/russetleaf/templates/privacy-policy.html` state answers to decisions of [step 5.12](https://docs.russetleaf.dev/specs/phase-1/5.12-compliance-and-privacy/) that are still pending the operator. Each line is changed, or kept, once its decision is answered, and its row here is then removed.

| Line | Text it starts with | Decision, pending the operator |
|---|---|---|
| 31 | `<li><strong>Privacy requests:</strong>`, the legal basis for privacy requests ("Legal basis: legitimate interests, answering the request and keeping it answered") | Step 5.12 decision 7 |
| 50 | `<li>The erasure log:`, the erasure log's retention ("as long as any backup taken before the erasure exists, so at most 12 months after the erasure") | Step 5.12 decision 8 |

The erasure log's code, `wp-content/mu-plugins/erasure-log/erasure-log.php`, does not yet match these answers: its log format (the file header) and `parse_log()` accept bare hexadecimal entries only. Each gap is marked `PENDING` in the code with its decision, as in the table below, and is built, and its row here removed, once its decision is answered.

| Gap | What the code lacks | Decision, pending the operator |
|---|---|---|
| Retention | An erasure date on each entry, and the pruning of entries older than the retention the notice states (12 months) | Step 5.12 decision 8 |
| Key rotation | A key-version field on each entry, so entries made with an earlier key stay usable after the key is rotated | Step 5.12 decision 4, the HMAC key's lifetime and rotation |

## Part 1: Start the design setup

`compose.design.yaml` is layered on `compose.yaml`: the theme folder is mounted writable, `brand/web/` read-only at `assets/brand/`, Create Block Theme 2.10.2 is downloaded into a volume and checked against its SHA-256 checksum, and `WP_ENVIRONMENT_TYPE` is `local`, the one environment the lock leaves open. `compose.yaml` sets `local` too, so the smoke test (`scripts/test/compose-smoke-test.sh`) checks the lock by making its writes with `WP_ENVIRONMENT_TYPE=production`. Docker with Compose is needed. Create Block Theme 2.10.2 is tested up to WordPress 6.9.12 and the site runs 7.2, so wherever its screens differ from this guide, the screen is the final check.

1. From the repo's root, check the state the setup assumes (read-only):

    ```bash
    git branch --show-current
    git status --short wp-content/themes/russetleaf
    docker info --format '{{.ServerVersion}}'
    ss -ltn 'sport = :8080' | tail -n +2
    ```

    **Expected:** the branch the design change is meant for (a new branch, never `main`); no lines from `git status`; a Docker version number; no lines from `ss`.
    If `git status` lists files, commit or remove them first, because Part 2 step 3 reads every change in the folder as the design's. If `docker info` reports that it cannot connect, start Docker. If `ss` prints a line, something already listens on port 8080: an earlier setup is stopped with Part 3, and any other program has to be stopped before going on.

2. Start the setup and install WordPress:

    ```bash
    export RUSSETLEAF_UID="$(id -u)" RUSSETLEAF_GID="$(id -g)"
    docker compose -f compose.yaml -f compose.design.yaml up --wait --detach --build
    docker compose -f compose.yaml -f compose.design.yaml logs design-plugins
    docker compose -f compose.yaml -f compose.design.yaml run --rm install
    docker compose -f compose.yaml -f compose.design.yaml exec wordpress wp plugin activate create-block-theme
    docker compose -f compose.yaml -f compose.design.yaml exec wordpress wp option get stylesheet
    ```

    `up --detach` does not stream the services' logs, so the third command shows `design-plugins`' output.

    **Expected:** the `design-plugins` logs show `/tmp/create-block-theme.zip: OK`, or `Create Block Theme is already in the volume` when the volume was kept from an earlier run; the install prints `WordPress installed`; the activation prints `Plugin 'create-block-theme' activated.` and `Success: Activated 1 of 1 plugins.`; the last command prints `russetleaf`. Every later command in this guide runs in this same terminal, which holds the `RUSSETLEAF_UID` and `RUSSETLEAF_GID` exports.

3. Give the throwaway administrator `rl-ci-admin-test`, whose generated password was never printed, a temporary password, read at a prompt so it stays out of the shell's history and the clipboard keeps it for the sign-in. The block is one line, so pasting it runs the whole line, and `read` waits for the password before the rest runs:

    ```bash
    read -rsp 'Temporary password for rl-ci-admin-test: ' RL_DESIGN_PASSWORD && echo && docker compose -f compose.yaml -f compose.design.yaml exec -T wordpress wp user update rl-ci-admin-test --user_pass="${RL_DESIGN_PASSWORD}" --skip-email; unset RL_DESIGN_PASSWORD
    ```

    Once the prompt `Temporary password for rl-ci-admin-test:` shows, open the Bitwarden desktop app. If it is locked, it asks for the Bitwarden master password of the project's account (from memory). Open its **Generator** tab and generate an **Account password**, as the account sign-in guide's [generated passwords and passphrases](https://docs.russetleaf.dev/phase-1-russetleaf-dev/setup/account-sign-in/#generated-passwords-and-passphrases) sets it: **Password**; **Length** 24; **A-Z**, **a-z**, **0-9** and **!@#$%^&\*** on; **Minimum numbers** 1, **Minimum special** 1. Copy it, paste it at the prompt, which shows nothing as it is pasted, and press Enter. It is not saved as a Bitwarden item: the setup listens on `127.0.0.1` only, and the account is deleted with the setup's volumes in Part 3.

    While the command runs, the password is in the arguments of `docker compose exec` on the workstation and of `wp` in the container, where `ps` would show it; WP-CLI's `--user_pass` takes the password as "A string that contains the plain text password for the user". That exposure lasts a second, on the workstation only, for a throwaway account on local data, and is accepted for this setup.

    **Expected:** `Success: Updated user 1.` or the user's own ID.

4. Open `http://localhost:8080/wp-admin/site-editor.php` in a browser and sign in as `rl-ci-admin-test`, pasting the password the clipboard still holds. If Bitwarden has cleared the clipboard since, repeat step 3 with a new password.

    **Expected:** the Site Editor shows the site's home page, which uses the `russetleaf` theme's `home` template, beside its sidebar menu: **Identity**, **Styles**, **Pages**, **Navigation**, **Patterns** and **Templates**.

## Part 2: Change the design and save it to the theme

The Site Editor changes templates, template parts and styles. It does not change the theme's patterns (`hero`, `post-cards`, `about-project`, `site-logo` and `footer-links`): WordPress marks a theme's patterns with a lock, and editing one means duplicating it into a site pattern, which Create Block Theme would then save as a second pattern file with its markup expanded. So patterns are changed by hand in their PHP files under `wp-content/themes/russetleaf/patterns/`, and **Save Patterns** stays off in step 2.

1. Make the change in the Site Editor (a template, a part or the styles), and select **Save** at the top of the editor. A panel lists the templates, parts and styles with changes, each with a box, and a button at its foot that saves them; WordPress's documentation does not name the panel's title or that button. Leave every box checked and select the panel's save button, the one at the foot of the list.

    **Expected:** the panel closes and the editor no longer marks the items as changed. The change is now in the database only.

2. Select Create Block Theme's icon, to the right of **Save** at the top of the editor. In the **Create Block Theme** sidebar, select **Save Changes to Theme**. The **Save Changes** screen lists nine boxes; set them as follows, then select **Save Changes** at its foot:

    | Box | Setting | Why |
    |---|---|---|
    | **Save Fonts** | on | The theme's fonts stay in the theme |
    | **Save Style Changes** | on | The styles are part of the change |
    | **Save Template Changes** | on | The templates and parts are part of the change |
    | **Process Only Modified Templates** | on | Unchanged templates are not rewritten |
    | **Save Patterns** | off | Patterns are changed by hand (above) |
    | **Localize Text** | off | The theme's text stays as written |
    | **Localize Images** | off | No image, the logo least of all, is copied into the theme's folder |
    | **Remove Navigation Refs** | on | The header keeps fixed links, never a `"ref"` to a `wp_navigation` post |
    | **Remove Taxonomy Query** | off | No template here uses one |

    **Expected:** an alert reads `Theme saved successfully. The editor will now reload.`, and the editor reloads after it is dismissed. The change is written into the files under `wp-content/themes/russetleaf/`, owned by the user who owns the checkout.

3. Check what changed before committing:

    ```bash
    git status --short wp-content/themes/russetleaf
    git diff wp-content/themes/russetleaf
    git grep -n --untracked -e '<svg' -e 'wp:site-logo' -e 'localhost:8080' -e '"ref"' -- wp-content/themes/russetleaf || echo "none"
    git grep -n --untracked -e '<!-- wp:pattern {"slug":"russetleaf/site-logo"}' -e '<!-- wp:pattern {"slug":"russetleaf/footer-links"}' -- wp-content/themes/russetleaf/parts
    ```

    `--untracked` makes `git grep` read the files the save created as well, which `git diff` does not show: `git status` lists them with `??`, and each is read before it is added.

    **Expected:** only the intended files changed; the third command prints `none`; the last prints the pattern lines of the header and the footer. If the save replaced a pattern line with the pattern's own markup (a URL with `localhost:8080`), restore the line from the previous commit: the pattern must stay a reference, so its PHP builds the URL on every page.

4. Run the unit tests and the checks:

    ```bash
    docker build --target ci -t russetleaf-wordpress-ci:local .
    docker run --rm --user "$(id -u):$(id -g)" -v "${PWD}:/app" russetleaf-wordpress-ci:local composer run lint
    docker run --rm --user "$(id -u):$(id -g)" -v "${PWD}:/app" russetleaf-wordpress-ci:local composer run test:unit
    ```

    **Expected:** PHPCS and PHPStan report no errors; the unit tests end with `OK`.

5. Commit the theme's files on the branch from Part 1 step 1 and push it. Staging names each file, never `git add -A`, and the commit is signed:

    ```bash
    git add <each changed or new file under wp-content/themes/russetleaf>
    git diff --cached --stat
    git commit -S -m "Step 5.10: <what the design change does>"
    git push -u origin "$(git branch --show-current)"
    ```

    **Expected:** `git diff --cached --stat` lists only the theme's files; the commit is made; the push ends with the branch set up to track `origin`. The push goes over SSH and asks for a touch of the primary YubiKey (no password). Then open the pull request from the repo's template:

    ```bash
    gh pr create --title "Step 5.10: <what the design change does>" --body-file <a file written from .github/pull_request_template.md>
    gh pr checks --watch
    ```

    **Expected:** `gh pr create` prints the pull request's address; `gh pr checks --watch` ends with every check passed. It is merged with `gh pr merge --squash` only then.

If Create Block Theme fails on this WordPress version, copy the block markup from the Site Editor's code editor (**More Options**, the three vertical dots at the top right, then **Code editor**) into the template's or part's file by hand. The menu's tooltip may read **Options**.

## Part 3: Stop the setup

These commands run in the terminal from Part 1, which holds the exports. In a new terminal, run `export RUSSETLEAF_UID="$(id -u)" RUSSETLEAF_GID="$(id -g)"` first: Compose reads the whole of `compose.design.yaml` for every command and refuses to run without them.

1. Stop it and delete its volumes:

    ```bash
    docker compose -f compose.yaml -f compose.design.yaml --profile install down -v
    ```

    **Expected:** Compose lists each container and the network as removed, and each named volume as removed; no line reports an error.

2. Docker creates the read-only mount point `wp-content/themes/russetleaf/assets/brand/` as an empty folder owned by root. Git ignores it; remove it without `sudo` with the setup's `design-cleanup` service, which runs `rmdir` on it and on `assets/` in the same pinned image as `design-plugins`:

    ```bash
    docker compose -f compose.yaml -f compose.design.yaml run --rm design-cleanup
    ls wp-content/themes/russetleaf
    ```

    **Expected:** the first command prints at most the progress lines Compose writes for creating and removing the container, and no error; `ls` lists no `assets` folder. `rmdir` removes only empty folders, so an error that a folder is not empty means a file was written there: find it with `ls -la wp-content/themes/russetleaf/assets`.

## Changing the logo or the icons

The logo's sources are `brand/rl-logo.svg` and `brand/rl-logo-mark.svg`. After a change, regenerate `brand/web/` and commit both together; [`brand/README.md`](../brand/README.md) records the change, the tools' versions and the human work:

```bash
scripts/brand/generate-icons.sh
```

## References

- [Create Block Theme](https://wordpress.org/plugins/create-block-theme/), WordPress.org (version 2.10.2; checked 2026-12-28).
- [The Font Library](https://make.wordpress.org/core/2024/03/14/new-feature-font-library/), Make WordPress Core: `fontLibraryEnabled` in `block_editor_settings_all` (checked 2026-12-28).
- [`do_favicon()`](https://developer.wordpress.org/reference/functions/do_favicon/), WordPress Developer Resources: the `do_faviconico` action (checked 2026-12-28).
- [Create Block Theme 2.10.2, `src/editor-sidebar/save-panel.js`](https://github.com/WordPress/create-block-theme/blob/v2.10.2/src/editor-sidebar/save-panel.js): the **Save Changes** screen's boxes and defaults, and the saved alert (checked 2026-12-28).
- [Site Editor](https://wordpress.org/documentation/article/site-editor/), WordPress.org documentation: the sidebar menu, **Save**, **More Options** and **Code editor** (checked 2026-12-28).
- [Patterns in the Site Editor](https://wordpress.org/documentation/article/site-editor-patterns/), WordPress.org documentation: theme patterns are locked and edited only as duplicates (checked 2026-12-28).
- [`docker compose up`](https://docs.docker.com/reference/cli/docker/compose/up/), Docker: `--wait` streams logs "unless --detach is set" (checked 2026-12-28).
- [`wp plugin activate`](https://developer.wordpress.org/cli/commands/plugin/activate/) and [`wp user update`](https://developer.wordpress.org/cli/commands/user/update/), WP-CLI (checked 2026-12-28).
- [`wp theme is-active`](https://developer.wordpress.org/cli/commands/theme/is-active/), WP-CLI: "Returns exit code 0 when active, 1 when not active" (checked 2026-12-28).
