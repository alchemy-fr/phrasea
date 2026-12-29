# Databox client

Databox web client, built with
Next.js (App Router), React 19, TypeScript, Tailwind CSS v4, TanStack Query,
Zustand, react-hook-form + zod and Radix primitives.

## Development

Everything runs through Docker (nothing is installed on the host):

```bash
# install deps (from the repository root)
dc run --rm dev pnpm install --filter databox-client

# start the dev server (profile `databox`)
dc up -d databox-client
# => https://databox.${PHRASEA_DOMAIN}

# checks
dc run --rm dev pnpm --filter databox-client typecheck
dc run --rm dev pnpm --filter databox-client lint
dc run --rm dev pnpm --filter databox-client test
```

The Keycloak client (`DATABOX_CLIENT_ID`, redirect URIs on `DATABOX_CLIENT_URL`)
is provisioned by the configurator.

A user already signed in to Keycloak (from the dashboard, expose, uploader…)
arrives signed in: without a stored session, the app checks the SSO session at
startup with a `prompt=none` authorization in a hidden iframe redirected to
`/silent-check-sso.html` (5 s at most, then anonymous): the Content Security
Policy allows Keycloak in `frame-src` (see below).

## Runtime configuration

The same image runs against any stack: the configuration is read from the
container environment at request time (see `src/lib/config/server.ts`), never
baked at build time.

| Variable | Description |
|---|---|
| `DATABOX_API_URL` | Databox API base URL |
| `DATABOX_CLIENT_URL` | Public URL of this client |
| `ALLOWED_FRAME_ANCESTORS` | Other sites allowed to embed the pages (CSP `frame-ancestors`, space separated), set by `src/proxy.ts`; the share pages are embeddable anywhere |
| `ALLOW_INDEXING` | Whether the search engines may index the client, in `robots.txt` and the robots meta tag (default `false`, `DATABOX_CLIENT_ALLOW_INDEXING` in `.env`) |
| `KEYCLOAK_URL`, `KEYCLOAK_REALM_NAME`, `CLIENT_ID` | OpenID Connect settings |
| `AUTO_CONNECT_IDP` | Optional IdP hint |
| `SOCKUDO_HOST`, `SOCKUDO_KEY`, `NOTIFICATIONS_ENABLED` | Realtime |
| `S3_MULTIPART_*`, `S3_MAX_OBJECT_SIZE`, `MAX_UPLOAD_FILE_SIZE`, `ALLOWED_FILE_TYPES` | Uploads |
| `DASHBOARD_CLIENT_URL`, `DISPLAY_SERVICES_MENU` | Services menu |
| `MATOMO_URL`, `MATOMO_SITE_ID`, `MATOMO_MEDIA_PLUGIN_ENABLED`, `MATOMO_DISABLE_COOKIES`, `MATOMO_COOKIE_CONSENT` | Matomo analytics (see `doc/tech/Databox/analytics.md`) |
| `SENTRY_DSN`, `SENTRY_ENVIRONMENT`, `SENTRY_TUNNEL_RATE_LIMIT_PER_IP`, `SENTRY_TUNNEL_RATE_LIMIT_GLOBAL` | Browser errors reported to Sentry (see below) |
| `CSP_REPORT_ONLY`, `CSP_EXTRA_SOURCES` | Content Security Policy (see below) |
| `DATABOX_TICKETING_ENABLED`, `DATABOX_TICKETING_JIRA_*` | Ticketing (see below) |
| `CONFIGURATOR_S3_*`, `CONFIG_IS_PUBLIC`, `STACK_CONFIG_SRC`, `STACK_CONFIG_REFRESH_INTERVAL` | Stack configuration (see below) |

## Stack configuration and themes

Like the other clients, this one reads the **stack configuration**: the
configurator entries (`Global Config` in the API admin) that the API dumps to
`config.json` in the static bucket. It carries the `logo` and the
**organisation theme** (`databox.theme`). The PHP APIs fetch it once at
container start (`lib/bash/configurator/get-config.sh`); this server reads it
at request time, so that the theme is served as CSS with the page (no flash,
no extra request):

- when `CONFIGURATOR_S3_ENDPOINT` / `CONFIGURATOR_S3_BUCKET_NAME` are set,
  `config.json` is fetched from the bucket (same URL and signature rules as
  `get-config.sh`, `VERIFY_SSL` honoured) and cached for
  `STACK_CONFIG_REFRESH_INTERVAL` seconds (default 60), so that a change made
  by an administrator needs no restart;
- otherwise (or when the bucket cannot be reached) the file written at
  container start is read (`STACK_CONFIG_SRC`, default
  `/etc/app/stack-config.json`).

