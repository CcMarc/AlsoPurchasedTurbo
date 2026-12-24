<?php
/**
 * Module: AlsoPurchasedTurbo
 *
 * @requires    Zen Cart 2.1.0 or later, PHP 8.0+ recommended
 * @author      Marcopolo
 * @copyright   2026
 * @license     GNU General Public License (GPL) - https://www.zen-cart.com/license/2_0.txt
 * @version     1.3.1
 * @updated     12-24-2026
 * @github      https://github.com/CcMarc/AlsoPurchasedTurbo
 */
// Three responsibilities:
//
// 1. Define APT_MODULE_PATH, the absolute path to this plugin version's
//    also-purchased engine module. The template-directory shim requires this
//    file when the constant is defined; when it isn't (plugin disabled or
//    removed), the shim falls back to the stock module. Because the path is
//    derived from __DIR__, it always points at the *installed* plugin version
//    with no version string baked into the shim.
//
// 2. Maintain the products_also_purchased pair table incrementally. We hook
//    NOTIFY_ORDER_DURING_CREATE_ADDED_PRODUCT_LINE_ITEM -- fired by the order
//    class for every inserted line item -- rather than a checkout_process
//    notifier, so every storefront code path that creates an order keeps the
//    table current. Each event pairs the newly inserted product, in both
//    directions, with the line items already written for the same order:
//    stateless incremental pairing, no "order complete" event required.
//    Orders created on an admin page are not seen here.
//
// 3. Supply the list to the also-purchased module. A module asks this object
//    in place of $db: ($GLOBALS['alsoPurchasedTurbo'] ?? $db)->ExecuteRandomMulti(...)
//    The object exists only while the plugin is installed and enabled, so the
//    same line runs the module's own query without it.
//
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

class AlsoPurchasedTurbo extends base
{
    protected bool $enabled = false;

    public function __construct()
    {
        if (!defined('APT_MODULE_PATH')) {
            // __DIR__ = .../vX.Y.Z/catalog/includes/classes/observers
            define('APT_MODULE_PATH', dirname(__DIR__, 2) . '/modules/also_purchased_products.php');
        }

        if (defined('APT_ENABLED') && APT_ENABLED === 'true' && defined('TABLE_PRODUCTS_ALSO_PURCHASED')) {
            $this->enabled = true;
            $this->attach($this, [
                'NOTIFY_ORDER_DURING_CREATE_ADDED_PRODUCT_LINE_ITEM',
            ]);
        }
    }

    /**
     * Generic dispatcher (works on every ZC observer implementation).
     *
     * $p1 is array_merge(['orders_products_id' => id, 'i' => i], $sql_data_array)
     * per includes/classes/order.php; $p2 is the orders_products_id.
     */
    public function update(&$class, $eventID, $p1 = [], &$p2 = null, &$p3 = null, &$p4 = null, &$p5 = null)
    {
        if ($eventID === 'NOTIFY_ORDER_DURING_CREATE_ADDED_PRODUCT_LINE_ITEM') {
            $this->recordLineItemPairs(is_array($p1) ? $p1 : []);
        }
    }

    /**
     * Take the place of $db->ExecuteRandomMulti() and $db->Execute() in an
     * also-purchased module: same arguments, same kind of result, filled from
     * the pair table. The given query runs when the plugin is switched off. With
     * the stock fallback on, it also runs until the order history is loaded and
     * for a product without pairs.
     */
    public function ExecuteRandomMulti(string $sql, $limit = 0): \queryFactoryResult
    {
        global $db;
        return $this->alsoPurchased((int)$limit, static fn() => $db->ExecuteRandomMulti($sql, $limit));
    }

    public function Execute(string $sql, $limit = null): \queryFactoryResult
    {
        global $db;
        return $this->alsoPurchased((int)($limit ?: MAX_DISPLAY_ALSO_PURCHASED), static fn() => $db->Execute($sql, $limit));
    }

