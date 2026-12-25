<?php
/**
 * Module: AlsoPurchasedTurbo
 *
 * @requires    Zen Cart 2.1.0 or later, PHP 8.0+ recommended
 * @author      Marcopolo
 * @copyright   2026
 * @license     GNU General Public License (GPL) - https://www.zen-cart.com/license/2_0.txt
 * @version     1.3.2
 * @updated     12-25-2026
 * @github      https://github.com/CcMarc/AlsoPurchasedTurbo
 */
// Loads the order history into the pair table, every order once. Used by the
// installer and the Tools page.
//
// While it is under way, rows with products_id 0 in the pair table keep the
// position (in times_purchased): row 0/0 is the last orders_id that is loaded.
// Row 0/2 comes when nearly all orders are, and is the last orders_products_id
// to load. The checkout observer counts every line item after that one, and
// until the row is there it leaves all of them to the seeding, so that each
// line item is counted in one place. This row stays when the seeding is
// complete, for a line item that was saved but not looked at by then. The rows
// are in the pair table because the position and the counts have to change in
// one transaction, and the configuration table usually has no transactions.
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

    /**
     * False for a table that does not say which orders it holds, as before
     * v1.3.1, or that says it with the row 0/1 of v1.3.1.
     */
    public static function isStarted(): bool
    {
        $position = self::position();
        return isset($position[0]) && !isset($position[1]);
    }

    public static function loadedTo(): int
    {
        return self::position()[0] ?? 0;
    }

    public static function lastOrder(): int
    {
        global $db;
        $last = $db->Execute('SELECT MAX(orders_id) AS last_id FROM ' . DB_PREFIX . 'orders');
        return (int)$last->fields['last_id'];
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
        self::setLastLine();
        return self::step() ? 'pending' : 'done';
    }

    /** Load the next orders. Returns false when all are loaded. */
    public static function step(): bool
    {
        if (self::isComplete()) {
            return false;
        }
        if (!self::isStarted()) {
            return self::startOver() !== 'done';
        }
        $position = self::position();
        $loaded = $position[0];
        $last_line = $position[2] ?? null;
        $limit = $last_line === null ? self::orderAfter($loaded, 2 * self::ORDERS_PER_CHUNK) : self::lastOrder();
        if ($limit === null) {
            self::setLastLine();
            return true;
        }
        if ($limit <= $loaded) {
            self::finish();
            return false;
        }
        self::load($loaded, self::orderAfter($loaded, self::ORDERS_PER_CHUNK) ?? $limit, $last_line);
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
     * From here on the checkout observer counts every later line item. The row
     * comes first and its number second, in one transaction: the observer waits
     * for the row, so the number includes every line item that it passed over.
     *
     * With HIGH_PRIORITY the read goes ahead of an order that is waiting to
     * write. On MyISAM tables, that order could be waiting for the observer.
     */
    private static function setLastLine(): void
    {
        global $db;
        $db->Execute('START TRANSACTION');
        $db->Execute(
            'INSERT IGNORE INTO ' . self::TABLE . ' (products_id, also_products_id, times_purchased, last_purchased)
             VALUES (0, 2, 0, NOW())'
        );
        if ((int)$db->affectedRows() === 1) {
            $last = $db->Execute('SELECT HIGH_PRIORITY MAX(orders_products_id) AS last_id FROM ' . DB_PREFIX . 'orders_products');
            $db->Execute(
                'UPDATE ' . self::TABLE . '
                    SET times_purchased = ' . (int)$last->fields['last_id'] . '
                  WHERE products_id = 0 AND also_products_id = 2'
            );
        }
        $db->Execute('COMMIT');
    }

    /**
     * Add the orders after $loaded up to $end, and their line items up to
     * $last_line. The position moves in the same transaction, so a request that
     * is cut off leaves neither behind. When another request has moved it
     * already, nothing is added.
     *
     * COUNT(DISTINCT orders_id) makes one purchase of a product that is in an
     * order twice, with different attributes. REPEATABLE READ, which is the
     * default, makes INSERT ... SELECT wait for a line item that is being saved.
     */
    private static function load(int $loaded, int $end, ?int $last_line): void
    {
        global $db;
        $lines = $last_line === null ? '' : '
                    AND opa.orders_products_id <= ' . $last_line . '
                    AND opb.orders_products_id <= ' . $last_line;
        $db->Execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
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
                    AND opb.products_id > 0' . $lines . '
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
        $db->Execute('DELETE FROM ' . self::TABLE . ' WHERE products_id = 0 AND also_products_id = 0');
    }
}