The theme menu has two independent choices: the **appearance** (light / dark
/ system, handled by next-themes with the `dark` class) and the **theme**
(`data-theme` on `<html>`): the base palette, ten built-in presets or, when
one is defined, the organisation theme. Every preset is a light palette with a
dark alternative and its own font, corner radius, base size and letter spacing
(`styles/themes.css` of `@alchemy/theme`, `[data-theme='<id>']` and
`.dark[data-theme='<id>']`). Each preset is set in one of ten popular Google
fonts, self-hosted by Next (`src/googleFonts.ts` of the same package, nothing
is fetched from Google at runtime) and reached through the custom property it
defines — the families are renamed at build time, so `src/fonts.ts` is what
maps a font id to it. The base font size of a theme drives the whole Tailwind
text scale (`--text-…` in the `@theme` block of
`@alchemy/ui/styles/base.css`): the sizes are fixed rem
values out of the box, so without it only the elements inheriting the size of
the body would follow.

Administrators define the organisation theme from *Customize theme…*
(`/admin/theme`): a light palette of hex colors, an optional dark alternative,
the corner radius, the base font size, the letter spacing and the font —
one of the built-in Google fonts, a font list of their own, or **font files
they upload**. Everything is previewed live on the page in either appearance.
Saving goes through `PUT /client-theme` on the API, which stores the
`databox.theme` configurator entry (validated with the same rules as the
schema of the entry) and schedules the push of `config.json` to the bucket.
The "apply by default" option makes it the theme of users who never picked one.
The editor warns about the text colors under a contrast of 4.5:1 with their
background (WCAG AA), without preventing the save: the colors are applied as
chosen. The built-in palettes must stay above it, and above 3:1 for the borders
of checkboxes, radios and switches (`contrast.test.ts` of `@alchemy/theme`).

An uploaded font is kept in that entry as a data URI, like the logo of the
global configuration (at most four faces, woff2/woff/ttf/otf, 300 000
characters each — subset the font). The palette is inlined in the page so
that it never flashes; the `@font-face` rules are served apart by
`/api/theme-fonts`, addressed by the digest of their content and cached for
good.

## Error monitoring (Sentry)

When `SENTRY_DSN` is set (`CLIENT_SENTRY_DSN` of the stack), the browser
errors are reported to Sentry by the browser SDK (`@sentry/react`, errors
only: neither tracing nor replay), tagged with `app.id` / `app.name` and the
signed-in user. The SDK posts its envelopes to the same origin route
`/api/relay` (no ad blocker, no CORS), which relays them to the project of
`SENTRY_DSN` only, behind an in-memory rate limit of the client process:
`SENTRY_TUNNEL_RATE_LIMIT_PER_IP` envelopes per minute and per IP (30) and
`SENTRY_TUNNEL_RATE_LIMIT_GLOBAL` per minute for all IPs (300). The shared
code lives in `@alchemy/core` (`monitoring/*`, `server/sentryTunnel*`).

## Content Security Policy

`src/proxy.ts` sets the Content Security Policy of the pages at request time,
with a new nonce for every response (`@alchemy/core/security/*`): a
script only runs if it bears the nonce or was loaded by one that does
(`'strict-dynamic'`). Next puts it on its own scripts; the inline scripts of
the layout (theme pre-paint) read it from the `x-nonce` request
header. The other sources come from the environment
(`src/lib/security/csp.ts`): the API, the realtime server (`SOCKUDO_HOST`), Mapbox when `MAPBOX_TOKEN` is set, the dashboard (services menu), Keycloak, the buckets
(`CONFIGURATOR_S3_ENDPOINT`, `CLOUD_FRONT_URL`), Matomo and
`CSP_EXTRA_SOURCES` (space separated, for any other host serving files to the
pages, fonts and stylesheets included). Styles stay allowed inline, and as `data:` (the theme of the photo editor).

The policy is only reported (`Content-Security-Policy-Report-Only`) unless
`CSP_REPORT_ONLY` is false; `frame-ancestors` stays enforced meanwhile, along with a `script-src`
allowing any source that carries the nonce: only the client itself and the sites of
`ALLOWED_FRAME_ANCESTORS` (space separated, `DATABOX_ALLOWED_FRAME_ANCESTORS` in `.env`) may embed
the pages, the share pages (`/s/…`) excepted, which any site may embed. The violations show in the browser
console and, when `SENTRY_DSN` is set, are relayed to its project by the same
origin route `/api/relay/csp` (same rate limits as `/api/relay`; the DSN
never reaches the browser). `/silent-check-sso.html` has no policy: a static
page whose inline script cannot bear the nonce.

## Ticketing (JIRA)

