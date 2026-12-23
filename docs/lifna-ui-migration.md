# Moving Core onto lifna-ui v0.2

Core adopts the shared "ink and signal" design system from [lifna-ui v0.2.0](https://github.com/Lifnaio/lifna-ui/releases/tag/v0.2.0) in stages, so each one can ship and be checked on its own. Stage 1 already changes how the shared components look (see below), so it needs a visual check before it merges. lifna-ui's own upgrade notes are `docs/migration-0.2.md` in that repository.

## Where Core starts

- Composer and npm pinned to lifna-ui v0.1 commits (`2286692` and `00b81bf`, which also differed from each other).
- `resources/css/app.css` imports only `tokens.css`; `tailwind.config.js` uses the preset.
- lifna-ui's components are used under their bare names: `AppServiceProvider` registers the package's layer folders (`LifnaUiServiceProvider::componentPaths()`; v0.2 groups components into foundations, primitives, components, patterns and layouts) with no prefix, so `<x-button>` is lifna-ui's button. The package also registers every component as `<x-lifna::…>`, and Lifna's logo, product icons and product switcher under their own namespace, `<x-lifna-brand::…>`. The brand folder is deliberately not registered for bare names. About 700 tags: `button` 200, `card` 184, `badge` 124, `page-header` 59, `empty-state` 41, `label` 20, `alert` 19, `field-error` 18, `confirm-modal` 11, `toast` 10, then `input`, `status-dot`, `usage-meter`. `<x-logo>` is Core's own (app components win). Outside those components, views use raw Tailwind palette classes instead: about 4,300 of them across 137 files, mostly `slate-*` (2,773) and `purple-*` (884). By folder: `sites` 1,122, `environments` 590, `admin` 507, `components` 410, `marketing` 358, `security-updates` 203, then everything else under 150 each.

## Stage 1: pin v0.2.0, stay light (this PR)

- Composer `lifnaio/lifna-ui: 0.2.0` and npm `https://codeload.github.com/Lifnaio/lifna-ui/tar.gz/refs/tags/v0.2.0`, the same release (`acfb8ea`) in both. npm uses the tag's tarball instead of lifna-ui's suggested `github:Lifnaio/lifna-ui#v0.2.0` so the lockfile keeps an integrity hash and `npm ci` stays quiet in the hosted build (see `.npmrc`). If the tag ever moved, `npm ci` would fail on the hash rather than install something else.
- Every full-page layout sets `data-theme="light"` on `<html>`. v0.2's `tokens.css` switches its variables, and the browser's `color-scheme`, to dark when the OS is dark and the page names no theme. Core's slate classes would stay light while native controls and scrollbars went dark. A test fails if a new layout forgets the attribute.
- Expected visual change: the shared components take the v0.2 look everywhere Core uses them. Primary buttons turn ink instead of purple (`variant="danger"` and `"accent"` use the `-solid`/`-on` pair), cards, badges and alerts move to the token colours and radii, inputs grow to 40px with 16px text on phones, `confirm-modal` becomes a native `<dialog role="alertdialog">` that starts on Cancel (`openConfirmModal(id)` still works), toasts become raised neutral surfaces whose icon carries the tone (dismissed through `data-toast-dismiss`; errors stay until dismissed), so `app-layout` now renders flash messages inside `<x-toast-region>`, the fixed bottom-right corner, instead of above the page content. `page-header` draws its breadcrumbs with `<x-lifna::breadcrumbs>`, which marks the last crumb `aria-current="page"`, and `usage-meter` lets long labels wrap. Raw-class views around them stay as they are, so pages will mix both looks until stage 3. Breakpoints are identical at the default text size (v0.2 states them in `em`).
- Navigation and layouts don't change. v0.2.0 also ships app shells (`app-shell`, `app-header`, `app-sidebar`, `top-nav`, `nav-toggle`, `breadcrumbs`, `split-view`, `workspace-switcher`, `command-trigger`); they now resolve as bare names too, but no Core view uses them and none clashes with a Core component. Adopting them would be its own decision, not part of this migration.
- Before merging: screenshot the main pages (dashboard, site overview, environment, deployments, backups, admin, sign-in) in light at desktop and phone widths and compare them with `main`. `tests/Feature/LifnaUiComponentsTest.php` asserts the v0.2 classes.

## Stage 2: base styles and the brand

- Import `@lifnaio/ui/css/lifna-ui.css` instead of `tokens.css`. That adds themed plain form fields, the focus ring, underlined prose links, reduced motion and the skip-link style.
- Bundle Inter and JetBrains Mono through `@fontsource-variable` (no CDN).
- Replace `<x-logo>`'s PNG with `<x-lifna-brand::logo product="cloud">` (the same violet tile and white layers symbol beside the lowercase wordmark, drawn in SVG). `<x-lifna::logo>` is the generic, unbranded one. Use `tone="mono"` or `tone="outline"` on brand-purple or photo backgrounds.
- Run `php artisan vendor:publish --tag=lifna-brand` and point the favicon at `public/vendor/lifna-ui/brand/cloud.svg` (with `cloud-32.png` as the fallback) and `apple-touch-icon` at `brand/app/cloud-180.png`.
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

Bump Composer (`"lifnaio/lifna-ui": "x.y.z"`) and npm (the `refs/tags/vx.y.z` tarball URL) together to the same tag, run `composer update lifnaio/lifna-ui` and `npm install`, read the release notes, and run the suite. Never point either at `main` or a branch.

## Where the redesign branch leaves this

The Lifna Cloud redesign (PR 106) did stages 3 and 4 for the signed-in app in one pass:

- `app.css` imports `lifna-ui.css`, and `app-layout` is built from the lifna-ui shell (`app-shell`, `app-header`, `top-nav`, `app-sidebar`, `workspace-switcher`, `command-palette`). Navigation data comes from `App\Services\AppNavigation`.
- Raw palette classes in the app's views and scripts were mapped to tokens by script: slate to `fg`, `line`, `subtle` and `surface`; purple to `accent`; red, amber, emerald and blue to `danger`, `warning`, `success` and `info`. Dark terminal and log panels keep their fixed dark slate classes on purpose, so they look the same in both themes.
- `app-layout` no longer pins the light theme. It loads `<x-lifna::theme-script />` and offers `<x-lifna::theme-toggle />` in the account menu.
- Sign-in and other guest pages, docs and legal pages follow the chosen theme too. Still pinned or left alone: the marketing home page (unchanged, it belongs to the marketing redesign) and the standalone 503 page. Terminal and log panels stay dark in both themes on purpose. Fonts and the logo still come from the old sources (stage 2 items not yet done).
- Pinned to lifna-ui v0.3.0. That release adds conversation components (`composer`, `activity-summary`, `steps`), which Core does not use, and turns on Tailwind's `hoverOnlyWhenSupported`, so hover colours only apply on devices that can hover and a tapped control on a phone no longer stays highlighted.
