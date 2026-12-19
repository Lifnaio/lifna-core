# Moving Core onto lifna-ui v0.2

Core adopts the shared "ink and signal" design system in stages, so each one can ship and be checked on its own. Nothing here changes how Core's pages look until stage 2.

## Where Core starts

- Composer and npm pinned to lifna-ui v0.1 commits (`2286692` and `00b81bf`, which also differed from each other).
- `resources/css/app.css` imports only `tokens.css`; `tailwind.config.js` uses the preset.
- None of lifna-ui's Blade components or token classes are used. Views use raw Tailwind palette classes instead: about 4,300 of them across 137 files, mostly `slate-*` (2,773) and `purple-*` (884). By folder: `sites` 1,122, `environments` 590, `admin` 507, `components` 410, `marketing` 358, `security-updates` 203, then everything else under 150 each.

## Stage 1: pin v0.2.0, stay light (this PR)

- Composer `lifnaio/lifna-ui: 0.2.0` and npm `github:Lifnaio/lifna-ui#v0.2.0`, the same release in both. Until the tag exists the PR pins the PR 6 head commit so CI can run the full suite against it.
- Every full-page layout sets `data-theme="light"` on `<html>`. v0.2's `tokens.css` switches its variables, and the browser's `color-scheme`, to dark when the OS is dark and the page names no theme. Core's slate classes would stay light while native controls and scrollbars went dark. A test fails if a new layout forgets the attribute.
- Expected visual change: none. Breakpoints are identical at the default text size (v0.2 states them in `em`), the theme variables are unused, and the fonts are unchanged.

## Stage 2: base styles and the brand

- Import `@lifnaio/ui/css/lifna-ui.css` instead of `tokens.css`. That adds themed plain form fields, the focus ring, underlined prose links, reduced motion and the skip-link style.
- Bundle Inter and JetBrains Mono through `@fontsource-variable` (no CDN).
- Replace `<x-logo>`'s PNG with `<x-lifna::logo product="cloud">` (the same violet tile and white layers symbol, drawn in SVG), and the favicon with the published `brand/cloud.svg`.
- Add `<x-lifna::behaviours />` once in each layout. Its CSP nonce comes from `Vite::useCspNonce()`.

## Stage 3: views onto tokens, one area per PR

Order by risk and reach: shared components and layouts first (`components`, 410), then `sites` and `environments` (the main product, 1,700), `servers`, `deployments`, `backups`, then `admin`, `marketing` and the rest. In each PR:

1. Swap raw classes for tokens with the mapping in lifna-ui's `docs/migration-0.2.md`, for example `bg-white` → `bg-surface`, `border-slate-200` → `border-line`, `text-slate-500` → `text-fg-muted`, and `bg-red-50 text-red-700` → `bg-danger-soft text-danger-fg`.
2. Replace hand-built buttons, badges, menus, modals, tables and toasts with the `<x-lifna::…>` components, which bring keyboard, focus and contrast handling.
3. Remove the sidebar gradient (the identity has no gradients).
4. Add the folder to a raw-palette test (as Pilot's ThemeTest does) so it can't regress.
5. Compare before and after screenshots of that area's pages.

## Stage 4: dark mode

When no view uses raw palette classes, remove `data-theme="light"`, add `<x-lifna::theme-script />` and `<x-lifna::theme-toggle />`, and review every page in both themes.

## Upgrading later

Bump Composer and npm together to the same tag, read the release notes, and run the suite. Never point either at `main`.