When `DATABOX_TICKETING_ENABLED` is true, a floating button (bottom left of
the app shell, signed-in users only, still clickable above an open dialog)
opens a report form. The ticket is pushed
to JIRA by the `POST /api/ticketing` route handler, enriched with:

- the page the user was on (URL, title, locale, theme, timezone, viewport,
  screen, user agent, last uncaught JS errors of the session),
- their session (user id, username, email, roles, groups, Keycloak session id),
  rebuilt **server side** from the access token — the browser never sends its
  own identity, and the token is validated against Keycloak's userinfo
  endpoint before anything is created,
- an optional screenshot (Screen Capture API, or an image pasted with Ctrl+V),
  uploaded as an issue attachment.

The JIRA reporter is the user's JIRA account, looked up by the email of their
session (the service account otherwise, the description then starting with a
"Reported by" line). The form proposes an assignee, searched among the
assignable users of the project by `GET /api/ticketing/assignees`.

The JIRA credentials stay in the server container: only `ticketing.enabled`
reaches the browser. Ticket creation is rate limited to 5 per user / 10 min
and per process, the assignee search to 60 per user / minute.

| Variable | Description |
|---|---|
| `DATABOX_TICKETING_ENABLED` | Enables the module (default `false`) |
| `DATABOX_TICKETING_JIRA_URL` | JIRA base URL, e.g. `https://acme.atlassian.net` |
| `DATABOX_TICKETING_JIRA_USER` | JIRA Cloud account email (Basic auth). Leave empty on Server/DC to authenticate with a PAT |
| `DATABOX_TICKETING_JIRA_API_TOKEN` | API token (Cloud) or personal access token (Server/DC) |
| `DATABOX_TICKETING_JIRA_PROJECT_KEY` | Target project key |
| `DATABOX_TICKETING_JIRA_ISSUE_TYPE` | Issue type for improvements / questions (default `Task`) |
| `DATABOX_TICKETING_JIRA_BUG_ISSUE_TYPE` | Issue type for bugs (defaults to the above) |
| `DATABOX_TICKETING_JIRA_LABELS` | Labels added to every issue (default `databox`); `databox-<kind>` is always added |
| `DATABOX_TICKETING_JIRA_API_VERSION` | `3` = Cloud / ADF (default), `2` = Server/DC / wiki markup |
| `DATABOX_TICKETING_JIRA_DEFAULT_ASSIGNEE` | Assignee pre-filled in the form: an email (looked up in JIRA) or a JIRA id (accountId on Cloud, username on Server/DC). Empty: none |
| `KEYCLOAK_INTERNAL_URL` | Keycloak URL reachable from the container, used to verify the reporter's token (falls back to `KEYCLOAK_URL`) |

## Layout

```
src/
  app/            Next.js routes (App Router). Shareable dialogs are
                  intercepting routes under app/(app)/@modal.
  components/ui   Design-system primitives specific to Databox
  features/       Domain modules (search, assets, collections, upload…)
  lib/            Config, auth, API client, realtime, utils
  i18n/           Languages and translations of Databox
  types/          API contracts
```

The code shared with the other Next.js clients lives in workspace packages
(`lib/js/core`, `i18n`, `theme`, `ui`):

- `@alchemy/ui`: design-system primitives (Radix + Tailwind), modals,
  the unsaved changes guard, the elements of the top bar (logo, services
  link, settings, language and user menus) and the base stylesheet;
