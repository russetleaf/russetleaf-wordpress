# Design brief: russetleaf.dev

- **Status:** Draft, written from the plan and the step's spec ([step 5.10 spec](https://docs.russetleaf.dev/specs/phase-1/5.10-site-design/), decision 3A); waiting for the operator's corrections and approval before any design work.
- **Owner:** the operator, who approves this brief and the designs that follow it.
- **Step:** Phase 1 [step 5.10](https://docs.russetleaf.dev/phase-1-russetleaf-dev/plan/#step-510-site-design-and-brand), estimated at 12 to 24 hours.

## Purpose

russetleaf.dev is the project's public site: posts about how the RussetLeaf platform is built and run. It needs its own look, a logo and icons that are recognizably the project's, and a theme that is built and shipped like the rest of the platform: in Git, reviewed, and fixed in the image ([ADR 1025](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1025-site-design-in-git/)).

## Audience

Engineers who read how a platform is built and operated: platform, infrastructure, security and site reliability engineers, and people evaluating the same tools. They arrive from a search, a link or the documentation site, read one post closely, and follow links to the repositories and the architecture decisions.

## Tone

Plain, technical and calm, like the documentation: short sentences, no marketing language, no stock photography, no animation for its own sake. The design gets out of the way of long technical posts with code blocks.

## The russet-leaf idea

Autumn reds and browns, the color of a russet leaf, on a light, readable page, with a dark mode of the same family. The mark is a simple stylized leaf that reads at 16 pixels; the wordmark is "RussetLeaf" with its letters outlined as paths.

The proposed palette, derived from the placeholder mark and to be confirmed against the approved logo, is recorded with its contrast ratios in [`brand/README.md`](../brand/README.md#palette).

## Goals and how success is judged

The brief's acceptance, checked before the step closes:

1. **The newest post in one click:** the home page lists the posts newest first, each title a link, so a reader reaches the newest post with one click from any page (the header's first link is the home page).
2. **Contrast in both modes:** every text color meets WCAG 2.2 AA (at least 4.5:1, or 3:1 for large text) on the backgrounds it is used on, and borders of controls at least 3:1, in light and dark mode; text that is part of the logo has no contrast requirement.
3. **Page weight:** the home page, a post and an archive stay within step 5.11's budgets (Largest Contentful Paint 2.5 seconds or less, Total Blocking Time under 200 milliseconds, and the page-weight figure set at that build).
4. **Each visitor's own mode:** the browser's or operating system's light or dark setting picks the mode; there is no stored preference and no cookie.

## Deliverables

As the step's spec lists them:

- this brief, approved by the operator;
- the logo (a mark and a wordmark, SVG), the icons (an SVG icon, 32, 180, 192, 270 and 512 pixel PNGs, `favicon.ico`) and the 1200 by 630 share image, in `brand/`, with the trademark search recorded in [`brand/README.md`](../brand/README.md);
- the `russetleaf` block theme: `theme.json` with the light and dark palette and the system font stack; the templates home, post, page, archive and 404; the patterns hero, post cards and "about this project"; a footer and a comment form with a place for step 5.12's privacy link;
- the local design setup and the export ([theme design](theme-design.md));
- the `site-meta` and `lock-site-editor` must-use plugins, and the theme's activation on every sync.

## Time available

The step's estimate, 12 to 24 hours, including the logo's iterations with the operator.

## Reference sites for layout

Each is a reference for one layout idea, not for its look:

- [The Go blog](https://go.dev/blog/): a plain list of posts, newest first, with dates; long posts with code at a comfortable line length.
- [The Kubernetes blog](https://kubernetes.io/blog/): a technical project's posts beside links to its documentation.
- [The Cloudflare blog](https://blog.cloudflare.com/): post cards with a title, date and excerpt.
- [The Rust blog](https://blog.rust-lang.org/): a minimal header and footer, and a page that works without any script.

## Constraints

- **Requests only to the site's own hosts:** production `russetleaf.dev` and `media.russetleaf.dev` (step 5.2's decision 1); staging `staging.russetleaf.dev` and staging's own media host (step 5.6). The theme loads no fonts, scripts or images from anywhere else, which step 5.12's check enforces; no avatars from a third-party avatar service, no emoji images from WordPress's servers, no embedded third-party widgets.
- **Fonts:** the system font stack, `system-ui, sans-serif` (decision 2A); no font files.
- **Accessibility:** WCAG 2.2 AA contrast in both modes, visible focus outlines, landmarks (header, main, footer, navigation) and headings in order.
- **Weight:** step 5.11's budgets.
- **Licensing:** the theme is GPL v3.0; the logo and every file derived from it are reserved and kept only in `brand/`, and the theme refers to the logo's file and never inlines its SVG ([ADR 1049](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1049-licensing/)).
- **The design lives in Git:** nothing about the design is stored in the database except the active theme; the Site Editor is locked outside local design.

## Open points for the operator

- The palette's hues: russet `#9C3F1D`, bark `#6E4B33` and a warm off-white page, as proposed, or others.
- The hero's wording on the home page, now a draft: "How a small platform is built and run".
- The header's links: Posts, Documentation and Source code, as drafted.
- The reference sites: keep, replace or add.
