# UI System — Kamari Farma

## Layout Strategy
- Single AppShell for authenticated pages (kasir/admin/dokter).
- GuestLayout unchanged for auth pages.
- Print/PDF views remain outside AppShell.

## Tokens
- **Container:** `max-w-7xl mx-auto px-4 sm:px-6 lg:px-8`
- **Spacing Rhythm:** section `mt-6`, cards `p-5`, tables `px-4 py-3`
- **Typography:**
  - Page title: `text-2xl font-bold text-slate-900`
  - Section title: `text-sm font-semibold text-slate-900`
  - Muted text: `text-xs text-slate-500`
- **Colors:** use `slate` scale for neutrals, `blue` for primary actions, `emerald/rose/amber` for status.

## Components
- **Layouts:**
  - `layouts/app-shell` (sidebar + topbar + content)
  - `layouts/sidebar` (role-aware navigation, collapsible)
  - `layouts/topbar` (burger, page title, user actions)
- **UI:**
  - `ui/page-header` (title, subtitle, actions slot)
  - `ui/card` (surface + padding)
  - `ui/table` (table scaffolding)
  - `ui/button` (primary/secondary/danger/ghost)
  - `ui/badge` (status/neutral)
  - `ui/alert` (success/error/warning/info)

## Accessibility
- Focus rings: `focus:ring-2 focus:ring-blue-500/20`.
- Buttons and links have visible focus states and sufficient contrast.
- Sidebar toggle uses `aria-label` and `aria-expanded`.

## Sidebar Behavior
- Collapsible with persisted state in localStorage.
- Desktop: expanded `w-64`, collapsed `w-20` (icon-only).
- Mobile: overlay + backdrop.
- localStorage key: `ui.sidebar.collapsed`.