- `@alchemy/theme`: palettes, presets, organisation theme, theme menu;
- `@alchemy/i18n`: languages, i18next setup and the translations common
  to every client (a client's own translations override them key by key);
- `@alchemy/core`: OIDC client, stack and runtime configuration, Matomo,
  OAuth callback page and session expired dialog.

The top bar (`components/layout/TopBar`) is permanent chrome: it always shows
the logo, where the user is and the user menu. Screens that take over the
window — asset viewer, basket view, batch attribute editor — are laid out
*below* it (`belowTopBar` in `components/layout/chrome.ts`), and publish their
name to it with `usePageTrail(label, href?)`, which renders as
`Assets › Basket X › Asset Y`: the trail is the way back out (and stacks when
a screen opens over another).

**Link previews** (Open Graph, Twitter) of a public share (`/s/:id/:token`,
never indexed): the name of its asset (or of the first one, `(+N)`) and its
first image, read anonymously from the API by the server
(`src/lib/seo/shareMetadata.ts`); the image is served under a stable URL,
`/api/og/share/:id/:token`, the API giving URLs signed for a while only. That route fetches the
image from the storage of the stack (`CONFIGURATOR_S3_ENDPOINT`, `CLOUD_FRONT_URL`, the API); a file
stored as a URL of another host is only fetched from the public Internet, never from a private
address.

## Feature coverage (vs. `databox/features.md`)

Implemented:

- Search: full-text, AQL conditions (hand-written parser/serializer/validator,
  builder UI), filter suggestions in the search input (`@field:` → value →
  condition, values from the client and `/assets/suggest?definition=`),
  facets (list, boolean, date histogram, geo distance, settings and
  ordering), sort & grouping, saved searches (privacy, management), debug ES
  dialog, URL-addressable search state.
- Results: grid & list layouts (virtualized), dividers, selection (Ctrl+A,
  ranges), hover preview, display options, context menu, infinite scroll.
- Assets: viewer (image zoom/pan, video/audio, PDF), side panel resized on
  its own for the tabs and for the editor (two remembered widths),
  whose single-line tabs (the rest under “…”) hold everything about the asset
  — info (attributes, metrics, attachments, discussion, integrations,
  appears-in), renditions, versions, permissions, workflow, operations, ES
  document — plus an edit mode toggled from the toolbar, story carousel
  (browses the items of the story in place), photo editor (Toast UI
  integration), copy/move/delete/restore/export/replace source/save as,
  batch attribute editor (undo/redo, preview).
- Files & quarantine: analysis chips, quarantine banner, duplicate merge,
  file manage dialog.
- Upload: dropzone, URL import, templates, stories, pending uploads, toasts.
- Workspaces admin: info/edit/permissions, entity lists (values,
  import/export, merge, moderation), attribute definitions & policies,
  rendition definitions & policies, asset policies, integrations, attribute
  filter rules.
- Collections tree (CRUD, move, notifications, permissions, trash),
  baskets (panel, switcher with per-basket actions, view with the same
  display options as the results, manage, integrations), share links & embed,
  ACL editor with inherited permissions, display profiles (organize + grid
  card editor), workflows view, operation tasks, discussion
  with mentions, notifications & realtime (Sockudo/Pusher), preferences
  (theme, UI & data locale), keyboard shortcuts, runtime configuration.
- Themes: light / dark / system appearance, ten presets (palette, Google
  font, radius, tracking, each with a dark alternative), and the organisation
  theme customized by administrators (stack configuration, compiled server
  side), with its own uploaded fonts.
- Ticketing: floating button creating a JIRA issue with the page context, the
  user session and an optional screenshot.

CMS pages are **not** part of this client: the resource stays on the API side,
nothing renders or manages it here.

Not (fully) implemented yet:

- Annotations / drawing tools on the viewer.
- Leaflet / OpenStreetMap maps (the geo facet is list-only).
- Page-by-page PDF player (iframe fallback is used).
- Vendor-specific integration UIs, apart from the Toast UI photo editor
  (Rekognition boxes, Remove.bg compare).
- Translations: `en` and `fr` are complete, `de` / `es` fall back to English.

## End-to-end tests (Cypress)

The e2e suite lives in the repository-level Cypress project
(`cypress/cypress/e2e/databox/`), one spec per feature domain of
`databox/features.md` (`01-navigation-auth` … `27-stories`, `16` left out
with the CMS pages). Each spec
seeds its own workspace through the API with the `databox-admin` service
account (`lib/api.js`), logs in once through Keycloak with `cy.session`
(`lib/app.js`) and cleans up after itself. Stable hooks are exposed with
`data-testid` attributes (`cy.getBySel(...)`).

Run the whole suite against a running stack (profiles `databox` and
`cypress` enabled):

```bash
dc run --rm cypress
```

Run a single spec:

```bash
dc run --rm cypress --spec cypress/e2e/databox/02-search.cy.js
```

The CI flow (`bin/dev/run-tests-in-ci-conditions.sh`) starts
`databox-client` and runs the same suite.

Things the specs rely on (see `lib/api.js` / `lib/app.js`):

- A workspace created through the API has none of the defaults the admin UI
  gives it: the seed replicates `WorkspaceCreator` (rendition policy, the
  Main / Preview / Thumbnail chain, the read-metadata and rendition
  integrations) so that uploads get renditions, and adds a `Title` attribute
  flagged *fill from name* because the asset name is stored as an attribute.
- Asset names are indexed for prefix matching only: seeded assets use single
  distinct words (`Alpha`, `Bravo`…).
- AQL conditions use the attribute `slug`; sort and facet keys use the
  `searchSlug` (`keywords_text_m`).
- Radix portals (select lists, popovers, toasts) live outside the dialogs:
  `cy.selectOption()`, `expectToastText()` and `cy.dialog()` escape any
  `.within()` scope and wait for the open animation before typing.
