# Customer UI system

Customer-facing pages use the Blade components in `resources/views/components` so a change remains consistent across the portal.

- `app-layout` provides the near-white canvas, the existing responsive sidebar, flash messages, focus treatment, and shared design tokens.
- `card`, `button`, `badge`, `status-dot`, `empty-state`, `page-header`, `toast`, `confirm-modal` and `usage-meter` come from the shared [lifna-ui](https://github.com/Lifnaio/lifna-ui) package and keep their bare names (`<x-button>`). Change them in lifna-ui first, release a tag, then bump both `composer.json` and `package.json` to it. `alert`, `label`, `input` and `field-error` are available as `<x-lifna::…>`.
- `action-toolbar` and the other components in `resources/views/components` are Lifna-only.
- Site grids use `sites/_site_card.blade.php` for dynamic domain, status, usage, plan, environment, and deployment data.

The visual tokens intentionally use Lifna purple for calls to action, links, focus, and selected states; neutral surfaces use 12px card radii, 8px controls, restrained 1px borders, and a minimal elevation shadow. The shared workspace fills the available width with 16px mobile, 24px tablet/laptop, and 32px wide-desktop gutters; individual forms retain readable maximum widths. Customer pages including the dashboard, sites, environment and deployment workflows, backups, security updates, export, support, account settings, and billing reuse these components rather than introducing page-specific styling. Usage trends show an explanatory state when only one snapshot exists instead of drawing a misleading line.
