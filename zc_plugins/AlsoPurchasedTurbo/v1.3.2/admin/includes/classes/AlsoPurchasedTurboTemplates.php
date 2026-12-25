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
// The also-purchased module file that each storefront template loads, and where
// that file gets its data. Used by the installer and the Tools page.
//
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

class AlsoPurchasedTurboTemplates
{
    public const FILE = 'also_purchased_products.php';
    public const BACKUP = 'also_purchased_products.pre-APT.php.bak';

    // Identifies a file as ours. Never change it, or files written by older
    // versions are no longer recognized.
    private const SHIM_MARKER = 'APT-SHIM-MARKER';

    // A template's own module is connected by asking the plugin for the list
    // and the database only when the plugin is not there.
    public const CONNECTED = '($GLOBALS[\'alsoPurchasedTurbo\'] ?? $db)->';
    private const NOT_CONNECTED = '$db->';
    private const STOCK_QUERY = '/\$db->(?=Execute(?:RandomMulti)?\s*\(\s*sprintf\s*\(\s*SQL_ALSO_PURCHASED\b)/';

    /**
     * How each storefront template in use gets its data: 'ok' (our file),
     * 'connected' or 'integrated' (its own module, reading the pair table),
     * 'missing', 'own' (its own module with the stock query, can be connected)
     * or 'customized' (its own module with another query).
     */
    public static function states(): array
    {
        global $db;

        $states = [];
        foreach ($db->Execute('SELECT DISTINCT template_dir FROM ' . TABLE_TEMPLATE_SELECT) as $row) {
            $template = basename((string)$row['template_dir']);
            if ($template === '' || $template === 'template_default') {
                continue;
            }
            $file = self::file($template);
            $content = is_file($file) ? (string)file_get_contents($file) : null;
            if ($content === null) {
                $states[$template] = 'missing';
            } elseif (strpos($content, 'APT-DATA-CONSUMER') !== false) {
                $states[$template] = 'integrated';
            } elseif (strpos($content, self::SHIM_MARKER) !== false) {
                $states[$template] = 'ok';
            } elseif (strpos(self::code($content), self::CONNECTED) !== false) {
                $states[$template] = 'connected';
            } else {
                $states[$template] = preg_match(self::STOCK_QUERY, self::code($content)) === 1 ? 'own' : 'customized';
            }
        }
        return $states;
    }

    /**
     * The module file a template loads. Bootstrap and its clones keep theirs in
     * a centerboxes folder; every other template uses the standard place.
     */
    public static function file(string $template): string
    {
        $folder = self::folder($template);
        return $folder . (self::usesCenterboxes($template) ? 'centerboxes/' : '') . self::FILE;
    }

    public static function usesCenterboxes(string $template): bool
    {
        return is_file(self::folder($template) . 'centerboxes/' . self::FILE);
    }

    private static function folder(string $template): string
    {
        return DIR_FS_CATALOG . DIR_WS_MODULES . basename($template) . '/';
    }

    /**
     * Our file for a template without a module of its own. It finds the engine
     * through APT_MODULE_PATH, which the observer defines only while the plugin
     * is installed and enabled, and is the stock module otherwise.
     */
    public static function shim(): string
    {
        return '<?php' . "\n"
            . '// ' . self::SHIM_MARKER . "\n"
            . '// Installed by the Also Purchased Turbo plugin; removed by its uninstaller.' . "\n"
            . '// Safe to delete manually: the store then reverts to the stock also_purchased module.' . "\n"
            . 'if (defined(\'APT_MODULE_PATH\') && is_file(APT_MODULE_PATH)) {' . "\n"
            . '    require APT_MODULE_PATH;' . "\n"
            . '} else {' . "\n"
            . '    require DIR_FS_CATALOG . DIR_WS_MODULES . \'also_purchased_products.php\';' . "\n"
            . '}' . "\n";
    }

