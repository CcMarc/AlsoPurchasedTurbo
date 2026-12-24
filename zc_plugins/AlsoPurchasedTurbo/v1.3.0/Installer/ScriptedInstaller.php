<?php
/**
 * Module: AlsoPurchasedTurbo
 *
 * @requires    Zen Cart 2.1.0 or later, PHP 8.0+ recommended
 * @author      Marcopolo
 * @copyright   2026
 * @license     GNU General Public License (GPL) - https://www.zen-cart.com/license/2_0.txt
 * @version     1.3.0
 * @updated     12-24-2026
 * @github      https://github.com/CcMarc/AlsoPurchasedTurbo
 */
// Replaces the stock also_purchased engine with a precomputed pair table.
//
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

require_once dirname(__DIR__) . '/admin/includes/classes/AlsoPurchasedTurboTemplates.php';

class ScriptedInstaller extends ScriptedInstallBase
{
    protected string $configGroupTitle = 'Also Purchased Turbo';

    // Version the installer identifies as during install/upgrade. Bumped as
    // part of every release (see the version-bump checklist in the repo).
    public const APT_CURRENT_VERSION = '1.3.0';

    protected function executeInstall()
    {
        if (!$this->isZenCartSupported()) {
            return false;
        }

        $this->ensurePairTable();

        $cgi = $this->getOrCreateConfigGroupId(
            $this->configGroupTitle,
            'Settings for the Also Purchased Turbo precomputed recommendation engine.'
        );

        $this->insertConfigurationKeys($cgi);

        // -----
        // Admin pages: the Tools page, and a Configuration-menu entry for the
        // config group (creating the group row alone does not add it to the
        // Configuration dropdown -- that menu is built from the admin-pages
        // registry).
        //
        if (function_exists('zen_register_admin_page')) {
            if (!zen_page_key_exists('toolsAlsoPurchasedTurbo')) {
                zen_register_admin_page(
                    'toolsAlsoPurchasedTurbo',
                    'BOX_TOOLS_ALSO_PURCHASED_TURBO',
                    'FILENAME_ALSO_PURCHASED_TURBO',
                    '',
                    'tools',
                    'Y'
                );
            }
            if (!zen_page_key_exists('configAlsoPurchasedTurbo')) {
                zen_register_admin_page(
                    'configAlsoPurchasedTurbo',
                    'BOX_CONFIGURATION_ALSO_PURCHASED_TURBO',
                    'FILENAME_CONFIGURATION',
                    'gID=' . $cgi,
                    'configuration',
                    'Y'
                );
            }
        }

        $this->connectTemplates();

        return parent::executeInstall();
    }

    /**
     * The installer helpers and the Product class exist from Zen Cart 2.1.0 on.
     */
    protected function isZenCartSupported(): bool
    {
        $version = PROJECT_VERSION_MAJOR . '.' . preg_replace('/[^0-9.].*$/', '', (string)PROJECT_VERSION_MINOR);
        if (version_compare($version, '2.1.0', '>=')) {
            return true;
        }
        $this->errorContainer->addError(0, APT_INSTALL_ZC_VERSION, true);
        return false;
    }

    // -----
    // Idempotent building blocks shared by the install and upgrade paths.
    // Each checks "does this thing exist?" before acting, per the Zen Cart
    // encapsulated-plugin installer guidance, so either path may run them
    // any number of times.
    // -----

