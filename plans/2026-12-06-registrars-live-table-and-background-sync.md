# Registrars: infinite scroll, sortable columns and background sync

Date: 2026-12-06

## Goal

1. Replace the registrar table pagination with automatic loading on scroll.
2. Make the Auto-renew, Transfer lock and Nameservers columns sortable.
3. Move "Sync now" / "Sync all providers" to the background and surface its
   progress and result on the registrars page.
4. Analyse whether the frontend and/or backend technology should change. The
   `update.php` DDNS update endpoint must keep working unchanged.

## Technology analysis

The application is a server-rendered PHP 8.5 console: one controller file per
page, a small `View` helper, plain CSS and a single ~150-line `app.js`. There is
no build step, no package manager on the frontend, no JavaScript framework and
no separate API server.

Options considered:

| Option | Verdict |
| --- | --- |
| Rewrite backend to Node/Go/Python | Rejected. The valuable part is the registrar/AWS integration layer (`src/Registrar`, `src/Dns`, `src/Toolbox`). A rewrite adds months of risk and would have to re-implement the router-friendly `update.php` contract, encryption, i18n and the existing tests for no user-visible gain. |
| Rewrite frontend as an SPA (React/Vue/Svelte + bundler) | Rejected for now. It adds a build pipeline, a second deployment artefact, duplicate auth/session handling, and a full re-implementation of every page for three features. |
| Keep PHP, add progressive enhancement with vanilla JS | **Chosen.** A JSON rows endpoint and a status endpoint reuse the existing repository, `View` rendering, auth, CSRF, i18n and theme. No new runtime dependency, no build step, and the DDNS path is untouched. |
| Queue/worker service (Redis, workers) | Rejected for this change. The app already ships as a single container. The existing `registrar_sync_state` lock table plus a small SQL job table are enough for background sync, and `fastcgi_finish_request()` releases the HTTP response before the sync continues in the same PHP-FPM worker. A cron/CLI path (`bin/registrars-sync.php --queue`) remains available for operators. |

If the project later needs a rich client (optimistic inline editing of
registrar settings), the same JSON endpoints can back an SPA without touching
the sync/registrar layer. That migration should be incremental, page by page.

## Implementation

### Backend

* `migrations/011_registrar_sync_jobs.php` adds `registrar_sync_jobs`, a small
  queue with `pending` / `running` / `success` / `failed` / `skipped` states.
* `src/Registrar/RegistrarSyncQueue.php` enqueues one job per provider (deduping
  active jobs), claims jobs atomically and stores the outcome. Stale jobs are
  recovered so a restarted PHP-FPM cannot block future syncs.
* `RegistrarSyncService::processQueue()` runs pending jobs and records results.
  The existing `sync()` and per-provider `flock()` are reused unchanged.
* `src/Support/Background.php` finishes the HTTP response first, then runs the
  queue. On non-FPM SAPIs it flushes the response and continues.
* `public/registrars_rows.php` returns rendered table rows as JSON for the
  scroll loader (same filters, server-side sorting).
* `public/registrars_sync_status.php` returns live job state, per-provider
  labels, stat counters and a banner/toast message, all translated in PHP.
* `RegistrarRepository::paginate()` gains a whitelisted `sort`/`dir` pair:
  `provider`, `domain`, `expires`/`days_left`, `auto_renew`, `locked`,
  `nameservers`, `last_seen`. `NULL` values always sort last.

### Frontend

* The table loses its pagination block. `app.js` loads the next 50 rows when a
  sentinel below the table enters the viewport (`IntersectionObserver`), with a
  visible "Load more" fallback and an end-of-list message.
* Sortable headers are server-side. Clicking one resets to page 1 and toggles
  the direction; the URL keeps `sort`/`dir` so a refresh keeps the order.
* Sync buttons enqueue and redirect immediately. The registrars page polls the
  status endpoint while a job is pending/running, updates every provider card,
  the stat counters and a banner, shows a toast when the batch finishes and
  refreshes the first table page.
* First page is still server-rendered, so the page remains useful without
  JavaScript (though only the first 50 rows are shown).

### Out of scope

* `update.php` is untouched. No route, parameter or response changes.
* Provider adapters, credentials and the existing capability matrix are
  untouched.