    protected function alsoPurchased(int $limit, callable $stock_query): \queryFactoryResult
    {
        $started = microtime(true);
        $products_id = (int)($_GET['products_id'] ?? 0);
        $fallback = defined('APT_FALLBACK_STOCK') && APT_FALLBACK_STOCK === 'true';
        $complete = defined('APT_SEED_PROGRESS') && APT_SEED_PROGRESS === 'done';
        $result = null;
        if ($this->enabled && ($complete || !$fallback)) {
            $result = $this->safely(fn() => $this->getPairs($products_id, $limit));
        }
        if ($result === null || ($result->EOF && $fallback)) {
            $source = $this->enabled ? 'stock_fallback' : 'disabled';
            $result = $stock_query();
        } else {
            $source = $result->EOF ? 'none' : 'pair_table';
        }

        self::debugLog([
            'event' => 'render',
            'products_id' => $products_id,
            'source' => $source,
            'ranking' => defined('APT_RANKING') ? APT_RANKING : null,
            'rows' => $result->RecordCount(),
            'ms' => round((microtime(true) - $started) * 1000, 3),
        ]);
        return $result;
    }

    /**
     * The pairs of a product in ranking order. The join to products enforces
     * the status at read time, so disabled and deleted products never show.
     */
    protected function getPairs(int $products_id, int $limit): \queryFactoryResult
    {
        global $db;

        switch (defined('APT_RANKING') ? APT_RANKING : 'Affinity') {
            case 'Recency':
                $order_by = 'ap.last_purchased DESC, ap.times_purchased DESC, ap.also_products_id';
                break;
            case 'Random':
                $order_by = 'RAND()';
                break;
            default:
                $order_by = 'ap.times_purchased DESC, ap.last_purchased DESC, ap.also_products_id';
                break;
        }

        // Modules compare the number of rows with the display minimum, so read
        // at least that many.
        $rows = $limit > 0 ? max($limit, (int)MIN_DISPLAY_ALSO_PURCHASED) : 0;
        $result = $db->ExecuteRandomMulti(
            'SELECT p.products_id, p.products_image, ap.last_purchased AS date_purchased
               FROM ' . TABLE_PRODUCTS_ALSO_PURCHASED . ' ap
                    INNER JOIN ' . TABLE_PRODUCTS . ' p
                        ON p.products_id = ap.also_products_id
                       AND p.products_status = 1
              WHERE ap.products_id = ' . $products_id . '
              ORDER BY ' . $order_by . '
              LIMIT ' . $rows,
            $rows
        );
        if (!$result->EOF) {
            // MoveNextRandom() and MoveNext() now both walk in ranking order
            $result->limit = min($limit, count($result->result));
            $result->result_random = array_keys($result->result);
            $result->cursor = -1;
            $result->MoveNextRandom();
        }
        return $result;
    }

    /**
     * Diagnostic logger.
     * Writes one JSON line per event to logs/also_purchased_turbo_debug.log
     * when APT_DEBUG_LOG is 'true'; a no-op otherwise.
     */
    public static function debugLog(array $entry): void
    {
        if (!defined('APT_DEBUG_LOG') || APT_DEBUG_LOG !== 'true') {
            return;
        }
        $logDir = defined('DIR_FS_LOGS') ? DIR_FS_LOGS : (DIR_FS_CATALOG . 'logs');
        @file_put_contents(
            $logDir . '/also_purchased_turbo_debug.log',
            json_encode(['ts' => date('c')] + $entry) . "\n",
            FILE_APPEND
        );
    }

