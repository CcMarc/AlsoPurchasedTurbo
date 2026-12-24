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
// Loads the order history into the pair table, every order once. Used by the
// installer and the Tools page.
//
// While it is under way, rows with products_id 0 in the pair table keep the
// position (in times_purchased): row 0/0 is the last orders_id that is loaded,
// row 0/1 the last one to load. They are in the pair table because the position
// and the counts have to change in one transaction, and the configuration
// table usually has no transactions. The checkout observer reads both rows.
//
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

class AlsoPurchasedTurboSeeding
{
    private const TABLE = DB_PREFIX . 'products_also_purchased';
    private const ORDERS_PER_CHUNK = 200;

    public static function isComplete(): bool
    {
        global $db;
        $progress = $db->Execute(
            'SELECT configuration_value FROM ' . TABLE_CONFIGURATION . "
              WHERE configuration_key = 'APT_SEED_PROGRESS' LIMIT 1"
        );
        return !$progress->EOF && $progress->fields['configuration_value'] === 'done';
    }

    /** False for a table that does not know how far it is, as before v1.3.1. */
    public static function isStarted(): bool
    {
        return isset(self::position()[0]);
    }

    public static function loadedTo(): int
    {
        return self::position()[0] ?? 0;
    }

    public static function lastOrder(): int
    {
        global $db;
        $last = $db->Execute('SELECT MAX(orders_id) AS last_id FROM ' . DB_PREFIX . 'orders');
        return self::position()[1] ?? (int)$last->fields['last_id'];
    }

    /**
     * Empty the pair table and begin with the first order. Returns the new
     * value of APT_SEED_PROGRESS: a store without orders is complete at once.
     */
    public static function startOver(): string
    {
        global $db;
        self::setProgress('pending');
        $db->Execute('TRUNCATE TABLE ' . self::TABLE);
        $db->Execute(
            'INSERT IGNORE INTO ' . self::TABLE . ' (products_id, also_products_id, times_purchased, last_purchased)
             VALUES (0, 0, 0, NOW())'
        );
        if (self::orderAfter(0, 1) !== null) {
            return 'pending';
        }
        self::finish();
        return 'done';
    }

    /** Load the next orders. Returns false when all are loaded. */
    public static function step(): bool
    {
        if (self::isComplete()) {
            return false;
        }
        $position = self::position();
        if (!isset($position[0])) {
            return self::startOver() !== 'done';
        }
        $loaded = $position[0];
        $last = $position[1] ?? null;
        if ($last !== null && $loaded >= $last) {
            self::finish();
            return false;
        }
        if ($last === null && self::orderAfter($loaded, 2 * self::ORDERS_PER_CHUNK) === null) {
            self::setLastOrder();
            return true;
        }
        $end = self::orderAfter($loaded, self::ORDERS_PER_CHUNK) ?? $last;
        self::load($loaded, $last === null ? $end : min($end, $last));
        return true;
    }

    /** @return array<int, int> */
    private static function position(): array
    {
        global $db;
        $position = [];
        $rows = $db->Execute('SELECT also_products_id, times_purchased FROM ' . self::TABLE . ' WHERE products_id = 0');
        foreach ($rows as $row) {
            $position[(int)$row['also_products_id']] = (int)$row['times_purchased'];
        }
        return $position;
    }

    private static function setProgress(string $value): void
    {
        global $db;
        $db->Execute(
            'UPDATE ' . TABLE_CONFIGURATION . "
                SET configuration_value = '" . $value . "', last_modified = NOW()
              WHERE configuration_key = 'APT_SEED_PROGRESS'
              LIMIT 1"
        );
    }

    /** The orders_id that is $number orders further on, or null. */
    private static function orderAfter(int $orders_id, int $number): ?int
    {
        global $db;
        $order = $db->Execute(
            'SELECT orders_id FROM ' . DB_PREFIX . 'orders
              WHERE orders_id > ' . $orders_id . '
              ORDER BY orders_id LIMIT ' . ($number - 1) . ', 1'
        );
        return $order->EOF ? null : (int)$order->fields['orders_id'];
    }

    /**
     * From here on the checkout observer counts every later order. An order
     * that is being saved at this moment gets the time to be complete.
     */
    private static function setLastOrder(): void
    {
        global $db;
        $db->Execute(
            'INSERT IGNORE INTO ' . self::TABLE . ' (products_id, also_products_id, times_purchased, last_purchased)
             SELECT 0, 1, COALESCE(MAX(orders_id), 0), NOW() FROM ' . DB_PREFIX . 'orders'
        );
        $recent = $db->Execute('SELECT 1 FROM ' . DB_PREFIX . 'orders WHERE date_purchased > NOW() - INTERVAL 1 MINUTE LIMIT 1');
        if (!$recent->EOF) {
            sleep(2);
        }
    }

    /**
     * Add the orders after $loaded up to $end. The position moves in the same
     * transaction, so a request that is cut off leaves neither behind. When
     * another request has moved it already, nothing is added.
     *
     * COUNT(DISTINCT orders_id) makes one purchase of a product that is in an
     * order twice, with different attributes.
     */
    private static function load(int $loaded, int $end): void
    {
        global $db;
        $db->Execute('START TRANSACTION');
        $db->Execute(
            'UPDATE ' . self::TABLE . '
                SET times_purchased = ' . $end . ', last_purchased = NOW()
              WHERE products_id = 0 AND also_products_id = 0 AND times_purchased = ' . $loaded
        );
        if ((int)$db->affectedRows() === 1) {
            $db->Execute(
                'INSERT INTO ' . self::TABLE . ' (products_id, also_products_id, times_purchased, last_purchased)
                 SELECT opa.products_id, opb.products_id, COUNT(DISTINCT opa.orders_id),
                        MAX(IF(o.date_purchased > \'1970-01-01\', o.date_purchased, \'1970-01-01 00:00:00\'))
                   FROM ' . DB_PREFIX . 'orders_products opa
                        INNER JOIN ' . DB_PREFIX . 'orders_products opb
                            ON opb.orders_id = opa.orders_id
                           AND opb.products_id <> opa.products_id
                        INNER JOIN ' . DB_PREFIX . 'orders o
                            ON o.orders_id = opa.orders_id
                  WHERE opa.orders_id > ' . $loaded . ' AND opa.orders_id <= ' . $end . '
                    AND opa.products_id > 0
                    AND opb.products_id > 0
                  GROUP BY opa.products_id, opb.products_id
                 ON DUPLICATE KEY UPDATE
                    times_purchased = times_purchased + VALUES(times_purchased),
                    last_purchased = GREATEST(last_purchased, VALUES(last_purchased))'
            );
        }
        $db->Execute('COMMIT');
    }

    private static function finish(): void
    {
        global $db;
        self::setProgress('done');
        $db->Execute('DELETE FROM ' . self::TABLE . ' WHERE products_id = 0');
    }
}
