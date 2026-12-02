# socialmedia
Social Media Builder

## Where it lives

- Production: `https://joustmedia.com/portal/` (server folder `portal/`, deployed by
  `.github/workflows/deploy.yml` on every push to `main`).
- Staging: `https://joustmedia.com/portal-staging/` (server folder `portal-staging/`,
  deployed by hand via Actions > "Deploy to staging").
- The public folder used to be `/socialmedia/`. The app derives its URL prefix at runtime
  (`basePath()` in `helpers.php`), so no code refers to the folder name; the GitHub repo and
  the MySQL database keep the name `socialmedia`.
- Old links: drop the two files from `redirect-old-folder/` into the old, now-empty
  `socialmedia/` server folder and every `/socialmedia/...` URL 301s to `/portal/...` with
  its query string intact. That folder is excluded from deploys. See
  `redirect-old-folder/README.md`.

## Tests

`tests/run.sh` builds a local copy (MariaDB + PHP's built-in server, a fresh database migrated
with `migrate.php`, deterministic fixtures) and runs the HTTP smoke suites and the Playwright
checks. See `tests/README.md`. `tests/` is never deployed.

## Admin sign-in

`login.php` (email + password, `auth.php`). Since `migrate.php` step 56 the sign-in is an `admin_sessions` row
behind the cookie `jsm_admin_key` (random 256-bit token, only its sha256 stored; HttpOnly, SameSite=Lax, Secure on
HTTPS, path = the portal folder, so production and staging never share it; it expires with the hard maximum).
It lasts until **`admin_idle_hours`** (config.php, default **12**) without using the portal, and at most
**`admin_max_days`** (default **7**) after signing in; both are checked on every request against `last_seen_at`
(written at most every 5 minutes) and `created_at`, so changing them applies to existing sign-ins too.
The `jsm_admin` PHP session is only scratch state now (View as client, the Google OAuth state) and is rebuilt
whenever the host's session clean-up has deleted it — before step 56 that clean-up (shared hosting deletes idle
session files after `session.gc_maxlifetime`, ~24 minutes) signed the admin out every half hour or so.
Before step 56 the PHP session alone decides, as before; a PHP session signed in before it is carried over into
a row on its next request (no new sign-in), unless it is older than the hard maximum or a *Sign out everywhere*
came after it. `session_regenerate_id()` and a fresh key on every sign-in.

- **Sign out** (`logout.php`) revokes this browser's row. Manage → Tools → **Your sign-ins** lists every live
  device (*this device* marked) with *Sign out* per device, *Sign out other devices* (`admin-sessions.php`) and
  *Sign out everywhere* (`logout.php` POST `everywhere=1`, same-site only).
- **Signed out mid-page**: every reply then carries `X-Portal-Auth: signed-out`; `app.js` shows a banner whose
  *Sign in again* returns to the same page. `requireAdmin()` answers fetches with 401 JSON (`signIn`), and pages /
  form POSTs with the sign-in page (`reason=expired`: "You were signed out…") and back to the page (for a POST, the
  page the form was on). On client-facing pages an admin whose sign-in ended goes to `login.php`, not the client's
  magic link. Client sessions (below) are not affected by any of this.

## Client sign-in and clean links

Clients sign in; a bare `?client=<slug>` link no longer opens anything by itself.

- **Contacts** (Manage → Clients → a client → *Contacts*): the email addresses (name optional) that may
  sign in for that client — `client_contacts`, `migrate.php` step 40 (an old `companies.email` /
  `contact_email` / `client_email` / `notify_email` / `emails` column is copied in once, if one exists).
  Validated (a real address, ≤ 190 chars, unique per client, ≤ 50 per client). Removing a contact signs
  them out everywhere and kills their emailed links.
