# Also Purchased Turbo — Changelog

File headers (`@version` / `@updated`) record the release that LAST MODIFIED
each file, not the current release — same convention as Zen Cart core.

## v1.3.2 (12-25-2026)

Deploy pattern: **Plugin Manager upgrade**. No new settings. If seeding was
nearly finished, it starts over, and the upgrade says so: click **"Seed /
resume from order history"**. If orders came in while v1.3.1 was seeding or
rebuilding, a few counts can be off by one. **"Truncate and rebuild from
scratch"** puts them right.

- Fixed: an order that came in at the very moment a rebuild began or seeding
  ended could be counted twice, or be left out. Every order is now counted
  once, whenever it comes in.
- Fixed: on MariaDB 11.6 and later, set to READ COMMITTED, an order could miss
  a count and log a warning. The query is now tried again.
- Fixed: a module with the stock line only inside a text was offered
  **"Connect"**. Texts no longer count, like comments since v1.3.1.
- The manifest names the oldest Zen Cart version, for the check that Zen Cart
  3.0.0 adds.
- README: questions go to the support thread, bug reports to GitHub.

## v1.3.1 (12-24-2026)

Deploy pattern: **Plugin Manager upgrade**. No new settings. If seeding was
not finished, it starts over: click **"Seed / resume from order history"**
after the upgrade. If orders came in while you were seeding with an earlier
version, or if you clicked Seed twice, click **"Truncate and rebuild from
scratch"** once.

- Fixed: until the order history was loaded, one new order could shrink the
  also-purchased box to a single product or hide it. With the stock-query
  fallback on, product pages now use the stock query until seeding is
  complete.
- Fixed: seeding that was started twice, or cut off partway, counted orders
  twice. Every order is now counted once, also one that comes in during
  seeding or a rebuild.
- Fixed: an error in the pair table stopped the checkout. Now the order goes
  through, product pages use the stock query, and the error is logged.
- Fixed: an order without a date stopped the seeding for good.
- Fixed: after an upgrade in the middle of seeding, or with a pair table that
  an earlier install had left behind, orders could be missing or counted
  twice. In both cases the pair table now starts over.
- Fixed: a module with the stock line only in a comment was offered
  **"Connect"** and then shown as CONNECTED. Comments no longer count.
- Fixed: a template name posted as an array logged a PHP warning.
- Uninstall also removes the pair table and the debug log. It names every
  file that it could not delete or put back.
- Pruning waits until seeding is complete.
- The values that the plugin manages itself (seed progress, last prune, last
  optimize) can no longer be edited on the settings page.
- README corrected: orders created on an admin page are not counted at
  checkout.

## v1.3.0 (12-24-2026)

Deploy pattern: **Plugin Manager upgrade**. No new settings. On ZCA Bootstrap
or a clone of it, click **"Connect"** on the Tools page afterwards.

- NEW: works on ZCA Bootstrap, its clones and other templates that bring
  their own also-purchased module. A **"Connect"** button on the Tools page
  changes one word in that module, so the box keeps its look and reads the
  pair table. Uninstall changes it back. Until now the plugin had no effect
  on these templates.
- NEW: a customized module is integrated with one word instead of a 30-line
  code block. Files with the `APT-DATA-CONSUMER` marker keep working as they
  are.
- Fixed: the Tools page showed OK for templates that never load the plugin's
  file.
- Fixed: an order placed between the install and the first seeding stopped
  the seeding, so the order history was not loaded.
- Fixed: an order placed while seeding runs was counted twice.
- Security: seeding could be started by a link. It now needs the admin
  security token, like every other action.
- Fixed: uninstall left the plugin's entries in the admin profiles, and an
  empty folder it had created for a template.
- Fixed: on a Zen Cart version before 2.1.0 the installer shows a message
  instead of an error page.
- License file added. The README and the file headers name the same Zen Cart
  versions.

## v1.2.1 (10-06-2026)

Deploy pattern: **Plugin Manager upgrade**. No database or configuration
changes.

- Added direct-access guards to the admin `extra_datafiles` file, the admin
  language file and the installer, and to the storefront auto-loader,
  observer and `extra_datafiles` file. Each now exits when requested
  directly instead of through Zen Cart.

## v1.2.0 (07-26-2026)

Deploy pattern: **Plugin Manager upgrade required** (adds a status-tracking
configuration key).

- NEW: "Optimize table (reclaim disk space)" maintenance action. InnoDB
  keeps deleted rows' space inside the tablespace after pruning; this
  rebuilds the table and shrinks the file on disk, reporting the size and
  space reclaimed. Shows current size and internally reclaimable space in
  the button's help text.
- After a prune that removes 100k+ rows, a message now points at the
  optimize action.
- NEW: "Last optimize" shown in the Tools page status panel — when it ran,
  resulting table size on disk, and space reclaimed.

## v1.1.0 (07-22-2026)

Deploy pattern: **Plugin Manager upgrade required** (adds a configuration
setting). File-swap alone will not seed the new setting.

- NEW: Pair pruning. `APT_MAX_PAIRS_PER_PRODUCT` setting (default 50,
  0 = unlimited) with a chunked, auto-continuing "Prune pair table" tool.
  Keeps only each product's strongest pairs, per the configured ranking.
  On large stores this shrinks the pair table by orders of magnitude and
  reduces the per-product read to the kept set. Motivated by a 167k-order
  production store whose unpruned table reached 40M rows / 4.5 GB.
- NEW: Pruning runs automatically after seeding completes (when a limit
  is set).
- NEW: "Last prune" shown in the Tools page status panel — when it ran and
  the before/after row counts (rows removed, limit used).
- Tools page: prune button with progress, "Max pairs per product" shown in
  the Plugin settings panel.
- Installer: idempotent install/upgrade building blocks (`ensurePairTable`,
  `insertConfigurationKeys`) shared by both paths per Zen Cart
  encapsulated-plugin guidance; `APT_CURRENT_VERSION` constant added.

## v1.0.0 (07-13-2026)

Initial release.

- Precomputed `products_also_purchased` pair table replacing the stock
  `orders_products` self-join on product pages.
- Checkout observer (order-class line-item hook) keeps the table current,
  including admin-created orders.
- Chunked, resumable, auto-continuing historical seeding.
- Affinity / Recency / Random ranking modes.
- Template shim via Zen Cart's module-override mechanism; customized
  modules detected and never overwritten (explicit takeover or
  APT-DATA-CONSUMER integration).
- Admin: Configuration group + Tools page (status, seeding, maintenance,
  shim health, debug log).
