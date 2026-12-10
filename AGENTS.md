# Working on the OpenSheaf WordPress plugin

- The design is `drafts/wordpress.md` in opensheaf/opensheaf.github.io;
  its section 10 holds the decisions. Change the design there first.
- The plugin signs nothing and computes nothing of the format: no
  inventories, signatures, key logs or pages are made in PHP. Everything
  of the format is done by opensheaf-js in the Manager.
- `includes/class-paths.php`, `class-store.php` and `class-handler.php` use
  no WordPress function, so that `tests/run.php` runs without WordPress.
  Keep them so.
- PHP 7.4 or later: no `str_starts_with`, `match`, or other PHP 8 syntax.
- Every path from a request is checked by `Opensheaf_Paths::check`, and
  reaches the disk through `Opensheaf_Store::locate`, which refuses
  symbolic links on the way.
- The handler's security headers are the plugin's; a writer may give only
  `link` and `immutable` for a file.
- Test with `tests/playground.sh` (Node only). Plain British English in
  comments and documents.
