# OpenSheaf for WordPress

A WordPress plugin that hosts an [OpenSheaf](https://opensheaf.org/)
archive on a researcher's own site. The archive is written by the
OpenSheaf Manager, which signs in the browser: the keys never reach the
site, and the plugin signs nothing and computes nothing of the format. It
stores the files it is given, applies them in the order it is given, and
serves them.

The design, and the decisions behind it, are in the working paper
[`drafts/wordpress.md`](https://github.com/opensheaf/opensheaf.github.io/blob/main/drafts/wordpress.md)
of the specification's repository; the work is tracked in
[opensheaf.github.io#82](https://github.com/opensheaf/opensheaf.github.io/issues/82).

**State:** first phase, not released. The plugin serves an archive and
takes operations through its routes; opensheaf-js writes through them
(`WordPressStorage`, chapter 51 of opensheaf-js), and the Manager connects
a site and writes to it (published at manager.opensheaf.org). The
self-check covers the data folder (looked for over HTTP once chosen); the
rest of it is not written yet. Not for multisite networks.

## What it does

- **Keeps the archive outside the web root**, in a data folder the
  administrator chooses (there is no default: on shared hosting, a folder
  next to WordPress's is often inside another site's web root). A data
  folder inside the web root (WordPress's folder, its content folder, the
  document root), one whose archive holds a web root, or one found served
  over HTTP (a file written there is asked for at the addresses where this
  site would serve it, once the folder is chosen) is neither served nor
  written; the data folder also gets a deny-all `.htaccess` and
  `web.config`.
- **Stores files under names that never run.** On the disk, every segment
  of a path has its dots written `~2e` and its tildes `~7e`: a deposit's
  `run.php` is `run~2ephp` and its `.htaccess` is `~2ehtaccess`, which no
  web server runs or obeys, even in a folder it serves by mistake. The
  archive's own names are unchanged; files on the disk with other names
  are not part of it.
- **Serves it** at `https://site/archive/` (the path is a setting) through a
  handler hooked on `do_parse_request`, before WordPress's rewrite rules
  and canonical redirects: the stored bytes, every output buffer discarded,
  a content type from a fixed table (never sniffed), `nosniff`,
  `Access-Control-Allow-Origin: *`, `Content-Security-Policy: sandbox` on
  the storage root and `sandbox allow-scripts` on the presentation files,
  `HEAD`, single `Range` requests, `ETag`, and the `Link` headers the writer
  gives (Signposting). Symbolic links are never followed.
- **Takes operations whole** through the REST routes under
  `/wp-json/opensheaf/v1/`: `archive` (the files with their SHA-256 and a
  revision), `file`, `upload` (pieces of files, staged on the same file
  system), `apply` (an operation: the files to write with their sizes and
  digests, their order, the files to remove, the revision it was computed
  on). Uploads, discards and operations are made under one lock. An
  operation's staged files are first set aside, where no upload reaches
  them, then checked whole before anything moves (each file's size and
  digest, no staged file it does not write); files are moved into place
  with `rename()`, a new folder in one rename; removals come last. A
  journal lets the next request finish an operation that a stopped request
  left half done; a move found made is checked against the operation's
  digests, and an operation that cannot be finished is reported in the
  settings. An operation on an old revision is refused, and the Manager
  carries it out again on the new state; one applied already is answered
  with the revision it made, and a piece sent again is taken as done, so
  that a request whose answer was lost can be sent again. Uploads are
  limited (a piece, by `post_max_size` and `memory_limit`; the pieces of a
  request; the bytes, files and folders of an operation; the length and
  depth of a path; the operations staged, of which the oldest left idle for
  a quarter of an hour makes way; the disk's free space). A listing is
  never of two states, and is in byte order of the paths. ETags are the
  files' digests, and a file is sent from the one it was measured on.
- **Keeps the Manager's password to its routes.** The routes need the
  capability `opensheaf_manage` (administrators, and the role *OpenSheaf
  Manager*). The Manager writes as a user of its own, whose only role is
  *OpenSheaf Manager*, never as anyone else: WordPress's approval page
  refuses the Manager to any other user, and refuses a request answered to
  the Manager's origin without the Manager's `app_id`; a password made for
  the Manager by another user is revoked when made, and refused everywhere
  if one exists. The passwords of the Manager's user are refused everywhere
  else,
  XML-RPC included, except where the Manager finds that password and
  revokes it (that password alone, and by the method WordPress acts on,
  overrides included). The routes answer cross-origin requests from the
  Manager's origin only, and never as JSONP. Deactivating or removing the
  plugin revokes those passwords, which nothing would confine any more.
- **Hands the password to the Manager out of sight of its host.** WordPress
  returns a new application password in the query string of the approval's
  `success_url`, which the browser would send to the Manager's host. The
  Manager's `success_url` is the plugin's public route
  `opensheaf/v1/connect?to=<the Manager's address>`, which redirects (303,
  `no-store`, no referrer) to the Manager with the login and password in
  the fragment, never sent to a server; it redirects only to the Manager's
  origins. The approval page refuses a request from the Manager that does
  not come back through it.
- **Keeps names apart as the file system cannot**: where it folds case or
  Unicode normalisation (macOS, Windows), a name of an operation that the
  disk holds under another name is refused, and a file is served under its
  own name only (`/archive/OCFL/...` is not `/archive/ocfl/...`).
- **Without PHP's intl extension**, which checks names to be in NFC,
  writes only names in ASCII, and says so in the settings.
- **Refuses archive paths of WordPress's own** (`wp-json`, `wp-admin`,
  `feed`, ..., and any first segment with a dot, such as `robots.txt`),
  and an empty one.

- **Not on a multisite network**: activation is refused, as the network's
  users, and their application passwords, are shared by all its sites.

The questions of design found by the audits of 2026-12-11 (the data
folder, multisite, case-folding file systems, administrators' passwords)
were decided in
[opensheaf.github.io#83](https://github.com/opensheaf/opensheaf.github.io/issues/83).

## Settings

Settings, OpenSheaf, or constants in `wp-config.php`, which win:

| Constant | Default | |
|---|---|---|
| `OPENSHEAF_DATA_DIR` | none: nothing is served until one is chosen | outside every web root |
| `OPENSHEAF_PATH` | `archive` | the archive's URL below the site's |
| `OPENSHEAF_MANAGER` | `https://manager.opensheaf.org` | origins, separated by spaces |

On Apache the archive's addresses reach WordPress only with permalinks
other than plain. Some nginx configurations answer requests for static
extensions themselves; there those files of the archive need a rule that
passes them to WordPress.

## Tests

    tests/playground.sh

runs `tests/run.php` (paths, the store, the handler; no WordPress) and
then `tests/integration.mjs` against WordPress in
[WordPress Playground](https://wordpress.github.io/wordpress-playground/),
with the plugin mounted. It needs only Node; PHP and WordPress come from
npm. With `OPENSHEAF_JS` set to a clone of opensheaf-js (after `npm ci`
there), `WordPressStorage` is tested against the plugin too; with
`OPENSHEAF_MANAGER_DIR` also set to a clone of the Manager, an archive made
by opensheaf-js is written to the site and the Manager's connection is
tried against it (WordPress's approval page stood in for by its REST API).
Last, `tests/deactivate.mjs` deactivates the plugin and checks that the
Manager's passwords are revoked and the others kept, and
`tests/multisite.sh` that activation on a network is refused.
`WORKERS` sets Playground's PHP workers (1 by default).

## Licence

GPL-3.0-or-later, as opensheaf-js.