    protected function recordLineItemPairs(array $params): void
    {
        global $db;

        if ($this->enabled === false) {
            return;
        }

        $orders_id = (int)($params['orders_id'] ?? 0);
        $orders_products_id = (int)($params['orders_products_id'] ?? 0);
        // order::create stores zen_get_prid() output, but re-derive defensively.
        $products_id = (int)zen_get_prid((string)($params['products_id'] ?? 0));

        if ($orders_id <= 0 || $products_id <= 0 || $orders_products_id <= 0) {
            return;
        }

        if ($this->isLeftToSeeding($orders_id)) {
            self::debugLog(['event' => 'observer_left_to_seeding', 'orders_id' => $orders_id, 'products_id' => $products_id]);
            return;
        }

        // -----
        // If this same product already appears as another line item of this
        // order (same product, different attributes), its pairings were
        // recorded when the first line item arrived; recording again would
        // double-count the pair for a single order.
        //
        $dup = $db->Execute(
            'SELECT 1 FROM ' . TABLE_ORDERS_PRODUCTS . '
              WHERE orders_id = ' . $orders_id . '
                AND products_id = ' . $products_id . '
                AND orders_products_id <> ' . $orders_products_id . '
              LIMIT 1'
        );
        if (!$dup->EOF) {
            self::debugLog(['event' => 'observer_skip_duplicate_product', 'orders_id' => $orders_id, 'products_id' => $products_id]);
            return;
        }

        // -----
        // Pair the new product with every distinct product already inserted
        // for this order, in both directions. Tiny primary-key upserts; a
        // k-item order performs this k times for a total of k*(k-1) upserts.
        //
        $this->safely(static fn() => $db->Execute(
            'INSERT INTO ' . TABLE_PRODUCTS_ALSO_PURCHASED . '
                (products_id, also_products_id, times_purchased, last_purchased)
             SELECT DISTINCT op.products_id, ' . $products_id . ', 1, NOW()
               FROM ' . TABLE_ORDERS_PRODUCTS . ' op
              WHERE op.orders_id = ' . $orders_id . '
                AND op.products_id <> ' . $products_id . '
                AND op.products_id > 0
                AND op.orders_products_id <> ' . $orders_products_id . '
             ON DUPLICATE KEY UPDATE
                times_purchased = times_purchased + 1,
                last_purchased = NOW()'
        ));

        $this->safely(static fn() => $db->Execute(
            'INSERT INTO ' . TABLE_PRODUCTS_ALSO_PURCHASED . '
                (products_id, also_products_id, times_purchased, last_purchased)
             SELECT DISTINCT ' . $products_id . ', op.products_id, 1, NOW()
               FROM ' . TABLE_ORDERS_PRODUCTS . ' op
              WHERE op.orders_id = ' . $orders_id . '
                AND op.products_id <> ' . $products_id . '
                AND op.products_id > 0
                AND op.orders_products_id <> ' . $orders_products_id . '
             ON DUPLICATE KEY UPDATE
                times_purchased = times_purchased + 1,
                last_purchased = NOW()'
        ));

        self::debugLog(['event' => 'observer_pairs_recorded', 'orders_id' => $orders_id, 'products_id' => $products_id]);
    }

    /**
     * While the order history is being loaded, an order that the seeding has
     * yet to reach is counted there and not here. See AlsoPurchasedTurboSeeding
     * for the two rows that hold its position.
     */
    protected function isLeftToSeeding(int $orders_id): bool
    {
        global $db;

        $seeding = $this->safely(static fn() => $db->ExecuteNoCache(
            'SELECT c.configuration_value, ap.also_products_id, ap.times_purchased
               FROM ' . TABLE_CONFIGURATION . ' c
                    LEFT JOIN ' . TABLE_PRODUCTS_ALSO_PURCHASED . " ap
                        ON ap.products_id = 0
              WHERE c.configuration_key = 'APT_SEED_PROGRESS'"
        ));
        $loaded = 0;
        $last = PHP_INT_MAX;
        foreach ($seeding ?? [] as $row) {
            if ($row['configuration_value'] === 'done') {
                return false;
            }
            if ($row['also_products_id'] !== null) {
                if ((int)$row['also_products_id'] === 0) {
                    $loaded = (int)$row['times_purchased'];
                } else {
                    $last = (int)$row['times_purchased'];
                }
            }
        }
        return $orders_id > $loaded && $orders_id <= $last;
    }

    /**
     * A recommendation must never stop an order or a product page: a deadlock
     * is tried again, and any other error is logged and answered with null.
     */
    protected function safely(callable $query): ?\queryFactoryResult
    {
        global $db;

        $die_on_errors = $db->dieOnErrors;
        $db->dieOnErrors = false;
        for ($try = 1; $try <= 3; $try++) {
            $db->error_number = 0;
            $result = $query();
            if ((int)$db->error_number !== 1213) {
                break;
            }
        }
        $db->dieOnErrors = $die_on_errors;
        if ((int)$db->error_number === 0) {
            return $result;
        }
        trigger_error('Also Purchased Turbo: ' . $db->error_text, E_USER_WARNING);
        $db->error_number = 0;
        return null;
    }
}
