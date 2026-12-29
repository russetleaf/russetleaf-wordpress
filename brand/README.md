# RussetLeaf brand files

> **Placeholder.** The SVG files here are concept 0, written for the operator's first preview; they are not the RussetLeaf logo. The logo is chosen and edited by the operator from rendered previews (Phase 1 [step 5.10](https://docs.russetleaf.dev/specs/phase-1/5.10-site-design/), decision 1A), the icons are then generated from it, and the trademark search below is done, before anything is published.

## Reservation

The RussetLeaf **logo** (the mark and the wordmark) and every file **derived from it** (the favicon set, the site and touch icons and the Open Graph share image), together with the **RussetLeaf name** as the project's identity, are reserved: Copyright Steven Scully, all rights reserved. They are **not** covered by the GNU General Public License v3.0 that covers the rest of this repository ([ADR 1049](https://docs.russetleaf.dev/phase-1-russetleaf-dev/adr/1049-licensing/)).

- These files exist only in `brand/` folders. The image build copies `brand/web/` into the `russetleaf` theme; the theme and the `site-meta` plugin refer to the files and never inline the logo's SVG, so the theme in Git never contains the logo.
- A fork may use all the GPL code and documentation, and must replace the name and the logo.
- The palette below is not a brand asset: colors on their own stay GPL, with the theme's `theme.json`.
- The script that generates the icons, `scripts/brand/generate-icons.sh`, is GPL code and lives outside this folder.

## Files

The names follow the rule proposed for the naming standard (pending the operator's approval): `rl-<asset>[-<variant>][-<size>].<extension>`, with `favicon.ico` keeping the name browsers ask for.

| File | What it is | Status |
|---|---|---|
| `rl-logo.svg` | The logo: the mark and the wordmark, horizontal; light and dark colors through `prefers-color-scheme` | Placeholder (concept 0; the wordmark is still a text element, not outlined paths) |
| `rl-logo-mark.svg` | The mark alone, the source of every icon | Placeholder (concept 0) |
| `web/rl-logo.svg`, `web/rl-logo-mark.svg` | Copies of the two sources, for the image build | Placeholder copies |
| `web/rl-icon.svg` | The SVG icon (the mark) | Placeholder copy |
| `web/rl-icon-32.png`, `web/rl-icon-180.png`, `web/rl-icon-192.png`, `web/rl-icon-270.png`, `web/rl-icon-512.png` | Square PNG icons: 32 and 192 pixels for browsers, 180 for Apple's touch icon, 270 and 512 for other platforms | Not generated yet |
| `web/favicon.ico` | 16, 32 and 48 pixels, for browsers without SVG icons (Safari before version 26) | Not generated yet |
| `web/rl-share-1200x630.png` | The Open Graph share image, the logo on the light background, at Meta's recommended size | Not generated yet |

## How the files are made

1. The logo's SVG is written by hand (decision 1A): drafts from Claude, previewed as rendered images, chosen and edited by the operator; the wordmark's letters are converted to outlined paths, so the logo never depends on a font installed on the visitor's system.
2. The files in `web/` are generated from the two sources by `scripts/brand/generate-icons.sh`, with `rsvg-convert` (from the `librsvg` library) and ImageMagick, both open source, and committed, so the image build only copies them:

    ```bash
    scripts/brand/generate-icons.sh
    ```

3. The tools' versions, which the script prints, are recorded here with the date: not generated yet.

## Human work

What copyright can protect is the human-authored part of the logo: the choice among previews and the edits made by hand (the United States Copyright Office's guidance on works containing AI-generated material). Each change to the logo is recorded here.

| Date | Change | By |
|---|---|---|
| 2026-12-28 | Concept 0 (placeholder): a leaf with a central vein and three pairs of side veins, and the word "RussetLeaf" in the system font | Claude, from the draft design brief |

## Palette

Proposed from the placeholder mark and the draft design brief, to be confirmed against the approved logo. Each color has a light and a dark value; `theme.json` writes them as `light-dark()`, so each visitor's own setting picks the mode. Contrast ratios are computed with WCAG 2.2's formula; text needs at least 4.5:1 (3:1 for large text), and borders of controls 3:1.

| Name (slug) | Light | Dark | Used for |
|---|---|---|---|
| Base (`base`) | `#fbf7f2` | `#1b1613` | The page's background |
| Surface (`surface`) | `#f3ebe2` | `#27201b` | Cards, the footer, code blocks |
| Contrast (`contrast`) | `#2b211c` | `#eee5dc` | Body text and headings |
| Russet (`primary`) | `#9c3f1d` | `#ee9466` | Links, buttons, the mark |
| Bark (`secondary`) | `#6e4b33` | `#d2b094` | The hero's text |
| Muted (`muted`) | `#6a5d54` | `#b3a69c` | Dates and captions |
| Border (`border`) | `#8f7b6b` | `#85756a` | Borders and separators |

| Pair | Light | Dark |
|---|---|---|
| Contrast on base | 14.73:1 | 14.41:1 |
| Contrast on surface | 13.31:1 | 12.90:1 |
| Russet on base | 6.27:1 | 7.74:1 |
| Russet on surface | 5.66:1 | 6.93:1 |
| Bark on base | 7.25:1 | 8.86:1 |
| Muted on base | 5.95:1 | 7.56:1 |
| Muted on surface | 5.38:1 | 6.76:1 |
| Base on russet (button text) | 6.27:1 | 7.74:1 |
| Border on base | 3.78:1 | 4.06:1 |
| Border on surface | 3.41:1 | 3.63:1 |

## Trademark search

Not done yet: done before the logo is published, as the step's spec sets, and recorded here with the date and each result. The searches, in classes 9 (software), 41 (online publications) and 42 (software and online services):

| Source | What is searched | Date | Result |
|---|---|---|---|
| The United States Patent and Trademark Office's Trademark Search | The word mark "RussetLeaf" and close variants ("Russet Leaf") | — | — |
| The design search codes of the United States Patent and Trademark Office | The mark's figurative elements (a leaf) | — | — |
| The EU Intellectual Property Office's `eSearch plus` | The word mark | — | — |
| `TMview` | The word mark, across the national and regional offices | — | — |
| The World Intellectual Property Organization's Global Brand Database | The word mark, and the mark by image search | — | — |
| An internet search | Unregistered (common-law) use of the name, which the clearance guidance of the United States Patent and Trademark Office asks for "at a minimum" | — | — |

A conflicting mark stops the publication, and the name and mark are reconsidered with the operator.
