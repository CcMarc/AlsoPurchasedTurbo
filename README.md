# Also Purchased Turbo for Zen Cart

![AlsoPurchasedTurbo](https://socialify.git.ci/CcMarc/AlsoPurchasedTurbo/image?custom_description=Fast+%22also+purchased%22+recommendations+for+Zen+Cart+from+a+precomputed+pair+table&description=1&font=Inter&forks=1&issues=1&language=1&name=1&owner=0&pattern=Signal&pulls=1&stargazers=1&theme=Auto)

[![PHP](https://badgen.net/badge/php/8.0%2B/777BB4)](https://www.php.net/)
[![Zen Cart](https://badgen.net/badge/zen%20cart/2.1.0%2B/F6851F)](https://www.zen-cart.com/)
[![License](https://badgen.net/badge/license/GPL-2.0/blue)](https://www.zen-cart.com/license/2_0.txt)
[![Last Commit](https://badgen.net/github/last-commit/CcMarc/AlsoPurchasedTurbo/main)](https://github.com/CcMarc/AlsoPurchasedTurbo/commits/main)
[![Release](https://badgen.net/github/release/CcMarc/AlsoPurchasedTurbo)](https://www.zen-cart.com/plugins/also-purchased-turbo-vb2443)

Replaces Zen Cart's stock **"Customers who bought this product also
purchased"** engine with a precomputed product-pair table, eliminating the
expensive `orders_products` self-join that runs on every product page view.
On large stores that query is routinely the most expensive statement in the
slow-query log; with APT the read becomes an indexed primary-key lookup that
takes a fraction of a millisecond at any store size.

As a side benefit, recommendations improve: instead of a random window over a
date-sorted list, APT ranks by **purchase affinity** — the products most
often actually bought together — with Recency and Random modes available.

**No core file changes.** Your store's existing also-purchased presentation
is preserved; only the data engine underneath is replaced. A template that
brings its own module, such as ZCA Bootstrap, is connected with one click.
Installs via Plugin Manager (encapsulated plugin).

## Benchmarks

Measured with MariaDB `ANALYZE`, warm cache, on the store's most expensive
(most-purchased) products.

**Small store** — ~13,000 `orders_products` rows (author's store):

| Engine | Query time | Row work |
| ------ | ---------- | -------- |
| Stock self-join | 96.4 ms | ~13,000 joined rows, temp table + filesort, ~30,000 index lookups |
| **APT pair table** | **0.37 ms** | 750 indexed rows (8 InnoDB pages) + 12 PK lookups |

**~260x faster.**

**Large store** — 167,000 orders / 2.7 million `orders_products` rows
(community testing by **balihr** — thanks!):

| Test | Engine | Query time | Query cost | Rows examined |
| ---- | ------ | ---------- | ---------- | ------------- |
| Random product | Stock | 0.268 s | 1,313,034 | 2,562,922 |
| Random product | **APT** | **0.014 s** | **171** | **234** |
| Most popular product (46k purchases) | Stock | 0.785 s | 1,314,237 | 2,562,922 |
| Most popular product | APT v1.0.0 (unpruned) | 0.191 s | 5,149 | 17,278 |
| Most popular product | **APT v1.1.0+ (pruned)** | **0.030 s** | **36.59** | **50**¹ |

Roughly **8,000x more efficient** on the random-product case — a ~99.6% drop
in query cost — with no temporary tables and no filesort. Storage on the
same store: **40M rows / 4.5 GB** unpruned → **2.3M rows / 78 MB** after
pruning and optimizing.

¹ Exactly the configured pair limit — the read examines nothing beyond the
kept set.

## Admin

Everything lives on two admin pages:

- **Configuration > Also Purchased Turbo** — enable switch, ranking mode,
  stock-query fallback, debug log, pair-prune limit
- **Tools > Also Purchased Turbo** — engine status, where each template gets
  its data, seeding, pruning, maintenance, and the shared display settings

![Tools > Also Purchased Turbo](images/tools.png)

## How it works

1. **A pair table.** `products_also_purchased` stores
   `(products_id, also_products_id, times_purchased, last_purchased)` with a
   composite primary key. It is the only new schema. A configurable pruning
   limit (default 50 pairs per product) keeps only each product's strongest
   pairs — the storefront only ever displays a handful, so pruning shrinks
   the table dramatically with no visible change. Pruning runs automatically
   after seeding and on demand; set the limit to 0 to keep everything.

2. **A checkout observer.** APT hooks
   `NOTIFY_ORDER_DURING_CREATE_ADDED_PRODUCT_LINE_ITEM`, which Zen Cart's
   order class fires for every line item it saves, so each order placed in the
   storefront keeps the table current, with the normal checkout and with
   One-Page Checkout. Each line item is paired (in both directions) with the
   items already written for the same order via tiny primary-key upserts; a
   5-item order adds roughly 20 sub-millisecond upserts in total. A problem
   with the pair table never stops an order: it is logged, and the order goes
   through.

3. **A module shim.** Zen Cart's own override mechanism
   (`zen_get_module_directory()`) checks
   `includes/modules/<your_template>/also_purchased_products.php` before the
   stock module. The installer places a 9-line shim there that routes to the
   plugin's engine when the plugin is installed and enabled, and falls back
   to the stock module automatically if the plugin is ever disabled or
   removed. Most wrapper templates load their data through this path, which
   is why their presentation keeps working untouched. A template with a
   module file of its own is left completely alone until you connect it —
   see "Templates" below.

4. **The engine.** Reads the pair table with one indexed query, joins
   `products` to enforce `products_status = 1` at read time, honors the
   standard display settings, and populates the same `$list_box_contents` /
   `$zc_show_also_purchased` output contract as the stock module.

## Installation

1. Copy the `zc_plugins/AlsoPurchasedTurbo/` directory into your store's
   `zc_plugins/` directory.
2. Admin > Modules > Plugin Manager > **Also Purchased Turbo** > Install.
3. Go to **Tools > Also Purchased Turbo**. If your template is shown as
   **NOT CONNECTED** (ZCA Bootstrap and its clones, for example), click
   **"Connect"**.
4. Click **"Seed / resume from order history"**. Seeding loads your existing
   orders in chunks and continues automatically until complete (then prunes
   automatically); it is safe to leave mid-run and resume later. Orders
   placed meanwhile are included, and every order is counted once. Until
   seeding is complete, product pages keep using the stock query, so the box
   shows what it showed before.

> [!NOTE]
> Placing the shim requires `includes/modules/<your_template>/` to be
> writable by the web-server user. If it isn't, the install still succeeds —
> the Tools page shows the template as MISSING with the exact path to fix,
> and "Repair template shims" completes the job afterward.

### Upgrading

Upload the new release's version folder alongside the old one inside
`zc_plugins/AlsoPurchasedTurbo/`, then use Plugin Manager's **Upgrade**
button. Upgrades are idempotent: schema and settings are brought current,
admin-edited values are never touched, and a complete pair table is kept.

From v1.3.1 or earlier with seeding unfinished: it can start over. The
upgrade says so, and a click on **"Seed / resume from order history"** loads
the orders again.

From v1.3.1 or earlier with seeding complete: click **"Truncate and rebuild
from scratch"** once if orders came in while you were seeding, or if you
clicked Seed twice. Those versions could count such orders twice or leave
some out.

From v1.2.1 or earlier on ZCA Bootstrap or a clone of it: open the Tools page
afterwards and click **"Connect"**. Earlier versions had no effect there.

## Settings

| Setting | Default | Purpose |
| ------- | ------- | ------- |
| `APT_ENABLED` | `true` | Master switch; `false` = stock behavior exactly |
| `APT_RANKING` | `Affinity` | `Affinity` (most bought together), `Recency` (closest to stock), or `Random` |
| `APT_FALLBACK_STOCK` | `true` | Use the stock query until seeding is complete, and for products with no pair data |
| `APT_DEBUG_LOG` | `false` | JSON diagnostics to `logs/also_purchased_turbo_debug.log` |
| `APT_MAX_PAIRS_PER_PRODUCT` | `50` | Pairs kept per product by the prune tool; `0` = unlimited |

Display counts and column layout continue to honor the stock Zen Cart
settings (`MIN_DISPLAY_ALSO_PURCHASED`, `MAX_DISPLAY_ALSO_PURCHASED`,
columns) — editable in their usual configuration groups or on the Tools page.

## Templates

The Tools page shows where each template in use gets its data:

| State | Meaning |
| ----- | ------- |
| OK | The template uses the standard module, now supplied by this plugin |
| NOT CONNECTED | The template has its own module with the stock query. Click **"Connect"** |
| CONNECTED | The template's own module reads the pair table |
| CUSTOMIZED | The template's own module has a query of its own. Connect it by hand or take it over |
| INTEGRATED | The file carries the `APT-DATA-CONSUMER` marker and reads the pair table itself |
| MISSING | The module file is not there, for example after a template switch. Click **"Repair template shims"** |

### Connect

[ZCA Bootstrap](https://github.com/lat9/ZCA-Bootstrap-Template), its clones
and many long-customized stores bring their own also-purchased module, with
their own product cards. The plugin never changes such a file by itself.
**"Connect"** changes one word in it: `$db->` becomes
`($GLOBALS['alsoPurchasedTurbo'] ?? $db)->` in the line that asks for the
products.

```php
$also_purchased_products = ($GLOBALS['alsoPurchasedTurbo'] ?? $db)->ExecuteRandomMulti(sprintf(SQL_ALSO_PURCHASED, ...
```

The box keeps its look and gets its list from the pair table, strongest pairs
first. While the plugin is disabled, or after it is removed, the same line
runs the stock query. Uninstall changes the word back.

- A template update brings the original file back. Click **"Connect"** again.
- ZCA Bootstrap (3.8.1) shows as many products as **Minimum products required
  to show the box** says, with or without this plugin.

### Connect by hand

If the file is not writable, or its query is not the stock one, make the same
change yourself. Your own query stays in place as the fallback:

```php
$also_purchased_products = ($GLOBALS['alsoPurchasedTurbo'] ?? $db)->Execute($your_query, $your_limit);
```

The plugin answers with `products_id`, `products_image` and `date_purchased`,
like the stock query. `MoveNext()` and `MoveNextRandom()` both walk the list
in ranking order.

Files that were integrated with the longer code block of earlier versions,
marked `APT-DATA-CONSUMER`, keep working and are left alone. They read the
pair table themselves, so while seeding is under way they show what is loaded
so far.

### Back up & take over

For a module in the standard place, **"Back up & take over"** replaces it with
the stock-style rendering instead. Your file is kept as
`also_purchased_products.pre-APT.php.bak` and put back on uninstall.

## Compatibility

| Zen Cart | Status |
| -------- | ------ |
| 2.2.2 and 2.2.3 | ✅ Tested |
| 2.2.0 and 2.2.1 | 📋 Should work |
| 2.1.0 and 2.1.1 | ✅ Tested |
| 2.0.x and earlier | ❌ Not supported (the installer says so and stops) |

Tested with the `responsive_classic` and ZCA Bootstrap 3.8.1 templates.

- ✅ = tested &nbsp; 📋 = should work, report your results &nbsp; ❌ = not supported

## Uninstall

Plugin Manager > Uninstall removes the configuration group and keys, both
admin pages, the pair table, the debug log and every APT shim (restoring any
backed-up customized module), and changes connected templates back. If the
web-server user may not delete or change one of these files, a message names
it. After another install, one click on **"Seed / resume from order history"**
builds the pair table again.

## FAQ

**Does it change how the box looks?** No. Presentation is untouched; only
the data source changes. With the default Affinity ranking, the *selection*
of products will typically improve.

**How do I know APT is serving the box?** The Tools page shows each template
as OK, CONNECTED or INTEGRATED when APT supplies the data. For proof, enable
the debug log and view a product page: each render logs one JSON line with
`"source":"pair_table"` (or `stock_fallback`, `none`, `disabled`).

**How big does the pair table get?** Unpruned, it stores every co-purchase
pair in your order history — on a very large store with big baskets that can
reach millions of rows. With the default prune limit of 50 pairs per product
the table stays bounded at (products × 50) rows worst case, and the
per-product read shrinks accordingly. Pruned pairs that recur in future
orders simply re-enter through the checkout observer. Pruning survivors
follow your configured ranking, so what the storefront displays never
changes.

**What about orders created outside checkout?** Orders placed in the
storefront are captured live. Orders that an admin page creates, that are
written with raw SQL, or that are placed while the plugin is switched off are
not. Run **Truncate and rebuild** occasionally if you have such orders, or
don't worry about it: recommendation drift of a few orders is invisible to
shoppers.

**I switched templates and the Tools page shows the shim as MISSING.** Click
**Repair template shims**. Until then that template simply uses stock
behavior — degraded, never broken.

**I pruned but the table file is still huge on disk.** That's InnoDB, not
the plugin: deleted rows' space stays inside the tablespace as internal free
space rather than being returned to the OS. Use **Optimize table (reclaim
disk space)** on the Tools page (or run `OPTIMIZE TABLE
products_also_purchased;` yourself) — it rebuilds the table with only live
rows and the file shrinks to match.

**Deleted products?** They can never display (the read query joins the live
products table), but their pair rows linger; **Purge pairs for deleted
products** reclaims them.

## Links

- [Download from the Zen Cart Plugin Library](https://www.zen-cart.com/plugins/also-purchased-turbo-vb2443)
- [Questions: the Zen Cart support thread](https://www.zen-cart.com/threads/207228)
- [Bug reports: GitHub issues](https://github.com/CcMarc/AlsoPurchasedTurbo/issues)
- [Changelog](https://github.com/CcMarc/AlsoPurchasedTurbo/blob/main/CHANGELOG.md)

## Credits

- **balihr** — the original optimization idea on the Zen Cart forums, and
  the large-store benchmarks above
- The **Zen Cart** team — the encapsulated-plugin framework this builds on

## License

GNU General Public License v2.0, see [LICENSE](LICENSE).
