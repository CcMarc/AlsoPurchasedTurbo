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
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

define('APT_INSTALL_ZC_VERSION', 'Also Purchased Turbo needs Zen Cart 2.1.0 or later.');
define('APT_INSTALL_TEMPLATE_OWN', 'Also Purchased Turbo is not active for the template "%s" yet, because that template has its own also-purchased module. Open Tools > Also Purchased Turbo and click Connect.');
define('APT_INSTALL_TEMPLATE_CUSTOMIZED', 'Also Purchased Turbo is not active for the template "%s" yet, because its also-purchased module is customized. See Tools > Also Purchased Turbo and the readme.');
define('APT_INSTALL_TEMPLATE_NOT_WRITABLE', 'Also Purchased Turbo could not write %s, so the stock query is still used there. Check the permissions, then use "Repair template shims" under Tools > Also Purchased Turbo.');
define('APT_INSTALL_SEED', 'Also Purchased Turbo has to load your order history. Open Tools > Also Purchased Turbo and click "Seed / resume from order history".');
define('APT_INSTALL_NOT_DELETED', 'Also Purchased Turbo could not delete %s. The file does no harm, and you can delete it yourself.');
define('APT_INSTALL_BACKUP_LEFT', 'Also Purchased Turbo could not put your own also-purchased module back. Rename %s to also_purchased_products.php.');
define('APT_INSTALL_NOT_DISCONNECTED', '%s could not be changed back. It works as before, but it still names Also Purchased Turbo.');