- **Sign-in** (`sign-in.php`, `/portal/sign-in` · `/portal/<client>/sign-in` for the client-branded page):
  the client types their email; when it is on a contact list the portal emails a one-time link (15 minutes,
  single use, only its sha256 stored — `client_login_tokens`, step 41). The page answers exactly the same
  for an unknown address, and the email goes out after the response is flushed. Rate limit: 3 requests per
  address and 10 per IP per 15 minutes (`auth_attempts`, step 43; unknown addresses count too). The link
  opens a *Continue* button (mail scanners that pre-open links cannot spend it) → a 30-day session:
  cookie `jsm_client` (random 256-bit token, HttpOnly, SameSite=Lax, Secure on HTTPS, path = the portal
  folder) + a `client_sessions` row (step 42) holding only the token's sha256, so it can be revoked. A
  fresh token on every sign-in (and `session_regenerate_id()` when a PHP session is open). Sign out:
  `sign-out.php` (tab bar footer on desktop, under Appearance on the client's Home on phones).
- **Signed in** (Manage → Clients → a client): every live device (who, browser, when, via email or link)
  with *Sign out* per device, *Sign out everywhere* per contact (also voids that contact's emailed deep
  links) and *Sign everyone out*.
- **View as client** (same card): the admin sees that client's portal exactly as the client does, without
  a magic link (an orange banner with *Exit*; `view-as.php`). The admin keeps admin rights on endpoints, but the pages
  post as the client: comments and decisions left while viewing as a client are logged as the client's and notify Slack
  (the banner says so).
- **Access** (`client-auth-lib.php` `portalAccessGate()`, run by `helpers.php`): every client-facing page
  and endpoint (`portalClientScripts()`) needs the admin session or a client session **for that client**.
  Pages redirect to sign-in with a return path and a friendly line; JSON endpoints answer 401 (no session,
  with a `signIn` URL — `App.post` follows it) or 403 (another client's). `clientOwnsCompany()` checks the
  session's company, never a posted slug. Admin-only scripts keep `requireAdmin()` (→ `login.php`); machine
  endpoints (`drive-ingest`, `agent-intake`, the digest cron, Slack / notify endpoints) are not gated by it. `preview.php`
  keeps its HMAC-signed URLs; **media files** (`media/`, `uploads/`) are still served statically by Apache
  with no session check, exactly as before.
- **Signed deep links** for emails: `clientLink($slug, 'posts/12', $email, $ttlDays = 30)` (absolute URL with
  `?k=<contact id>.<expiry>.<HMAC>`; the HMAC binds the company, contact, email, expiry and the contact's
  `link_epoch`). Opening it signs that contact in (unless the browser is already signed in for that client)
  and lands on the item. Set `client_link_secret` in the server's `config.php`.
- **Clean links**: `/portal/<client>/` (Home), `/<client>/posts[/<id>]`, `/<client>/assets`,
  `/<client>/tires[/<id>]`, `/<client>/emails[/<id>]`, `/<client>/pages[/<id>]`, `/<client>/flows[/<id>]`,
  `/<client>/projects`, `/<client>/emails/new`, `/<client>/emails/<id>/edit` (same for pages; tires
  `new` / `<id>/edit`), `/<client>/build`, `/<client>/manage[/<section>]`, `/portal/manage[/<section>]`,
  `/portal/sign-in`, `/portal/sign-out` — the full map is `portalRouteTable()` in `url-lib.php`. Every link
  is built by `portalUrl()` (PHP; `clientUrl()` / `pagePath()` / `manageUrl()` go through it) or
  `App.urls` (JS, from `window.PortalUrls`). Turn them on in **Manage → Tools → Clean links → Install**: it
  backs up `portal/.htaccess` (`.htaccess.bak-<time>`, never web-readable), puts its own block first and
  keeps everything else, every directive inside `<IfModule mod_rewrite.c>`, then requests
  `/portal/__clean-links-check`, `/portal/` and `/portal/sign-in` on the live server and puts the old file
  back if any of them fails. Clean links are printed only while that block is in place (or `clean_urls` in
  `config.php` forces it); without it every link stays `posts.php?client=…`. With it, old query-string URLs
  301 to the clean form. Extensionless scripts (`/portal/drive-ingest`, `/portal/agent-intake`, `/portal/slack-events`,
  `/portal/notify-cron`, …) are served by their `.php` first and never reach the router (`route.php`).
  Slugs that would shadow a portal page (`manage`, `posts`, `sign-in`, …) are refused for new clients.
- **Config keys** (server `config.php`; every key, once, in `config.example.php`): `client_link_secret`
  (deep-link HMAC key, 32+ random chars), `portal_url` (e.g. `https://joustmedia.com/portal` — every absolute
  link: Slack, emails, sign-in links), `clean_urls` (true / false to force), and the shared email keys below.
  Older names are still read as aliases (`url-lib.php` `portalConfigAliases()`): `portal_base_url` → `portal_url`,
  `mail_capture_dir` → `mail_sink_dir`, `auth_mail_from` / `auth_mail_from_name` / `auth_mail_reply_to` /
  `auth_mail_envelope` → `notify_from` / `notify_from_name` / `notify_reply_to` / `notify_envelope`.
- **Email**: one function, `notifyEmail(array $msg)` in `notify-lib.php` (`to`, `subject`, `text`, `html`, …).
  The sign-in email goes through the notifications outbox with an immediate send attempt
  (`notifySendEmailNow()`): it shows in Manage → Notifications → Delivery log, a failed first attempt is retried by
  the cron while the link is still valid, and the link is scrubbed from the row once handled. Sender: `notify_from`
  (default `lance@joustmedia.com`) with `notify_from_name` (default `Joust Media`). Any link a client receives by
  email is a `clientLink()` (`notifyItemLinkFor()`); Joust's own messages carry the plain admin URL.
- **Who said it**: a client comment records the signed-in contact (`activity_log.client_contact_id`, migrate step
  44); Slack thread replies and the admin's threads / feeds read "Jane Kenda (Kenda Tires)" (name, else email).

## Navigation and Manage (admin)

- **Tab bar** (`partials/tabbar.php`; bottom bar on phones, sidebar from 1024px). Admin: **Home · Assets ·
  [Tires] · Posts · [Emails] · [Pages] · Manage**, never more than 6 items: when a client has Tires, Emails
  *and* Pages, Emails and Pages share one "Emails/Pages" tab ("Emails" in the phone bar) and both pages
  carry an Emails · Pages switch (`navMergesEmailsPages()` / `emailsPagesSwitchHtml()`). The client's bar is
  unchanged (Home · Assets · [Tires] · Posts · [Emails] · [Pages] · Projects); the admin reaches Projects
  from Home and Manage → Tools. The top bar carries "+ New" and the Appearance button on every admin page.
- **Manage** (`manage.php`, admin only; `manageUrl()` / `manageNavHtml()` in `helpers.php`), four sections:
  **Clients** (default — create / edit, logos, Settings, the module toggles), **Export** (approved-asset
  zip + Recent exports + Image previews), **Drive** (`drive.php`) and **Tools** (New tire and each tire's
  Manage series, AI Builder, Prompt / Vehicle Library, Projects, email import / export + Audiences, Pages
  server rules, Send digest). Back links of the tool pages point at Manage → Tools (`adminToolsUrl()`).
- **Tire series management** lives on the tire: Assets → a tire → ⋯ → **Manage series** (or the button on a
  tire without series, `&manage=series` deep link): rename, reorder, delete, Google Drive link, add a series
  (name + Drive link), FTP folder (copy), Rescan folders, Repair server rules (`static/js/series-manage.js`
  → `tire-status.php` / `tire-upload.php`).
- **Old URLs** all redirect (301, one hop; `legacyAdminTarget()` shared by `studio.php`, `admin.php` and
  `legacy/admin.php`; `?msg=` kept):

  | Old | Now |
  |---|---|
  | `studio.php`, `admin.php`, `legacy/admin.php` | `manage.php` (Clients) |
  | `studio.php?client=…` | `manage.php?client=…` |
  | `…&tab=clients[&edit=]` | `manage.php?…&section=clients[&edit=]` |
  | `…&tab=export[&tire=&series=]` | `manage.php?…&section=export[&tire=&series=]` |
  | `…&tab=posts` | `posts.php?client=…` |
  | `…&tab=uploads`, `…&tab=batch`, `batch.php` | `posts.php?client=…&upload=1&dest=post&each=1` (Upload sheet) |
  | `…&tab=compose`, `…&newpost=1` | `posts.php?client=…&newpost=1` (New post pop-up) |
  | `…&tab=emails` / `…&tab=pages` | `emails.php` / `pages.php` |
  | `…&tab=renders[&tire=&series=]` | `assets.php?…&view=collections[&item=&series=&manage=series]` |
  | `…&upload=1[&dest=…]` | `posts.php?…&upload=1[&dest=…]` |
  | `legacy/feed.php`, `legacy/library.php`, `legacy/features.php` | `posts.php`, `assets.php?view=library`, the module's page |
  | `features.php?module=emails\|pages` | `emails.php` / `pages.php` |
  | `tires.php`, `add-tire.php` (no client) | Home (Choose a client) |

- **Classic admin → new UI** (the old `legacy/admin.php` dashboard is retired):

  | Classic admin | Now |
  |---|---|
  | Client picker / Switch client | Home → Choose a client; Manage → Clients |
  | Recent activity + Send digest now | Home activity feeds; Manage → Tools → Morning summary |
  | Default hashtags | Manage → Clients → Settings |
  | AI Builder profile (product type, industry) | Manage → Clients → Settings |
  | Add a Post | "+ New → New post" |
  | Add a Project | Home → Projects, Manage → Tools → Projects |
  | AI Builder | Manage → Tools → AI Builder |
  | Add a Tire / Email (module tiles) | Manage → Tools → New tire; "+ New → New email / New page" |
  | Post list (oldest first, show posted) | Posts (segments incl. Scheduled, months) |
  | Mark posted / Unmark | Post sheet → Mark Scheduled / Unmark Scheduled |
  | Content type (Post / Story / Reel) | Post sheet → ⋯ → Edit post… |
  | Edit | Post sheet → ⋯ → Edit post… |
  | Delete | Post sheet → ⋯ → Delete |
  | View | Posts deep link (`posts.php?post=<id>`) |
  | Save (download the images) | Post sheet → ⋯ → Download media |
  | 🚀 Post (copy caption + hashtags, open Facebook) | Post sheet → Copy caption |
  | Prompt / Vehicle Library | Manage → Tools |

## Posts: drafts and carousels

- **Draft** (`posts.status = 'draft'`, `migrate.php` step 35): a post Joust is still building.
  The client never sees it anywhere (lists, counts, badges, Home, activity, deep links;
  `status.php` answers 404 to the client seat). Uploads ("a draft post per file") and batch posts start as drafts
  with an empty caption; the agent team's posts arrive as drafts too (*Agent team intake* below). **Send for review** (Posts → Draft, or the post sheet;
  `status.php action=submit`) moves it to To Review and needs a caption first. Until step 35
  has run, those paths keep the old behaviour (To Review, placeholder caption).
- **Carousels**: up to `POST_MAX_MEDIA` (20, `helpers.php`) images / videos per post.
  `add-post.php` takes them as `assets[]` / `claimed[]`, or as one ordered `media[]` list
  (`image:<id>`, `library:<id>`, `tire:<id>`, `claim:<token>`) that also reorders and
  removes current media on edit.
- **+ New** (admin, top right of every page): New post · Upload · New email · New page.

## Notifications: Slack, reminders, Morning summary (cPanel > Cron Jobs)

Setup: `docs/slack-setup.md` (Slack app from `docs/slack-app-manifest.yml`, secrets in `config.php` — template
`config.example.php`; `config.php` is not in git). Code: `notify-lib.php` (outbox, Slack threads, escalation,
`notifyEmail()`), `notify-cron.php`, `slack-events.php`, `slack-actions.php`, `notify-thumb.php`, `notify-admin.php`
(Manage → Notifications), `transitions-lib.php` (status rules shared with the Slack buttons), `digest-lib.php`.
One cron every 5 minutes runs retries, reminders and the daily Morning summary:

```
*/5 * * * * curl -fsS -H "X-Notify-Token: <notify_cron_token>" "https://joustmedia.com/portal/notify-cron" >/dev/null 2>&1
```

The old `digest.php?source=cron` URL needs `&token=<notify_cron_token>` once that key is set (403 without); before
that it still runs, at most once per 20 hours. Remove the old digest cron when adding the one above.

## Emails

A per-client module for reviewing lifecycle / marketing emails the same way posts are
reviewed: each email has a code (the spreadsheet's "ID", e.g. `C1`, `R3`, `CX-017`), a title,
subject line, preview text, trigger, optional send date, priority, **Audiences** (who it is for:
Free / Pro / Renewal …; `email_groups` in the database) and a link to the rendered HTML (an
external URL, or HTML hosted by the portal under `media/emails/<client>/`). Statuses: **Draft** (admin only),
**To Review** (waiting on the client), **Approved**, **Needs changes** (denied with a note,
admin work queue) and **Live** (marked active by Joust; wins over the status for display).
Clients see To Review / Approved / Live rows and can approve, deny with a note, or comment;
Joust does everything else. Decisions and comments land in the activity feed, the daily
digest, and the Home screen (a "N emails ready for your review" card, Live emails with a
future send date under "Coming up", and "M emails need changes" + the latest client notes on
the admin's "Needs changes" card).

**After deploying**, open `migrate.php` while signed in as admin. It is idempotent and
creates `emails`, `email_groups` and `email_group_map`, and seeds the `emails` row in
`modules`. Until it has run, every page renders as if the client had no emails.

**Enabling the tab for a client**: Manage → Clients → the client's card → Emails tab → Turn on
(`client-admin.php action=module_toggle`, one `company_modules (company_id, module_id)` row; the
same row by hand in phpMyAdmin works too). Manage → Clients is the only place the portal switches
modules. The Emails tab also appears automatically once a client has at least one email row.

**URLs**

| URL | What it does |
|-----|--------------|
| `emails.php?client=<slug>[&status=pending\|approved\|live\|denied\|draft\|all][&audience=<slug>][&q=…][&email=<id>]` | List + detail sheet. Default segment is To Review; `email=<id>` deep-links one email (the segment follows the row). `denied` / `draft` are admin only. `&group=<slug>` (the old name) still filters the same way. |
| `email-status.php` (POST) | Approve / deny (note of at least 3 characters required) / comment / send for review / reset / mark live / delete. Mirrors `status.php`. |
| `add-email.php?client=<slug>[&edit=<id>]` | Admin create / edit form, including audiences. |
| `emails-io.php?client=<slug>&format=csv\|json` | Admin export (GET) and import (POST `file`, optional `dry_run=1`). |
| `manage.php?client=<slug>&section=tools` | Admin: email import (preview → apply), CSV / JSON export and audience management (rename / delete / add). (`studio.php?tab=emails` redirects to `emails.php`.) |
| `assign.php` | Admin: move emails / pages to another client, add to a flow, set audiences, create from "+ New" — see **Assigning emails and pages** below. |

**CSV contract** (header row, this order; matched case-insensitively on import):

```
Status, ID, Title, Sequence, Trigger, Subject Line, Preview Text, View Email, URL, Priority, Groups, Latest Note, Updated
```

- `Status` uses the spreadsheet's labels, emoji optional on import: `⚪ Not Started` (Draft),
  `🔴 Waiting Approval` (To Review), `🔵 Ready for Dev` (Approved), `🟣 Update Design`
  (Needs changes), `🟢 Active` (Live; imports as approved + live). Blank = Draft for new rows,
  "leave unchanged" for existing rows. Any other label imports as Draft and is reported.
- `ID` is the match key within the client (case-insensitive, trimmed): existing code = update,
  new code = create. A blank `ID` skips the row (reported); a duplicate `ID` later in the same
  file is ignored (reported as `duplicate`; the first occurrence wins).
- `#ERROR!` and `Active 👍` cells are treated as blank in every column except `Status`.
- `Sequence` = the first audience; `Groups` = all audiences, pipe-separated (`Free|Pro`). The
  column keeps its name so the client's sheet round-trips (an `Audiences` header imports too). On
  import the sequence is added to the audiences when missing; unknown names are created.
- `Trigger` keeps line breaks. `Priority` = Low / Medium / High (anything else = blank).
- `View Email`, `Latest Note` and `Updated` are export-only and ignored on import.
- Only the columns present are updated; a present-but-blank cell clears that field.
- Export is UTF-8 with BOM, CRLF rows, file name `<slug>-emails-YYYYMMDD.csv`. `format=json`
  gives the same data as JSON (`{version, company, groups, emails}`) and imports back.

### Flows

A **flow** is a named, ordered sequence of a client's emails ("Free" = F1 → F4 → F3 …; series
can be mixed) shown as a vertical timeline on `flows.php?client=<slug>[&flow=<flow-slug>]`,
with the timing between steps on the connector (a per-step override, else the email's first
trigger line). Clients only view flows and never see Draft / Needs-changes steps; Joust edits.

- **Migration**: `migrate.php` steps 23–24 create `email_flows` and `email_flow_steps`
  (idempotent, nothing existing is altered). Until they exist the Flows button, chips and
  page stay hidden ("Flows are not set up yet").
- **First flows**: `flows.php` → **Suggest flows from series** creates one flow per code
  series present (F Free, N Essentials, P Pro, G Signature, L Lead, R Renewal, S System, … in the
  series order), each with that series' emails ordered by their number; a series whose flow
  already exists is skipped. "New flow" on `flows.php` starts an empty one.
- **Edit mode** (`flows.php` → Edit, or `&edit=1`): drag handles / up-down buttons reorder
  steps, "Add email" / the "+" on a connector insert from a picker of the client's emails,
  "×" removes a step (the email is kept), tapping the timing pill edits the override; the
  "…" menu renames, reorders or deletes flows. Every change posts to `flow-status.php`
  (admin only, same-site, scoped to the posted client) and lands in the activity feed and digest.
- **Export / import**: `emails-io.php?client=<slug>&format=json` now carries a `flows` list
  (name, slug, description, steps by email code with 0-based positions and timing overrides)
  and imports it back (upsert by slug; unknown codes are reported, not created).
  `format=flows-csv` downloads `<slug>-flows-YYYY-MM-DD.csv`, one row per step
  (`Flow, Position, ID, Title, Timing, Trigger, Subject Line, Preview Text, Status, URL`, Position 1-based).
- Deleting an email removes it from every flow; an email's detail sheet lists the flows it is in.

### Assigning emails and pages

Admin only (the client seat never gets the markup, and `assign.php` answers it with a JSON 403).

- **⋯ menu** on every email / page row and in the detail sheet: **Move to client…**, and for emails
  **Add to flow…** and **Set audiences…**. **Select** in the list header turns on multi-select; the
  bulk bar (above the tab bar on phones) runs the same three actions on the selection.
- **Move to client** moves the rows and their files: every file is copied into the new client's
  folder (`media/pages/<client>/<slug>/`, `media/emails/<client>/`), each copy is verified (size +
  SHA-1), the rows change in one transaction, and only then are the old files deleted; any failure
  removes the copies and changes nothing. A code / slug the new client already uses gets a `-2`
  suffix (reported in the toast). Emails keep their audiences (by name, created when missing) and
  leave the old client's flows; comments and history follow the item; a "moved" row is logged.
- **Add to flow**: pick a flow (or name a new one) and a position (end by default, first, or after
  any step). **Set audiences**: tick / clear, a dash = mixed in a selection (left as it is).
- **+ New → New email / New page** opens a sheet in place: client, title, then the HTML as a file,
  pasted, or a link (or nothing yet). It is saved as a Draft and its detail opens. Pasted / uploaded
  email HTML is stored as `media/emails/<client>/<code>-<id>.html` (shared media `.htaccess`, every
  directive guarded, plus a guarded `script-src 'none'` CSP); page HTML becomes the page's
  `index.html`. "Full form" (and the menu item's link without JavaScript) is the old form.
- `assign.php`: `GET ?action=options&client=&kind=email|page[&ids=]` and `POST action=move | add_to_flow |
  set_audiences | create_email | create_page` — contract in the file header. Tests:
  `tests/smoke/09-assign.php`, `tests/e2e/06-assign.js`.

## Pages

A per-client module for static HTML landing pages (and other one-off pages) that Joust
builds per client and the client reviews inside the portal. It is the Emails module's twin:
the same statuses (**Draft** admin only · **To Review** · **Approved** · **Needs changes**
with a note · **Live**, which wins for display), the same client verbs (approve, request
changes with a note of at least 3 characters, comment), the same admin verbs (send for
review, reset, mark / unmark live — only an approved page can go live, delete), the same
Home cards ("N pages ready for your review"; "M pages need changes" + the latest client
notes on the admin's Needs-changes card), activity feed lines, digest labels and Pages tab
badge (pending, not live). Clients only ever receive To Review / Approved / Live rows — the
filter is in SQL and re-checked on deep links, partials and the endpoint.

- **Migration**: `migrate.php` steps 27–28 create `pages` and `page_files` and seed the
  `pages` row in `modules` (28b). Idempotent; until it has run there is no Pages tab, no
  "+ New → New page", `pages.php` says "not set up yet" and the endpoints answer 404 / 409 / 503.
- **Enabling the tab for a client**: the Pages toggle on the client's card in Manage → Clients
  (one `company_modules` row; the only place the portal switches modules).
  The tab also appears automatically once the client has at least one page row.
- **Two sources per page**: *Upload* — the HTML and its assets live in
  `media/pages/<client-slug>/<page-slug>/` (a sibling of `media/tires/` and
  `media/library/`, outside the app folder, never touched by deploys) and the portal frames
  `/media/pages/<client>/<slug>/<entry>`; *URL* — an external `http(s)://` address framed
  like an email's rendered link (hosts that refuse framing still get "Open in new tab").
- **Uploading** (Pages → a page → Edit, or right after "Create page"; `page-upload.php`,
  admin + same-site only, one file per request, ≤ 10 MB in one request — bigger assets and
  videos go in pieces, see *Large uploads*): `html htm css js json png jpg
  jpeg gif webp svg ico woff woff2 ttf mp4 webm` only. Anything server-side is refused
  anywhere in the dotted name (`.php .phtml .phar .cgi .pl .py .sh .shtml .shtm .stm .inc
  .asp .jsp .cfm .hta .htaccess` — so `x.php.html` and `x.shtml.html` are refused too),
  dotfiles and bad names are refused, an optional subfolder is `[a-z0-9_-]` segments at most
  4 deep, images must decode and match their extension, SVG must be an `<svg>` document,
  HTML / CSS / JS / JSON must not contain a PHP open tag, videos are sniffed. Uploading a
  file with a name that exists **replaces** it (that is how a page is updated); the first
  HTML file becomes the entry when none is set; "Set as entry" picks another `.html`.
  Renaming a page's slug moves its folder; deleting a page removes the folder (contained —
  a symlinked folder is refused and left alone).
- **Embedded images are extracted** (`.html` / `.htm`, single and chunked uploads, up to 64 MB
  of HTML): every base64 `data:` URI — images, SVG, fonts, CSS, MP4 / WebM, in `src` / `srcset` /
  `poster` / `href`, CSS `url()` in `<style>` and `style=""` — is decoded, validated (images must
  decode and match their type, SVG must be `<svg>` without `<script>` / `on*=`, fonts by magic
  bytes, videos sniffed) and written to `assets/<sha1-12>.<ext>` next to the HTML (identical
  blobs share one file); the reference becomes the relative path and the files join
  `page_files`. Invalid blobs stay inline and are counted as skipped; nothing else in the
  markup changes and the original single-file upload is not kept (you have the source). The
  uploader row says "Extracted 14 images · 5.4 MB → 180 KB". Why: cPanel's ModSecurity
  inspects `text/html` responses and rejects bodies over `SecResponseBodyLimit` (512 KB by
  default) with a **500** — images and video are not inspected. For pages already uploaded,
  **Extract embedded images** sits on the sheet's Server check line whenever an HTML file is
  over ~400 KB (`page-upload.php` `action=extract_inline`);
  the sheet's preview is switched off (Open in new tab stays) while the entry is that large.
- **Self-unpacking "standalone HTML" exports are unpacked** (`pages-lib.php` `pageUnpackBundle()`,
  same upload paths and the same *Extract embedded images* button): an export like Kenda's
  `bear-claw.html` is a thumbnail + an "Unpacking..." loader script, with every asset base64
  (JS / CSS / fonts gzipped) inside `<script type="__bundler/manifest">` and the real page as a
  JSON string in `<script type="__bundler/template">` — no `data:` URI at all, so the extraction
  above used to find nothing and the file stayed tens of MB (preview off, a 500 on the host). The
  server now does the loader's work once: each asset → `assets/<sha1-12>.<ext>`, the uuids → those
  paths, `integrity` / `crossorigin` dropped, `window.__resources` injected, nested page bundles
  unpacked too; the stored HTML is the page itself ("Unpacked the self-unpacking page into 42
  files · 31 MB → 60 KB"). Anything of an unknown type or failing validation stays inline as a
  base64 `data:` URI (the page still works); a bundle that cannot be read is kept as uploaded.
  Limits (`PAGE_UNPACK_*` constants in `pages-lib.php`, shared with the `data:` extraction): one
  file ≤ 64 MB once inflated (over → left out, "1 file over 64 MB left out"), ≤ 400 MB and ≤ 2,000
  files per unpack, and ≥ 1 GB of disk left free (skipped when the host disables
  `disk_free_space`). Over a limit nothing is written (anything already written by that unpack is
  deleted), the HTML is kept as uploaded and the row says "Page too large to unpack — kept
  original". A real export is far below them (Bear Claw: 9 files, 12 MB).
  Audio (`mp3` / `m4a` / `ogg` / `wav`) can be uploaded as page assets too.
- **Troubleshooting a 500 on an uploaded page**: cPanel → **Metrics → Errors** shows Apache's
  reason. `ModSecurity: Output filter: Response body too large` → the HTML is over the host's
  limit: click *Extract embedded images*, reduce the file, or turn ModSecurity off for the
  domain (cPanel → **Security → ModSecurity**, per domain). `.htaccess` / permission lines →
  *Repair server rules*; more in `media-hardening/README.md`.
- **`media/` hardening** (`media-lib.php`, shared with Renders): every upload writes
  `media/pages/.htaccess` when missing and rewrites it when it carries an older marker of ours
  (`# joust-portal-media vN`): `Options -Indexes` first and alone, then — every line inside an
  `<IfModule>` guard so a cPanel host with PHP-FPM / LSAPI never answers 500 for the folder —
  PHP engine off, PHP / CGI handlers and types removed, the server-side-include filter removed
  (`.shtml .shtm .stm` and never `.html`), `.php* .cgi .pl .py .shtml .inc .htaccess` denied
  outright, `nosniff`. A file without our marker is never touched. The portal no longer writes
  `media/.htaccess` at the parent level and deletes one that carries our marker. Stored files
  are `chmod 0644`, created folders `0755`, whatever the umask (Apache reads them as another
  user on shared hosting). Manage → Tools → **Pages: repair server rules** (`page-upload.php`
  `action=repair_media`) rewrites the rules and fixes permissions under `media/pages/<client>/`;
  the admin sheet shows a **Server check** line (file / folder bits, rules version) with a
  *Repair* button when something is off. Details: `media-hardening/README.md`.
- **Preview**: `<iframe sandbox="allow-scripts allow-same-origin allow-forms allow-popups">`
  with a Phone / Desktop toggle. `allow-same-origin` is deliberate — only the admin can
  upload, the files are Joust's own work and PHP is off under `media/` — but it means an
  uploaded page runs with the portal's origin. If clients ever get to upload, drop that one
  token in `partials/components/page-detail.php`.

| URL | What it does |
|-----|--------------|
| `pages.php?client=<slug>[&status=pending\|approved\|live\|denied\|draft\|all][&q=…][&page=<id>]` | List + detail sheet. Default segment is To Review; `page=<id>` deep-links one page. `denied` / `draft` are admin only. |
| `page-status.php` (POST) | Approve / deny (note required) / comment / `action=submit` / `toggle_live&to=0\|1` / `delete_page`. Mirrors `email-status.php`. |
| `page-upload.php` (POST, admin) | `page_id`, `client`, `action=upload` (`file`, optional `subfolder`, `batch`) / `delete_file` / `set_entry` (`name`) / `extract_inline` (embedded `data:` assets of every HTML file → `assets/`) / `repair_media`. |
| `add-page.php?client=<slug>[&edit=<id>]` | Admin create / edit form (title, slug, source, URL, entry file, description, status, live, notes) + the file uploader and delete on edit. |
| `manage.php?client=<slug>&section=tools` | Admin: Pages "repair server rules" (and the email tools). (`studio.php?tab=pages` redirects to `pages.php`.) |

## Tire render series

Each tire ("collection" in Assets) can carry any number of **series** — folders of generated
real-life renders (images and MP4/WebM/MOV videos, typically ~200 per series) that the client
reviews with the same approve / deny-with-note flow as the reference images. Approved renders
join Approved assets and the composer like any tire image.

- **Folder layout** (a sibling of `portal/`, next to the library): `media/tires/<tire-slug>/<series-folder>/<file>`.
  The tire slug is the tire name lower-cased with runs of non-alphanumerics turned into `-`
  ("Klever R/T" → `klever-r-t`; two tires with the same slug: the older keeps it, the newer gets
  `-<id>`); the tire's **Manage series** sheet (Assets → the tire → ⋯ → Manage series) shows the
  exact folder (with a Copy button). Any subfolder becomes a series named after it (`series-1` → "Series 1");
  dot-folders, dotfiles, symlinks, non-media files and the `.mp4` twin of a `.mov` are ignored.
- **Two ways in**:
  1. **FTP**: create `media/tires/<tire-slug>/<series-folder>/` (create `media/tires/` next to
     `media/library/` the first time), drop the files, then open Assets → Collections — the folder
     is rescanned on every collections view, throttled by folder mtimes + 60 s — or press
     **Rescan folders** in the tire's Manage series sheet (`tire-status.php` `action=rescan`, admin;
     `assets.php?…&rescan=1` does the same, also admin-only). Existing rows are never touched; a
     removed file only stops showing up (its decisions stay).
  2. **Upload in the portal**: the **Upload sheet** (see *Upload sheet* below) — the series
     page's **Upload**, or "+ New → Upload" → Tire series → tire → series or "New series…" (with an
     optional Google Drive link for the new series: `tire-upload.php` `new_series_drive`). One file at a time (`tire-upload.php`, admin, same-site; images
     50 MB, videos up to 4 GB — large files go in pieces, see *Large uploads* below; progress,
     Retry and Cancel per file), stored under the series folder as
     `<original stem>.<ext>` (de-duplicated `-2`, `-3` …; the folder is created with 0755),
     falling back to `uploads/` when `media/tires` is not writable. Every file is sniffed:
     images must decode as the format their extension claims, videos must carry the container
     magic; anything else is 422.
- **Review**: Assets → Collections → the tire shows a series switcher (Reference · Series 1 ·
  …, default = the first series with something to review) over a paged grid (60 tiles + "Load
  more"; the viewer keeps fetching as it walks). **Approve all remaining** (client or admin)
  approves every pending render of the open series in one request. The admin "…" menu renames /
  deletes the series (optionally deleting the files); in the viewer the admin can **Set as
  reference** (moves the image to the tire's reference set, sort_order 0) and **Delete image…**
  (row + file + thumb). Series renders show under Approved assets grouped per collection with
  series chips.
- **Photos · Videos**: videos are a load on the server, so a series never puts them on the page
  unasked. A series that holds at least one video gets a small **Photos N · Videos N** control under
  its counts line and opens on **Photos**; `&type=photos|videos|all` is applied in SQL
  (`tireMediaTypeSql()`, media type = the file extension) so paging, `partial=1`, the filter chips
  and **Approve all remaining** (posts `type=`; "Approve all 3 remaining videos in Series 2?") all
  follow it. A deep link to a video opens the Videos view. The Videos grid renders play-glyph
  tiles with the file size — no `<video>` element, never a probe of the file; the viewer streams
  the one video on screen (`preload="metadata"`) and unloads it the moment you navigate away, and
  its "…" menu offers a direct **Download** link. The switcher chips show a subtle "3▶" for series
  with videos. In Approved assets, **Photos / Videos** chips filter client-side and videos start
  collapsed behind **Show N videos** so no posters are fetched for them by default.
- **Comments** (every Assets image — library and tire, any status, both seats): the viewer has a
  "Comments (N)" panel under Approve / Deny with the image's thread (deny notes and replies, client
  vs Joust bubbles) and a composer (Enter sends on desktop). The thread is fetched per image
  (`assets.php?…&partial=comments&kind=tire|library&id=<id>` → `{count, html}`); posting is
  `action=comment {id, comment}` to `tire-status.php` / `library-status.php` (1–2000 characters,
  tenant-checked, same-site). Tiles with comments carry a count bubble (one grouped query per
  page); the admin's Home "Latest notes" merges client comments on assets from the last 7 days
  with the post / email notes, each linking to the viewer.
- **Thumbnails**: every render gets the portal-wide image previews (see *Image previews* below):
  made in the browser at upload, or on first view through `preview.php` (FTP drops). Page renders and
  folder scans never build previews. Older `<series>/.thumbs/<stem>.jpg` (640 px) thumbs keep working
  until the preview replaces them.
- **Migration**: `migrate.php` steps 25–26 create `tire_series` and add `tire_images.series_id`
  (one idempotent `ALTER TABLE tire_images ADD COLUMN series_id INT UNSIGNED NULL` — the only
  change to an existing table). Until they exist everything behaves as before ("Render series
  are not set up yet").
- **Endpoints**: `tire-status.php` gains `approve_series` (client or admin; optional
  `type=photos|videos` limits it to that media type), `delete_image`,
  `set_reference`, `series_create` / `series_rename` / `series_delete` / `series_reorder`,
  `rescan` (admin, same-site, scoped to the posted client). Reference images (the ≤6 on the tire form)
  are the rows without a series; the 6-image cap counts only those.
- **`media/` hardening**: the first upload or rescan writes `media/tires/.htaccess` (the
  `media-lib.php` text shared with Pages — `Options -Indexes`, then PHP engine off, script
  handlers removed and script-ish names refused, every directive `<IfModule>`-guarded) so
  nothing dropped by FTP or upload can ever execute; an older file of ours is rewritten, a
  foreign one never touched, and an old `media/.htaccess` of ours is removed. Uploads and
  thumbs are `chmod 0644` / folders `0755`. A tire's Manage series sheet → **Repair server rules**
  (`tire-upload.php` `action=repair_media`) rewrites the rules and fixes permissions under
  `media/tires/`. The text and the by-hand steps are in `media-hardening/`.

## Image previews

Every image the portal shows gets two derived copies next to its original — the original is never
changed:

| size | long edge | used for |
|---|---|---|
| `sm` | 480 px | grid tiles, lists, cards, strips |
| `lg` | 1600 px | viewer, post detail, carousels |

They live in a `.thumbs/` folder beside the original: `<dir>/.thumbs/<stem>.sm.webp` /
`<stem>.lg.webp` (`<stem>.sm.jpg` / `<stem>.lg.jpg` when the server's GD cannot encode WebP), plus `<stem>.dims.json`
(the original's size, for `width` / `height` attributes). WebP quality 78, JPEG 80; aspect ratio
kept; never upscaled (an original already smaller than the size is used as-is — except that an original of
1600 px or less that weighs over 500 KB still gets an `lg`, re-encoded at its own size); EXIF rotation
applied; transparency kept in WebP (flattened onto white in JPEG); animated GIFs use the first
frame. SVGs and videos get no previews. Code: `preview-lib.php`.

- **Made in the browser at upload**: the Upload sheet, New post's Upload pane and Replace make the `sm` / `lg`
  WebP themselves (`static/js/chunk-upload.js` `App.imagePreview`: `createImageBitmap` with EXIF orientation,
  canvas → WebP q 0.78) while the original uploads, and send them in one small follow-up request
  (`action=previews` on `upload-chunk.php` / `tire-upload.php`, with the one-time `preview_key` of that upload —
  tied to the admin session, the client and that one file). The server checks each file strictly (WebP magic +
  `getimagesize`, long edge 480 / 1600 ± 2 px, aspect within 2 % of the original, ≤ 300 KB / 1.5 MB) and writes it
  under the name it would have chosen itself — so it decodes nothing (each reply says so in `X-Preview-Gd: 0`).
  Anything refused, or a browser without a WebP encoder, falls back to the server making them. The same small
  `sm` is the thumbnail on the upload screens (never the multi-MB original), and the New post tray / carousel get
  the preview URLs of the parked file; the previews follow the file when the post is saved.
- **On first view**: anything not made yet — FTP / Drive drops into `media/library/` or `media/tires/` — is made
  by **`preview.php`**: the page links `preview.php?f=<signed path>&s=sm|lg&v=<mtime>`, which makes BOTH sizes in
  one decode and 302s (cached for a year) to the static `.thumbs/` URL — the very URL the next page prints, so each
  preview is downloaded once. At most **2 previews are made at a time** on the whole host (`flock` slots in
  `uploads/.locks/`; env `PREVIEW_SLOTS`); when both are busy `preview.php` answers at once with a tiny
  placeholder (`no-store`, `Server-Timing: pv-pending`) and the page retries that tile with backoff
  (`static/js/app.js` `App.previewRetry`). If a preview cannot be made (too large for the PHP memory limit even at
  512 MB, damaged file, no GD) the tile gets a neutral placeholder (logged, remembered in `<stem>.fail.json` until
  the original changes) — the multi-MB original is never sent into a tile. Every request releases the admin
  session before decoding, so other tabs are never queued behind a preview.
- **Backfill**: Manage → **Tools** → *Image previews* → **Build previews** (optionally *All
  clients*) walks every tire image (FTP drops included), library file on disk (FTP / Drive drops included) and post
  image, several per ~15-second step inside the same 2-at-a-time cap (`preview-job.php`), and reports how many
  were made, are left, already up to date, failed or missing, and the bytes of the small previews against the
  originals. Safe to run any time; it only makes what is missing or stale.
- **Signed URLs**: `preview.php` only accepts paths the portal signed (HMAC-SHA256). Set a
  `'preview_secret' => '<32+ random characters>'` key in `config.php` to use your own key;
  without it the key is derived from the database credentials. Changing it only changes the lazy
  URLs (existing previews are static files).
- **Caching**: the portal's `.htaccess` text (marker `# joust-portal-media v3`, written to
  `media/tires/`, `media/pages/`, `media/library/` and `uploads/`) adds guarded `mod_expires` / `mod_headers`
  rules — 7 days for originals — and every `.thumbs/` folder gets its own `.htaccess` with a
  1-year `immutable` rule (preview URLs carry `?v=<mtime of the original>`, so a replaced image
  gets a new URL). Every directive except `Options -Indexes` sits inside `<IfModule>`. Older v1 / v2 files of
  ours are upgraded on the next upload, scan, backfill or Repair (Assets → Manage series → **Repair server
  rules** also writes `media/library/.htaccess`); files without the marker are never touched. `uploads/` holds
  only media and data files (nothing there needs PHP), so it gets the same "static files only" rules.
- **Deleting**: removing an image, post, tire, series or page removes its previews too. Deleting a
  `.thumbs/` folder by hand is harmless — the previews come back on the next view.

## Exporting approved assets

Manage → **Export** (admin, scoped to the chosen client) builds one zip of everything the client
has approved, categorised by tire, and hands it over as a single download:

```
<Client Name>/
  manifest.csv          id, kind, tire, series, filename, media_type, bytes, status, approved_at,
  manifest.json         comments_count, drive_url, source_path (+ path in the JSON)
  <Tire Name>/
    Reference/<file>    the tire's reference images
    <Series Name>/<file>
  Library/<file>        approved library images (only for the "All approved" scope)
```

- **Options**: scope *All approved* · *One tire* · *One series*; include Photos (on), Videos (off —
  the size they would add is shown next to the box), Reference images (on), Library approved images
  (on, own folder). Only `approved` rows are ever included. The estimate line ("N files · X GB")
  is computed server-side (one `filesize()` per file) and refreshes as the options change.
  Folder and file names are filesystem-safe versions of the tire / series / display name
  ("Klever R/T" → `Klever R-T`); duplicates within a folder get `-2`, `-3`, …; the original
  extension is kept. `approved_at` is the latest `approved` activity row for the image, else its
  `updated_at`. The Assets series "…" menu has **Export approved…**, which opens the tab with that
  tire preselected.
- **How it builds** (`export.php`, admin + same-site; helpers in `export-lib.php`): *Build export*
  posts `action=start`, which lists the files into `uploads/.exports/<job>.json` (job = 32 hex,
  sidecar carries the company, options and the validated source paths; the folder is dot-prefixed
  with a deny-all `.htaccess`, so nothing in it is web-reachable), then the page calls `action=step`
  repeatedly. Each step appends about 64 MB / 15 s worth of bytes to `uploads/.exports/<job>.zip`
  and records where it got to — a file larger than the budget continues across steps — so no
  request runs long on shared hosting. The zip is written by the portal itself (entries *stored*,
  no compression, so no CPU is spent on media; zip64 records when a file or the archive passes
  4 GB; UTF-8 names), because `ZipArchive` rewrites the whole archive on every `close()`. The last
  step adds `manifest.csv` / `manifest.json` and the central directory. Every source path is
  re-validated through `tireImagePath()` / the library containment helper at step time; a file that
  disappeared mid-build is listed in the manifest as `missing`.
- **Download**: `action=download&job=…` (GET, only a finished job of the same client) streams the
  zip in 1 MB pieces with `Accept-Ranges` / a single `Range` honoured, so a dropped multi-GB
  download resumes. The file is named `<client>[-tire[-series]]-approved-assets-YYYY-MM-DD.zip`.
  **Recent exports** lists the last 24 hours' jobs (Continue an unfinished one, Download, Delete);
  jobs and zips older than 24 h are removed on the next `start`. A single export is capped at
  **20 GB** — split by tire above that. **Manifest CSV only** (`action=manifest`) downloads the
  file list without building a zip; on a 32-bit PHP build the tab offers only that.
- Staging shares `media/` with production, so an export built there contains the real files.

## Redo queue (admin)

"Mark it to be done again, then export everything that needs work at once" — `redo.php`, `redo-lib.php`,
`migrate.php` step 52.

- **What it is**: a flag on tire images (series renders and reference images) and library images —
  `redo_at` (in the queue since), `redo_note` (Joust's "what to fix"), `redo_by` (who marked it; empty = the client
  asked for changes), `redo_exported_at`. It is **not** a new status: the client's To Review / Approved / Needs
  changes, every badge and every count stay as they are. The client sees a queued image as **"Being reworked"**
  (tile + viewer) and never sees the note.
- **In**: the client's **Needs changes** queues the image automatically (any seat's deny does; no note, nothing extra
  logged). Joust marks anything else from the viewer's ⋯ **Mark for redo…** or the Assets select bar
  (**Mark for redo**, any status) with an optional note — stored in `redo_note` *and* as an internal comment on the
  image (Joust only, like every internal note). The first run of step 52 queues what is already in Needs changes.
- **Out**: a replacement file — the viewer's ⋯ **Replace image…** (tire *and* library images now; a library image is
  replaced in place, same name, new extension if it changed), a row's **Replace…** on the Redo page, or **Replace from
  folder** — takes it off the queue and sends it back to **To Review** (a `reset_pending` row by Joust → the client's
  "Ready for your review" email / Slack, as for any resend). **Remove from redo** (viewer ⋯ or the Redo page) just
  takes it off. Replacing an image that is *not* queued keeps its status, as before.
- **The Redo page** (`/portal/redo?client=<slug>`, the **Redo N** chip on Assets / Tires, the **Redo queue** row on
  Home): every queued image for the client or **All clients**, grouped by client → tire → series (Reference, Library),
  with the thumbnail, status, age, who marked it, the client's latest feedback and the note.
- **Export redo pack**: one zip, the same stepwise job as Manage → Export (`export-lib.php`, 64 MB / 15 s steps,
  20 GB cap, resumable download):
  ```
  <Client>/<Tire>/<Series | Reference>/<original file>   + <file stem>.txt  (place, status, when / by whom it was
  <Client>/Library/<original file>                        + <file stem>.txt   marked, the link, the note, every comment)
  redo-index.csv                                         client, tire, series, file, path, status, feedback, redo_note,
                                                         link, marked_at, marked_by, kind, id
  ```
  The files keep their **original** names. Options: this client or every client, and **Only new since last export**
  (what has not been in a pack since it was queued). A finished pack stamps `redo_exported_at` on its files and
  `meta.redo_export_last[_<client id>]`.
- **Replace from folder**: pick the fixed folder (or files); each image / video replaces the queued image with the
  same file name. When two queued images share a name (`render_06.jpg` in Series 1 and Series 2) the folder path
  decides — drop the redo pack's own `Client/Tire/Series/` folders back and it just works. A report sheet lists what
  matched. One request per file (bounded by `upload_max_filesize`; use the row's Replace… for a very large video).

## Move Library images to a tire (admin)

Assets → Library: the viewer's ⋯ **Move to tire…** or the select bar's **Move to tire…** opens a sheet — the tire,
then a series or **New series…** — and `library-move.php` moves the files from `media/library/<slug>/` into
`media/tires/<tire>/<series>/`: copy to a hidden temp name, verify (size + SHA-1), then one transaction (a
`tire_images` row with the same status and redo flag, every comment / decision / Slack thread / seen marker of the
image re-pointed to it, the library row removed, a "moved to <Tire> · <Series>" activity row), the final names, and
only then the originals are deleted and their previews copied over. A name already in the series gets `-2`, `-3` …;
a `.mov`'s transcoded `.mp4` twin moves with it. Admin only (403 for anyone else, and for an image or tire of another
client). The toast links to the series.

**Staging shares `media/` with production**: Replace, Replace from folder and Move to tire on staging change the real
files production uses. Try them on throwaway images.

## Trash (admin)

"Some of these I'm not going to do — it goes in the Trash, but it still lives somewhere" — `trash.php`,
`trash-lib.php`, `migrate.php` step 54.

- **What it is**: three columns on posts, emails, pages, tire_images and library_images — `trashed_at`, `trashed_by`
  (the admin user), `trash_note` (the optional reason, Joust only) + `ix_trashed`. It is **not** a status: the
  item keeps its status, files, previews, comments and Slack thread. Until step 54 runs the portal works as before
  (the columns are probed) and the Move to Trash actions answer 409.
- **In** (admin only, any status): **Move to Trash…** in the post / email / page sheet's ⋯ menu, the media viewer's ⋯,
  the Assets select bar (several at once) and a Redo page row's **Trash…**. An internal "moved to Trash" activity row;
  pending Slack / email outbox rows and open client-email batch rows for it are skipped ("item trashed"); the Slack
  parent message flips to a "Trashed" pill (`chat.update`, no new ping).
- **Disregarded everywhere**: every client view (lists, Sent back, Home cards and feed, badges, counts; a deep link
  shows a neutral "This item is no longer available"; the client's endpoints answer 404), Joust's lists and counts
  (segments, tab badges, Home, the Inbox, the Redo queue, Needs changes), escalation, client email batches (Ready for
  review, Joust replied, Live, reminders), the Morning summary and the weekly report, exports (approved assets, the
  selection, the redo pack) and the post pickers. Joust's own deep link says "This … is in the Trash" with a link.
  Replies to it (Slack thread, inbound email) are ignored / go to Unmatched.
- **The Trash page** (`/portal/trash?client=<slug>`, Manage → Tools, the **Trash (N)** link on Home / Assets / Posts):
  this client or **All clients**, grouped by type, with the thumbnail, title, previous status, the client's last
  note, who trashed it and when, and the reason. **Restore** (one, or Select all → Restore selected) puts it back
  exactly where it was — no client email, no escalation restart, an internal "restored from Trash" row.
  **Delete forever** (row ⋯, type `DELETE`) removes the row and its files (a post's uploads not shared with another
  post, a render and its `.mp4` twin, a library file) — the activity log keeps its history. Nothing is ever purged
  automatically.
- **Staging shares `media/` with production**, so on staging (`portalEnvironment()`) Delete forever removes the row
  but never unlinks a file under `media/` (tire renders, the Library) — the toast says the file stays; a Library file
  left that way shows up again as a new Library image on staging's next folder sync. Move to Trash / Restore never
  touch files anywhere.

## New post pop-up (admin)

One sheet builds and edits every post: `static/js/newpost.js` (`App.newPost`) + `static/css/newpost.css`,
server `post-compose.php`, booted on every admin page by `partials/layout-bottom.php`
(`partials/components/new-post.php`). Nothing of it reaches the client seat.

- **Open it from**: "+ New → New post" on every admin page (`App.newMenu` calls `App.newPost.open`),
  "New post" on Home, Assets → Select → "Create post with N" (approved items), the media viewer's ⋯ →
  "Use in post", the Posts detail ⋯ → "Edit post…" (edit mode), or any URL with `?newpost=1`
  (`=upload` opens the Upload pane, `=edit&post=<id>` edits, `&newpost_assets=tire:1,library:4`
  preselects). Retired routes redirect here: `studio.php?tab=compose` → `posts.php?newpost=1`,
  `add-post.php` → `posts.php?newpost=1`, `add-post.php?edit=<id>` → `posts.php?post=<id>&newpost=edit`,
  `studio.php?tab=batch|uploads` and `batch.php` → Posts with the Upload sheet open (a draft post per file).
  `add-post.php` keeps its POST handler as the documented `format=json` API (`media[]` above).
- **Layout**: header (client, close) · the slide tray pinned under it (numbered, slide 1 = Cover,
  drag or Alt+←/→ to reorder, Delete / × to remove, a tap opens Move left / right · Make cover ·
  Replace · Remove, "N / 20", an amber badge on slides whose shape differs from the cover because
  Instagram crops to slide 1) · Media pane (Approved grid grouped tire → Reference / series, then
  Library; tire chips multi-select, series chips, Photos / Videos, name search, 60 per page + Load
  more · Upload pane: chunked, each file joins the tray) · Details pane (caption with a 2,200 counter,
  hashtags + client defaults, date, type Auto / Post / Story / Reel, reference name, live preview) ·
  sticky footer (Save draft · Send for review; edit: Save changes / Save & resubmit). Phone: full
  screen with a Media → Details switch. Esc, focus trap, and an unsaved-changes guard.
- **`post-compose.php`** (admin + same-site, JSON; tenant = `?client=`): `init`, `clients`,
  `picker` (`tires`, `library`, `series=<tire>:<ref|id>`, `media`, `q`, `offset`, `limit` ≤ 60,
  `refs`), `load&id=`, `create` / `update` with `slides[]` in carousel order (`tire:<id>`,
  `library:<id>`, `upload:<token>`, and on update `image:<post_images.id>`) + caption, hashtags,
  scheduled_date, post_type ('' = auto: one video → Reel), name, `intent=draft|review|keep`.
  Approved assets are copied into `uploads/` (previews reused), uploads claimed; update rewrites
  `post_images.sort_order` in one transaction, deletes removed rows and unlinks a file only when no
  other row still points at it, and logs `edited_media`. 403 for the client seat, another tenant's
  post / asset / upload, or an unapproved asset; 422 for 21+ slides or a review without caption /
  slide / date; 409 for a draft before migrate.php step 35.
- **Carousel (both seats)**: `renderPostMedia()` + `static/js/carousel.js` (`App.carousel`):
  scroll-snap swipe, dots, "2 / 7", arrows on hover-capable pointers, ←/→ on the focused track,
  lg previews, only the visible slide's video plays. With 2+ slides the comment composer offers a
  "Slide" picker; the comment is stored as `[Slide 3] …` (no schema change) and the thread shows a
  slide chip (thumb + "Slide 3") that jumps the carousel there.

## Upload sheet (admin)

One uploader for every destination: `static/js/upload-sheet.js` (`App.uploadSheet`) + `static/css/upload.css`,
server `upload-sheet.php` (`clients`, `init`: tires + series + reference slots, limits, URLs), booted on every
admin page by `partials/layout-bottom.php` (`partials/components/upload-sheet.php`). Nothing of it reaches the
client seat.

- **Steps**: 1 Files (drop or pick; images 50 MB, videos 4 GB, up to 50 at a time; picking moves on) →
  2 Destination (radio cards: **Tire series** — tire, then series or "New series…" · **Tire reference** —
  tire, images only, 6 per tire · **Library** · **New post** — one post with the files as slides, or a
  draft post per file; files a destination cannot take are listed with the reason) → 3 Upload (one file at
  a time, progress, Cancel and Retry per file, "Retry all", a "Stop uploading?" guard, Resume after a
  reload). When everything is in the sheet closes with a toast and a link to where the files landed (already
  on that page → it reloads onto the destination's To Review list). **New post** hands the parked files to
  `App.newPost.open({preselect: [{ref: 'upload:<token>', …}]})`, so they arrive as slides.
- **Unscoped pages** ask for the client first.
- **Where each destination's files go:**
  - Tire series: `tire-upload.php`, stored in `media/tires/<tire>/<series>/`, a `pending` row.
  - Reference: `upload-chunk.php` `purpose=feature`, stored as `uploads/feat_*`, `pending`.
  - Library: `upload-chunk.php` `purpose=library`, stored in `media/library/<slug>/`, a `pending` row (the
    status an FTP drop gets). A name already used on disk or by an old row gets `-2`.
  - New post: `upload-chunk.php` `purpose=post` claims, then a Draft from the pop-up; or `purpose=batch`,
    then `batch-process.php`, one Draft per file.
  - Previews are made right after each store (`previewAfterStore`).
- **Open it from**:
  - "+ New → Upload" (`App.newMenu.handle('upload')`).
  - A contextual **Upload**, which arrives with the destination preselected (`uploadSheetAttrs()` →
    `data-upload-open data-upload-dest/-tire/-series/-each`). These are: the series header in Assets, the
    Reference card ("Add reference images" too) and Assets → Library.
  - Home "Upload".
  - Launchers marked `data-upload-drop`, which also take dropped files.
  - Any URL with `?upload=1[&dest=series|reference|library|post][&tire=][&series=<id>|new][&each=1]`
    (`uploadSheetUrl()`; the no-JS fallback of every button).
- **Retired** (redirect or link here): the Studio Uploads / Renders tabs and their launchers,
  `batch.php` and `studio.php?tab=batch|uploads` (→ `posts.php?…&upload=1&dest=post&each=1`), and the
  "Add more images" file input on `add-feature.php` (→ Assets with the sheet on the tire's Reference). The
  New post pop-up keeps its own Upload pane (files straight into the post being edited).
- **Assets → Select (admin, approved items)**: one bottom bar with **Create post with N**, **Download**
  and **Export**. Download is a zip of the selection; Export is its manifest CSV. Both use
  `export.php` `scope=selection&items=tire:<id>,library:<id>,…`, with the same folder layout as Manage →
  Export and approved files only.

## Large uploads (chunked, resumable)

Shared hosting caps one request at `upload_max_filesize` / `post_max_size` (often 64 MB or
less) and at `max_execution_time`, so multi-GB files cannot arrive in one POST. Every upload
surface therefore speaks a small chunk protocol (`chunk-upload-lib.php` on the server,
`static/js/chunk-upload.js` in the browser); a file at or below one piece still goes in a single
request exactly as before. The surfaces and their endpoints:

| Surface | Endpoint | Caps |
| --- | --- | --- |
| New post pop-up → Upload | `upload-chunk.php` `purpose=post` → `upload:<token>` (or `claim:<token>`) slides to `post-compose.php`; `claim:<token>` in `media[]` / `claimed[]` to `add-post.php` for its JSON callers | videos 4 GB, images 50 MB, 20 slides per post (`POST_MAX_MEDIA`) |
| Upload sheet → New post · a draft per file | `upload-chunk.php` `purpose=batch` → `claimed[]` tokens to `batch-process.php` | videos 4 GB, images 50 MB, 50 files per batch |
| Upload sheet → Tire reference | `upload-chunk.php` `purpose=feature` (`feature_id`) | images 50 MB, 6 per item, images only |
| Upload sheet → Library | `upload-chunk.php` `purpose=library` | videos 4 GB, images 50 MB |
| Replace image / video (Posts detail, Assets viewer, `add-feature.php`) | `upload-chunk.php` `purpose=replace` (`replace_kind=post\|tire`, `replace_id`) — `replace-image.php` stays the single-request path | videos 4 GB, images 50 MB |
| Upload sheet → Tire series | `tire-upload.php` | images 50 MB, videos 4 GB |
| Pages → Edit page | `page-upload.php` | HTML 64 MB, CSS / JS / JSON 10 MB, other assets 100 MB, MP4 / WebM 4 GB |
| Manage → Clients logo | `client-admin.php` (single request) | **Logos unchanged: 2 MB**, resized to 512×512 |

- **Protocol** (`action=`, every call admin + same-site, `upload_id` is 32 hex):
  `probe` (GET or POST) → `{chunk_size, max_file_bytes, ini_max, exts}` — `chunk_size` is
  min(8 MB, 80 % of the PHP request cap); `chunk_init {client, …target fields…, name, size,
  type}` (Renders: `tire_id, series_id | new_series, batch`; Pages: `page_id, subfolder`;
  `upload-chunk.php`: `purpose` + `feature_id` / `replace_kind` + `replace_id`) → `{upload_id,
  chunk_size, received: 0}`; `chunk_put {upload_id, index, offset, file}` → `{received}` (409 with
  the server's `received` when `offset` is not where the server is — the client re-syncs; an
  already-received range is a 200 no-op); `chunk_status` → `{received, size}`; `chunk_finish`
  runs the same extension / content checks as a single-request upload (images must decode as the
  format their extension claims, videos must carry the container magic) and finalizes — same
  reply shape as the single path; `chunk_abort` deletes the pieces. `upload-chunk.php` also takes
  `action=upload` (one multipart request with the same fields + `file`) for small files, so
  `App.chunkUpload.upload()` is the one browser call for any size.
- **Claim tokens** (Compose / Uploads / Batch): the file is validated and parked as
  `uploads/tmp_<token>.<ext>` with a sidecar `uploads/.spool/<token>.claim` (purpose, client,
  name, size); the reply is `{token, name, size, type, preview_url, thumb, large}` (preview URLs, never the
  parked original) and the form submits
  `claimed[]`. `add-post.php` / `batch-process.php` check each token (32 hex, sidecar purpose +
  client match, file directly inside `uploads/`, younger than 24 h — a bad one is a 400 in the
  composer and a per-row error in a batch, nothing is saved), rename the file to its final
  `img_` / `vid_` / `batch_` name and insert the row exactly as for a direct upload. Removing a
  row before submitting posts `action=claim_discard`; anything unclaimed is swept after 24 h.
  Publish / Create posts wait until every file is in.
- **Spool**: `<root>/.spool/<upload_id>.part` + `.json` sidecar (owner client, target, name,
  size, received), 0600, in a dot-folder the folder scans skip, with its own deny-all
  `.htaccess` — `media/tires/.spool/` (Renders), `media/pages/.spool/` (Pages), `uploads/.spool/`
  (`upload-chunk.php`, next to where its files end up). Pieces are appended under an exclusive
  lock; the part file's real size is the truth. Spool files, claim sidecars and parked `tmp_`
  files older than 24 h are removed on the next `probe` / `chunk_init`. Stored files come out
  0644 whatever the umask (`media-lib.php`).
- **Client**: one probe per page, then per file: single request when `size ≤ chunk_size`,
  otherwise init → sequential pieces (progress bar with bytes, %, speed and ETA, "piece n of
  m") → finish. A failed piece is retried up to 3 times (1 s / 2 s / 4 s back-off, asking the
  server where it is first). Cancel aborts and deletes the spool. Every in-flight upload is
  noted in `localStorage`, so after a reload the Upload sheet (step 1) offers **Resume N unfinished uploads**: pick the same files again (name + size must
  match), the client asks `chunk_status` and continues from `received`; Discard aborts them on
  the server. Local videos are never decoded for a thumbnail or the live preview (a poster-less
  tile with the name and size instead).
- **Playback**: Apache serves `media/` statically with `Accept-Ranges: bytes`, so the viewer's
  `<video preload="metadata">` and seeking only fetch the ranges the browser needs. Grid tiles
  never load a video: they show the cached poster or a play glyph, and the poster probe is
  skipped entirely for files over 256 MB (`data-video-bytes`). For instant playback of big MP4s
  export them with the `moov` atom at the front ("fast start" / "web optimized").
- **Bigger single requests (optional)**: there is deliberately no `.user.ini` in the repo
  (deploys are file-synced; a bad value could take the host down). If you want single-request
  uploads above the host default, set these in cPanel → *MultiPHP INI Editor* (or a hand-made
  `.user.ini` in the app folder): `upload_max_filesize = 256M`, `post_max_size = 260M`,
  `max_execution_time = 300`, `max_input_time = 300`, `memory_limit = 256M`. The probe picks
  the bigger piece size up automatically; nothing else needs changing.

## Clients and logos

- **Manage → Clients** (admin, `manage.php?section=clients` — the default Manage section; scoped to a
  client it opens that client's card, `&edit=0` shows the list) lists every company and is the one place
  that creates or edits one: name, slug (auto from the name, `[a-z0-9-]{2,40}`, unique, not a reserved
  portal word — the portal address is `/portal/<slug>/`), contacts and signed-in devices (see *Client sign-in*), feature label (the Tires tab's name), logo upload / replace / remove,
  **Settings** (default hashtags pre-filled on new posts; AI Builder product type + industry) and the
  Tires / Emails / Pages module toggles — the only module toggles in the portal. Everything posts to
  `client-admin.php` (admin + same-site only; `action=settings` for the Settings form). Clients are
  never deleted from the portal.
- **Logo upload**: an image by content (PNG / JPG / GIF / WebP, ≤ 2 MB), resized to fit
  512×512 and written to `uploads/logo_<slug>.png` (JPEG stays `.jpg`); `companies.logo_url`
  is set to that app-relative path. Renaming a slug renames the file with it and moves the
  client's `media/pages/<slug>/` folder (uploaded Pages) along; if that move fails the save
  still goes through and the message says which folder to move by hand.
- **Logo resolution** (`brandLogoUrl()` in `helpers.php`): the stored `logo_url` when its
  file exists (an `uploads/...` value is re-rooted under the current folder, so a row that
  still says `/socialmedia/uploads/x.png` keeps working after the rename) → the bundled
  `static/brand/<slug>.png` when there is one → the initials avatar. So a client created
  with slug `cometic` or `hmf` shows its mark before any upload. Details and how to replace a
  mark: `static/brand/README.md`.
- **Joust mark**: `static/brand/joust.png` is the favicon / touch icon (`appIconTags()`), the
  sign-in card, the admin chooser header and the avatar of the Joust actor in comment threads
  and the activity feed; clients keep their own logo / initials as the other actor.
- If a client's logo went missing after the folder rename, check that
  `portal/uploads/<file>` exists on the server (uploads are never deployed), or simply upload
  it again in Manage → Clients.

## Drive storage view

An admin-only page (`drive.php`, Manage → Drive) that shows how full the agency Google Drive is, which client folder
holds what, what has gone stale, and which files could be offboarded. The portal never talks to
Google: a Google Apps Script in the Drive owner's account (`docs/drive-collector/`, metadata-only
scope) measures the Drive every night and POSTs a snapshot to `drive-ingest.php` in parts; the page
reads only from the `drive_*` tables (`migrate.php` steps 30–34; helpers in `drive-lib.php`).

- **`config.php` keys**: `'drive_ingest_secret' => '<random, 24+ chars>'` — the bearer the script sends
  (`Authorization: Bearer …`, or `X-Drive-Secret` when the host strips Authorization); without it
  `drive-ingest.php` answers 503. Optional `'drive_clients_root_folder_id' => '<folder id>'`
  documents which folder holds the client folders (the script has its own copy in its properties).
- **Install**: follow `docs/drive-collector/README.md` (add the secret, run `migrate.php`, paste
  `Code.gs` + `appsscript.json`, set the script properties, run `verify`, `setupTrigger`, `runNightly`).
- **Health**: `curl -H "Authorization: Bearer <secret>" https://joustmedia.com/portal/drive-ingest.php?health=1`.
  The live host strips `.php` and answers that with a 301 to `…/portal/drive-ingest?health=1`; use
  the extensionless address directly (no `-L` needed then) and set the script's `PORTAL_INGEST_URL`
  to `https://joustmedia.com/portal/drive-ingest` — the script refuses redirects on purpose and
  reports the `Location` it was given.
  Without a secret the reply is a `401` JSON, with the wrong one too; `503` means `config.php` has no
  `drive_ingest_secret` yet. Apache strips `Authorization` for CGI / FastCGI PHP on many shared hosts —
  if the bearer form keeps answering 401, send `-H "X-Drive-Secret: <secret>"` instead (the collector
  always sends both). Anything unexpected answers `500 {"ok":false,"error":"server error"}` (never the
  host's blank error page) and writes the cause to the portal's `error_log`; append `&debug=1` to the
  health URL, with a valid secret, to get `detail` (class + message) and `at` (file:line) in the reply.
- **Parts protocol** (`drive-ingest.php`, bearer only — no session, no CSRF token; JSON in, JSON out):
  `POST ?part=begin` (quota from `Drive.About`) → `?part=files` (≤ 2,000 rows per request, every owned
  non-trashed file that uses quota) → `?part=folders` (≤ 5,000) → `?part=clients` → `?part=tree` (≤ 4 MB)
  → `?part=quickwins` → `?part=finish` (the server scores candidates, finds duplicates / old versions,
  computes the burn rate from history and answers `alerts_due`) → `?part=alerted`. `?part=state` parks
  a long run's folder map so it can resume past Apps Script's 6-minute limit. Every part is idempotent
  (body SHA-256, `X-Drive-Part-Hash`); errors are 400 (validation, with the row index) / 401 / 404 /
  405 / 409 (state) / 413 / 503 (not configured or tables missing).
- **Request sizes**: the script posts files 1,000 per request (~300 KB), folders 2,000 per request and
  the tree as one JSON of at most 4 MB; the endpoint caps bodies at 8 MB (413). Keep the host's
  `post_max_size` at 8M or above (the recommended cPanel values above are far higher).
- **What the numbers mean**: the capacity bar is Google's own quota (`Drive files` = usage in Drive
  *minus the trash*, `Trash`, `Gmail & Photos`, `Free`; they sum to the limit). The client tiles plus
  "(unfiled)" sum to that same "Drive files" figure — it is the total of every owned, non-trashed file
  the collector listed. Offboard candidates are files ≥ 100 MB nobody has modified or opened in 180 days,
  ranked by size × idle days (capped at 730). Nothing on the page writes to Drive.
- **Before trusting the UI**: after the first run open https://one.google.com/storage in the Drive
  owner's account and compare its "Drive" / "Trash" / total figures with the capacity strip. A gap over
  1 % between the client tiles and Google's Drive figure shows as a footnote on the page (`quota_note`);
  the usual cause is files owned by someone else in a client folder (they count against *their* quota).
- **Retention**: snapshot rows (the usage history) are kept forever; folder / file / quick-win detail
  for the newest 7 complete snapshots; per snapshot the offboard candidates + the 1,000 largest files
  + the 50 largest per client. Threshold emails (80 / 90 / 95 % used, under 14 days to full) are sent by
  the script once per crossing (`drive_alerts`). Each completed snapshot adds one activity-feed row
  ("Drive snapshot — 71% used, 12 candidates", admin feed only) that never triggers the daily digest.

## Agent team intake (machine endpoint)

Lance's AI agent team (Python, on his Mac) writes social posts — caption, hashtags, 1–20 images, a planned date — and
hands each finished one to the portal as a **Draft** through `agent-intake.php`. A draft is Joust-only (see *Posts: drafts
and carousels*): the client never sees it, nothing is announced (no client email, no Slack message, no escalation). Lance
reviews it in Posts → Draft and sends it with the usual **Send for review**; the team reads the status back to learn what
the client decided. Nothing is ever published to a social network from here.

- **`config.php` key**: `'agent_intake_secret' => '<random, 24+ chars>'` (`php -r 'echo bin2hex(random_bytes(24));'`) —
  the bearer the team sends: `Authorization: Bearer <secret>`, or `X-Agent-Secret: <secret>` when the host strips
  Authorization (send both). Compared in constant time before anything else loads. Without it every call answers
  `503 {"ok":false,"error":"not configured"}`; a missing or wrong secret is a `401`.
- **Address**: `https://joustmedia.com/portal/agent-intake` — the extensionless form. The live host 301s `….php` to it,
  and a redirected POST loses its body, so the team's client must use this URL (the staging copy:
  `…/portal-staging/agent-intake`). The router and the Clean links block never capture it (a machine endpoint like
  `drive-ingest`; `agent-intake/` is a 404, and it can never be a client slug).
- **Health**: `curl -H "Authorization: Bearer <secret>" "https://joustmedia.com/portal/agent-intake?health=1"` →
  `{ok, configured, migrated, chunk_bytes, max_media, max_bytes:{image, video}, mimes}`.
- **Calls** (no session and no CSRF token — the secret is the only gate; every cookie is dropped before the portal code
  loads; JSON in and out, `{ok:true, …}` / `{ok:false, error}`):

  | Call | Body | Reply |
  |---|---|---|
  | `GET ?clients=1` | — | `{clients:[{slug, name}]}` — every company (the slug of `?client=kenda`) |
  | `POST ?part=media_begin` | `{client, filename, mime, bytes, sha256}` | `{upload_id, chunk_bytes}` |
  | `POST ?part=media_chunk&upload_id=<id>&offset=<n>` | the raw piece (`Content-Type: application/octet-stream`, ≤ `chunk_bytes`) | `{received}` |
  | `POST ?part=media_finish` | `{upload_id}` | `{media_token, bytes, mime, type}` |
  | `POST ?part=post` | `{client, caption, hashtags, scheduled_date, post_type?, media_tokens:[…], source_ref, note?}` | `{post_id, status:'draft', admin_url}` |
  | `GET ?part=status&client=<slug>&ids=1,2` (or `&source_refs=a,b`, or both) | — | `{posts:[{id, source_ref, status, scheduled_date, posted, trashed, updated_at, last_client_note}]}` |

  - **Media**: `image/png`, `image/jpeg`, `image/webp` (≤ 50 MB) and `video/mp4` (≤ 4 GB) — the composer's caps
    (`upload-lib.php`). Sent in pieces because shared hosting caps one request: `chunk_bytes` = min(4 MiB, 80 % of the
    PHP request cap); a smaller piece is fine. `offset` must equal the bytes received so far — anything else (a repeated
    piece, a gap) is `409 {received}`, so the client resumes from `received`. `media_finish` checks the size, the
    sha256 and the real type (the image must decode as the format its mime names, an MP4 must carry its container
    magic); a mismatch is a `400` and the upload is discarded (begin again). A retried finish gets the same token. The
    image's sm / lg previews are made right then and follow the file into the post.
  - **Post**: one Draft for that client — `media_tokens` (1–20, `<token>` or `claim:<token>`) become the carousel in that
    order; `hashtags` is a string or a list (`#` added); `scheduled_date` is `YYYY-MM-DD` (10:00 that day — an
    optional `HH:MM` is kept) or `null` (tomorrow 10:00, what the portal gives any draft without a date); `post_type`
    post / story / reel or `null` = auto (one video → reel). Activity: an internal "Agent team delivered a draft" row
    (`drafted`, Joust only) and, with a `note`, an internal comment (Joust-only, never on the client's side, not posted
    to Slack). `admin_url` opens the post sheet (`portal_url` when set). A token belongs to the client it was uploaded
    for; a used, expired or foreign one is a `400` and nothing is saved.
  - **Idempotent on (client, `source_ref`)** (≤ 190 characters, compared byte for byte): a repeat — even with spent
    tokens or other content — answers `{ok:true, duplicate:true, post_id, status, admin_url}` and changes nothing.
  - **Status**: `status` is the raw `posts.status` (`draft` · `pending` = To Review · `approved` · `denied` = Needs
    changes), `posted` = Mark scheduled, `trashed` = in Joust's Trash, `updated_at` ISO 8601, `last_client_note` = the
    client's latest comment / Needs-changes note (`[Slide N] …` as stored; never an internal note, never a deleted
    comment). Ids / refs of another client, or unknown ones, are simply left out (≤ 200 per call).
- **Codes**: 400 validation · 401 · 404 unknown client / upload · 405 · 409 offset / incomplete upload · 413 JSON over
  1 MB, a piece over `chunk_bytes` or past the announced size, a file over its cap · 503 not configured / not migrated ·
  500 `{"ok":false,"error":"server error"}` for anything unexpected (logged to the portal's `error_log`; `&debug=1`
  with a valid secret adds `detail` + `at`).
- **Where files go**: pieces in `uploads/.spool/<upload_id>.part` + `.json` (0600, deny-all `.htaccess`); a finished
  file is parked as `uploads/tmp_<token>.<ext>` with its claim sidecar `uploads/.spool/<token>.claim` (purpose
  `agent` — never mixed with the composer's); the post claims it as `uploads/img_…` / `vid_…` like any composer
  upload. Unfinished uploads and unclaimed files are swept after 24 h (the shared spool rule, see *Large uploads*).
- **Migration**: `migrate.php` step 55 adds `posts.source_ref` (`VARCHAR(190)` utf8mb4_bin, NULL for every portal-made
  post) + `UNIQUE KEY ux_posts_source_ref (company_id, source_ref)`. Idempotent; until it has run (and step 35, drafts)
  the endpoint answers `503 "not migrated"` except for health and the client list.
- **Tests**: `tests/smoke/28-agent-intake.php`; the test stack's secret is in `tests/env.sh`.

## Not deployed

`config.php` (live DB credentials), `uploads/`, `.htaccess` files, `error_log`, this README,
`redirect-old-folder/`, `media-hardening/`, `docs/` (the Drive collector source) and `tests/` (the local
test harness) are excluded from
both workflows and must be managed on the server. `media/` lives outside the app folder, so deploys
never touch it.