    /** Write our file for a template that has none, or renew it. */
    public static function writeShim(string $template): bool
    {
        $file = self::file($template);
        $folder = dirname($file);
        return (is_dir($folder) || @mkdir($folder, 0755, true)) && @file_put_contents($file, self::shim()) !== false;
    }

    /**
     * Connect a template's own module to the pair table by changing one word.
     */
    public static function connect(string $template): bool
    {
        $file = self::file($template);
        $content = (string)@file_get_contents($file);
        $found = preg_match_all(self::STOCK_QUERY, self::code($content), $matches, PREG_OFFSET_CAPTURE);
        foreach (array_reverse($matches[0]) as [$text, $offset]) {
            $content = substr_replace($content, self::CONNECTED, $offset, strlen($text));
        }
        return $found > 0 && @file_put_contents($file, $content) === strlen($content);
    }

    /**
     * The file with its comments and texts blanked out, every character in its
     * place. A text without a $ stays: self::CONNECTED has one.
     */
    private static function code(string $content): string
    {
        if (!function_exists('token_get_all')) {
            return $content;
        }
        $code = '';
        $in_text = false;
        foreach (token_get_all($content) as $token) {
            [$type, $text] = is_array($token) ? $token : [null, $token];
            $is_code = !$in_text
                && !in_array($type, [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)
                && !($type === T_CONSTANT_ENCAPSED_STRING && strpos($text, '$') !== false);
            // Double quotes and heredocs with a variable come in several parts
            if ($type === T_START_HEREDOC) {
                $in_text = true;
            } elseif ($type === T_END_HEREDOC) {
                $in_text = false;
            } elseif ($type === null && in_array($text, ['"', 'b"', '`'], true)) {
                $in_text = !$in_text;
            }
            $code .= $is_code ? $text : str_repeat(' ', strlen($text));
        }
        return $code;
    }

    /**
     * Remove our files, put back what was there before and disconnect connected
     * modules, for every template, also ones no longer in use. Returns the
     * files that could not be put back, each with the message for the admin.
     */
    public static function restoreAll(): array
    {
        $failed = [];
        $modules = DIR_FS_CATALOG . DIR_WS_MODULES;
        foreach (array_merge(glob($modules . '*/' . self::FILE) ?: [], glob($modules . '*/centerboxes/' . self::FILE) ?: []) as $file) {
            $content = (string)file_get_contents($file);
            if (strpos($content, self::SHIM_MARKER) !== false) {
                $backup = dirname($file) . '/' . self::BACKUP;
                self::removeShim($file);
                if (is_file($backup)) {
                    $failed[$backup] = APT_INSTALL_BACKUP_LEFT;
                } elseif (strpos((string)@file_get_contents($file), self::SHIM_MARKER) !== false) {
                    $failed[$file] = APT_INSTALL_NOT_DELETED;
                }
            } elseif (strpos($content, self::CONNECTED) !== false) {
                $content = str_replace(self::CONNECTED, self::NOT_CONNECTED, $content);
                if (@file_put_contents($file, $content) !== strlen($content)) {
                    $failed[$file] = APT_INSTALL_NOT_DISCONNECTED;
                }
            }
        }
        return $failed;
    }

    /**
     * Older versions also wrote a shim for templates that keep their module in
     * the centerboxes folder and never load it.
     */
    public static function removeUnusedShims(): void
    {
        foreach (array_keys(self::states()) as $template) {
            $file = self::folder($template) . self::FILE;
            if (self::usesCenterboxes($template) && is_file($file) && strpos((string)file_get_contents($file), self::SHIM_MARKER) !== false) {
                self::removeShim($file);
            }
        }
    }

    private static function removeShim(string $file): void
    {
        $folder = dirname($file);
        @unlink($file);
        if (is_file($folder . '/' . self::BACKUP)) {
            @rename($folder . '/' . self::BACKUP, $file);
        }
        // The folder too, when the shim was all it held
        if (count((array)@scandir($folder)) === 2) {
            @rmdir($folder);
        }
    }
}
