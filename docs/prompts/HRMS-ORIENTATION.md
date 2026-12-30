# Orientation layout

Keywords: PWA, portrait, landscape, orientation, phone layout, desktop shell.

The signed-in app keeps one Blade layout. Rotation does not reload the page.

## Phone

A phone is a touch screen whose short side is 540px or less. Device orientation comes from `screen.orientation`, not from the visual viewport, so the on-screen keyboard does not flip the shell.

`resources/views/partials/shell-orient.blade.php` sets `html[data-shell]`:

| Value | When | Layout |
|---|---|---|
| `phone` | Phone in portrait | Existing mobile UI: glass bottom bar, card stacks, phone filter sheets |
| `land` | Phone in landscape | Desktop shell: sidebar, top bar, tables, and grids |
| `desk` | Tablet, laptop, or a wide window | Width breakpoints already in `public/assets/css/app.css` |

Portrait phone rules stay the 700px and 900px blocks, gated with `html:not([data-shell="land"])`. Landscape skips those blocks so the desktop sidebar, crumb, search, tables, and multi-column grids show. Safe-area padding covers the notch on the side.

The menu button on landscape collapses the sidebar the same way it does on a wide desktop. Lists use page buttons. Filter sheets sit in the toolbar.

## Do not

- Reload the layout on rotate.
- Lock orientation in the manifest. `portrait-primary` stays a preference. See `docs/prompts/HRMS-PWA.md`.
- Treat a tablet short side above 540px as a phone.
- Cache the signed-in HTML in the service worker.
