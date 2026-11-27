# Customer UI system

Customer-facing pages use the Blade components in `resources/views/components` so a change remains consistent across the portal.

- `app-layout` provides the near-white canvas, the existing responsive sidebar, flash messages, focus treatment, and shared design tokens.
- `page-header` is the shared page title, breadcrumb, metadata, and action pattern.
- `card`, `button`, `badge`, `status-dot`, `empty-state`, and `action-toolbar` provide the reusable surface, control, state, and empty-flow patterns.
- Site grids use `sites/_site_card.blade.php` for dynamic domain, status, usage, plan, environment, and deployment data.

The visual tokens intentionally use Lifna purple for calls to action, links, focus, and selected states; neutral surfaces use 12px card radii, 8px controls, restrained 1px borders, and a minimal elevation shadow. Customer pages including the dashboard, sites, environment and deployment workflows, backups, security updates, support, account settings, and billing reuse these components rather than introducing page-specific styling.