    protected function ensurePairTable(): void
    {
        // Deliberately lean: primary key only, so the per-checkout upserts
        // stay as cheap as possible. Per-product row counts stay small
        // (especially with pair pruning enabled), so the read-side ORDER BY
        // is a trivial in-memory sort. Preserved on uninstall (see README).
        $this->executeInstallerSql(
            'CREATE TABLE IF NOT EXISTS ' . DB_PREFIX . 'products_also_purchased (
                products_id INT(11) UNSIGNED NOT NULL,
                also_products_id INT(11) UNSIGNED NOT NULL,
                times_purchased INT(11) UNSIGNED NOT NULL DEFAULT 1,
                last_purchased DATETIME NOT NULL,
                PRIMARY KEY (products_id, also_products_id)
            ) ENGINE=InnoDB'
        );
    }

    protected function insertConfigurationKeys(int $cgi): void
    {
        if (!defined('APT_ENABLED')) {
            $this->addConfigurationKey('APT_ENABLED', [
                'configuration_title' => 'Enable Also Purchased Turbo?',
                'configuration_value' => 'true',
                'configuration_description' => '<br>When <b>true</b>, product pages read recommendations from the precomputed pair table and new orders update it at checkout. When <b>false</b>, the stock also-purchased query is used, exactly as if this plugin were not installed.<br><br>Display counts and column layout continue to honor the stock settings (<code>MIN_DISPLAY_ALSO_PURCHASED</code>, <code>MAX_DISPLAY_ALSO_PURCHASED</code>, columns) under Configuration &gt; Product Info.',
                'configuration_group_id' => $cgi,
                'sort_order' => 10,
                'set_function' => 'zen_cfg_select_option([\'true\', \'false\'],',
            ]);
        }

        if (!defined('APT_RANKING')) {
            $this->addConfigurationKey('APT_RANKING', [
                'configuration_title' => 'Recommendation ranking',
                'configuration_value' => 'Affinity',
                'configuration_description' => '<br><b>Affinity:</b> products most often purchased together with this one, strongest first (recommended).<br><b>Recency:</b> most recently co-purchased first (closest to stock behavior).<br><b>Random:</b> a random selection of co-purchased products.',
                'configuration_group_id' => $cgi,
                'sort_order' => 20,
                'set_function' => 'zen_cfg_select_option([\'Affinity\', \'Recency\', \'Random\'],',
            ]);
        }

        if (!defined('APT_FALLBACK_STOCK')) {
            $this->addConfigurationKey('APT_FALLBACK_STOCK', [
                'configuration_title' => 'Fall back to stock query when a product has no pair data?',
                'configuration_value' => 'true',
                'configuration_description' => '<br>When <b>true</b> and the pair table has no rows for the product being viewed (e.g. before the initial seed has completed), the stock also-purchased query is run for that product so the storefront display never regresses. Set to <b>false</b> on very large stores once seeding is complete, so an un-paired product costs nothing.',
                'configuration_group_id' => $cgi,
                'sort_order' => 30,
                'set_function' => 'zen_cfg_select_option([\'true\', \'false\'],',
            ]);
        }

        if (!defined('APT_DEBUG_LOG')) {
            $this->addConfigurationKey('APT_DEBUG_LOG', [
                'configuration_title' => 'Enable debug log',
                'configuration_value' => 'false',
                'configuration_description' => '<br>Write diagnostic info to <code>logs/also_purchased_turbo_debug.log</code>. Each storefront render logs one JSON line (product id, data source used, ranking mode, rows returned, query time); each checkout capture logs the order/product pair activity. ONLY enable while actively troubleshooting &mdash; the log grows with every product-page view. Safe to delete the log file at any time.',
                'configuration_group_id' => $cgi,
                'sort_order' => 40,
                'set_function' => 'zen_cfg_select_option([\'true\', \'false\'],',
            ]);
        }

        if (!defined('APT_MAX_PAIRS_PER_PRODUCT')) {
            $this->addConfigurationKey('APT_MAX_PAIRS_PER_PRODUCT', [
                'configuration_title' => 'Maximum pairs stored per product (0 = unlimited)',
                'configuration_value' => '50',
                'configuration_description' => '<br>Upper bound on how many co-purchase pairs are KEPT per product when the prune tool runs (Tools &gt; Also Purchased Turbo). The storefront only ever displays a handful, so on large stores keeping every historical pair wastes space and slows the per-product read; pruning keeps each product\'s strongest pairs and can shrink the table dramatically.<br><br>Set comfortably above <code>MAX_DISPLAY_ALSO_PURCHASED</code> (headroom for disabled-product filtering and future ranking changes) &mdash; the default of <b>50</b> suits most stores. <b>0</b> disables pruning entirely. The checkout observer continues recording all new pairs; pruning is periodic maintenance, and it runs automatically after seeding completes.',
                'configuration_group_id' => $cgi,
                'sort_order' => 50,
                'set_function' => 'zen_cfg_select_option([\'0\', \'25\', \'50\', \'100\', \'250\'],',
            ]);
        }

        if (!defined('APT_PRUNE_STATS')) {
            $this->addConfigurationKey('APT_PRUNE_STATS', [
                'configuration_title' => 'Last prune (managed automatically)',
                'configuration_value' => '',
                'configuration_description' => '<br>Record of the most recent pair-table prune, shown on Tools &gt; Also Purchased Turbo. Managed automatically &mdash; do not edit by hand. Format: <code>datetime|rows_before|rows_after|limit</code>.',
                'configuration_group_id' => $cgi,
                'sort_order' => 91,
            ]);
        }

        if (!defined('APT_OPTIMIZE_STATS')) {
            $this->addConfigurationKey('APT_OPTIMIZE_STATS', [
                'configuration_title' => 'Last optimize (managed automatically)',
                'configuration_value' => '',
                'configuration_description' => '<br>Record of the most recent pair-table optimize (disk-space reclaim), shown on Tools &gt; Also Purchased Turbo. Managed automatically &mdash; do not edit by hand. Format: <code>datetime|size_bytes|reclaimed_bytes</code>.',
                'configuration_group_id' => $cgi,
                'sort_order' => 92,
            ]);
        }

        if (!defined('APT_SEED_PROGRESS')) {
            // On a REINSTALL the pair table was preserved from the previous
            // install; treat a populated table as already-seeded so the
            // status is truthful and a stray "Seed" click can't double-count.
            $this->addConfigurationKey('APT_SEED_PROGRESS', [
                'configuration_title' => 'Seed progress (managed automatically)',
                'configuration_value' => $this->hasPairs() ? 'done' : $this->seedStart(),
                'configuration_description' => '<br>Internal bookkeeping for the historical seeding process. Managed by Tools &gt; Also Purchased Turbo &mdash; do not edit by hand. Two numbers = the next and the last orders_id to seed (later orders are counted at checkout); <code>done</code> = seeding complete.',
                'configuration_group_id' => $cgi,
                'sort_order' => 90,
            ]);
        }
    }

    /**
     * Seeding covers the orders that exist now. The checkout observer counts
     * every later one.
     */
    protected function seedStart(): string
    {
        $last = $this->executeInstallerSelectQuery('SELECT MAX(orders_id) AS last_id FROM ' . DB_PREFIX . 'orders');
        $last_id = (int)($last->fields['last_id'] ?? 0);
        return $last_id === 0 ? 'done' : '1/' . $last_id;
    }

    protected function hasPairs(): bool
    {
        $pairs = $this->executeInstallerSelectQuery('SELECT 1 FROM ' . DB_PREFIX . 'products_also_purchased LIMIT 1');
        return $pairs !== false && !$pairs->EOF;
    }

    protected function executeUpgrade($oldVersion = null)
    {
        if (!$this->isZenCartSupported()) {
            return false;
        }

        // Per the Zen Cart encapsulated-plugin guidance, no version-gated
        // dispatch: every step below is idempotent and self-healing, bringing
        // ANY older install to the current state. $oldVersion is
        // informational. Data is never dropped or rebuilt here.

        $this->ensurePairTable();

        $cgi = $this->getOrCreateConfigGroupId(
            $this->configGroupTitle,
            'Settings for the Also Purchased Turbo precomputed recommendation engine.'
        );

        // v1.1.0: adds APT_MAX_PAIRS_PER_PRODUCT; defined() guards skip every
        // key that already exists, so only genuinely new keys are inserted and
        // admin-edited values are never touched.
        $this->insertConfigurationKeys($cgi);

        // v1.3.0: seeding that has not started yet gets a last order.
        if (defined('APT_SEED_PROGRESS') && APT_SEED_PROGRESS === '' && !$this->hasPairs()) {
            $this->updateConfigurationKey('APT_SEED_PROGRESS', ['configuration_value' => $this->seedStart()]);
        }

        // Heal admin-page registrations and template shims (both fully
        // guarded; integrated/customized modules are never touched).
        if (function_exists('zen_register_admin_page')) {
            if (!zen_page_key_exists('toolsAlsoPurchasedTurbo')) {
                zen_register_admin_page('toolsAlsoPurchasedTurbo', 'BOX_TOOLS_ALSO_PURCHASED_TURBO', 'FILENAME_ALSO_PURCHASED_TURBO', '', 'tools', 'Y');
            }
            if (!zen_page_key_exists('configAlsoPurchasedTurbo')) {
                zen_register_admin_page('configAlsoPurchasedTurbo', 'BOX_CONFIGURATION_ALSO_PURCHASED_TURBO', 'FILENAME_CONFIGURATION', 'gID=' . $cgi, 'configuration', 'Y');
            }
        }

        $this->connectTemplates();

        return parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        // Remove our module files, restore any backups and disconnect the
        // templates that were connected.
        foreach (AlsoPurchasedTurboTemplates::restoreAll() as $file) {
            $this->tell(sprintf(APT_INSTALL_NOT_DISCONNECTED, $file));
        }

        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['toolsAlsoPurchasedTurbo', 'configAlsoPurchasedTurbo']);
        }
        $this->executeInstallerSql(
            'DELETE FROM ' . DB_PREFIX . "admin_pages_to_profiles WHERE page_key IN ('toolsAlsoPurchasedTurbo', 'configAlsoPurchasedTurbo')"
        );

        $this->deleteConfigurationKeys(['APT_ENABLED', 'APT_RANKING', 'APT_FALLBACK_STOCK', 'APT_DEBUG_LOG', 'APT_MAX_PAIRS_PER_PRODUCT', 'APT_PRUNE_STATS', 'APT_OPTIMIZE_STATS', 'APT_SEED_PROGRESS']);
        $this->deleteConfigurationGroup($this->configGroupTitle, true);

        // NOTE: the products_also_purchased table is deliberately preserved so
        // a reinstall does not require an expensive reseed. See README for the
        // one-line DROP if you want it gone.

        return parent::executeUninstall();
    }

    // -----
    // Template files --------------------------------------------------------
    // -----

    /**
     * Give each template in use our module file, except a template that has a
     * module of its own: that one is never changed without the admin asking for
     * it on the Tools page. None of this stops the install, because a template
     * without the plugin's data simply keeps the stock query.
     */
    protected function connectTemplates(): void
    {
        AlsoPurchasedTurboTemplates::removeUnusedShims();
        foreach (AlsoPurchasedTurboTemplates::states() as $template => $state) {
            if ($state === 'missing' || $state === 'ok') {
                if (!AlsoPurchasedTurboTemplates::writeShim($template)) {
                    $this->tell(sprintf(APT_INSTALL_TEMPLATE_NOT_WRITABLE, AlsoPurchasedTurboTemplates::file($template)));
                }
            } elseif ($state === 'own') {
                $this->tell(sprintf(APT_INSTALL_TEMPLATE_OWN, $template));
            } elseif ($state === 'customized') {
                $this->tell(sprintf(APT_INSTALL_TEMPLATE_CUSTOMIZED, $template));
            }
        }
    }

    /**
     * Through the message stack, not the error container: any entry there
     * aborts the install.
     */
    protected function tell(string $message): void
    {
        global $messageStack;
        if (isset($messageStack)) {
            $messageStack->add_session($message, 'caution');
        } else {
            error_log($message);
        }
    }
}
