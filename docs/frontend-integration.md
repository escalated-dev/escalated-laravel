# Frontend integration

## Frontend Integration

Escalated ships a Vue component library and default pages via the [`escalated`](https://github.com/escalated-dev/escalated) npm package.

The same package is published as `@escalated-dev/escalated`, and both names get every release. An app that uses the scoped name can keep it; read `@escalated-dev/escalated` for `escalated` in the paths and imports below. Install only one of them: two copies would not share their state.

The pages build their links with the `route()` helper of [Ziggy](https://github.com/tighten/ziggy). Install it with `composer require tightenco/ziggy`, add `@routes` to your root view before `@vite`, and register its Vue plugin:

```ts
import { ZiggyVue } from '../../vendor/tightenco/ziggy';

// in setup() of createInertiaApp()
createApp({ render: () => h(App, props) })
    .use(plugin)
    .use(ZiggyVue)
    .mount(el);
```

### 1. Tailwind Content

The pages and components are Vue source styled with Tailwind, so your build has to scan them. Without that, the built CSS misses their classes (for example the admin sidebar stays hidden and buttons lose their backgrounds), often only in production builds.

For Tailwind CSS v3 and earlier, add the Escalated package to your Tailwind `content` config so its classes aren't purged:

```js
// tailwind.config.js
content: [
    // ... your existing paths
    './node_modules/escalated/src/**/*.{vue,js}',
],
```

Tailwind CSS v4 has no `content` array, and its automatic source detection skips `node_modules`. Add Escalated as a source in your app CSS file instead:

```css
/* resources/css/app.css */
@import 'tailwindcss';
@source '../../node_modules/escalated/src';
```

The path is relative to the CSS file; adjust it if yours lives somewhere else. Both snippets include the `.js` files as well as the `.vue` files: some badge colours are defined there.

### 2. Page Resolver

If your app already has Inertia and Vue configured, add the Escalated page resolver to your existing `app.ts`:

```ts
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';

const escalatedPages = import.meta.glob(
    '../../node_modules/escalated/src/pages/**/*.vue',
);

createInertiaApp({
    resolve: (name) => {
        if (name.startsWith('Escalated/')) {
            const path = name.replace('Escalated/', '');
            return resolvePageComponent(
                `../../node_modules/escalated/src/pages/${path}.vue`,
                escalatedPages,
            );
        }
        return resolvePageComponent(`./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'));
    },
    // ...
});
```

### 3. Plugins

Plugins import the package by its scoped name. Point that name at the one you installed:

```js
// vite.config.js
export default defineConfig({
    // ...
    resolve: { alias: { '@escalated-dev/escalated': 'escalated' } },
});
```

### Moving from the scoped name (Optional)

Run `npm uninstall @escalated-dev/escalated && npm install escalated`, add the alias above, and change the Tailwind and page resolver paths and your own imports to `escalated`.

### 4. Theming (Optional)

Register the `EscalatedPlugin` to render Escalated pages inside your app's layout — no page duplication needed:

```ts
import { EscalatedPlugin } from 'escalated';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

createInertiaApp({
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .use(EscalatedPlugin, {
                layout: AuthenticatedLayout,
            })
            .mount(el);
    },
});
```

Your layout component must accept a `#header` slot and a default slot. Escalated will render its sub-navigation in the header and page content in the default slot.

Without the plugin, Escalated uses its own standalone layout with a simple nav bar.

### CSS Custom Properties

Pass a `theme` option to customize colors and radii:

```ts
app.use(EscalatedPlugin, {
    layout: AuthenticatedLayout,
    theme: {
        primary: '#3b82f6',
        radius: '0.75rem',
    }
})
```

| Property | Default | Description |
|----------|---------|-------------|
| `--esc-primary` | `#4f46e5` | Primary action color |
| `--esc-primary-hover` | auto-darkened | Primary hover color |
| `--esc-radius` | `0.5rem` | Border radius for inputs and buttons |
| `--esc-radius-lg` | auto-scaled | Border radius for cards and panels |
| `--esc-font-family` | inherit | Font family override |

### Available Components

| Component | Description |
|-----------|-------------|
| `ActivityTimeline` | Full audit log of ticket events |
| `AssigneeSelect` | Agent assignment dropdown |
| `AttachmentList` | File attachment display |
| `FileDropzone` | Drag-and-drop file upload |
| `PriorityBadge` | Priority level indicator |
| `ReplyComposer` | Rich text reply editor |
| `ReplyThread` | Chronological message thread |
| `SlaTimer` | SLA countdown display |
| `StatsCard` | Metric card for dashboards |
| `StatusBadge` | Ticket status indicator |
| `TagSelect` | Tag picker with colors |
| `TicketFilters` | Search and filter controls |
| `TicketList` | Paginated ticket table |
| `TicketSidebar` | Ticket metadata sidebar |

### User fields

Requesters, authors, assignees and other users in Escalated's pages carry only
their key, `user_display_column` and the fields in `escalated.page_user_fields`
(`name`, `email`, `avatar` and `is_online`). When the requester's model has an
`organization` or `company` (a column, or a relation you load), the ticket carries
its name as `organization`, not the record. If your own versions of the pages read another
column or appended attribute, add its name there. A renderer of your own
(`EscalatedUiRenderer`) still receives the full models.

### Shared Inertia Props

Escalated automatically shares data to all Inertia pages via `page.props.escalated`:

```js
page.props.escalated = {
    prefix: 'support',     // Route prefix from config
    is_agent: true,        // Current user can access agent views
    is_admin: false,       // Current user can access admin views
}
```

Use these to conditionally show nav links or restrict UI elements.
