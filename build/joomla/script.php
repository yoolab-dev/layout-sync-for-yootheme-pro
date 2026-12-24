<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or exit;

/**
 * Enables the plugin on a fresh install (as YOOtheme's own plugin does). On uninstall the history
 * tables are dropped only when the setting "Delete the history when the plugin is uninstalled" is
 * on: the history may be the only copy of a deleted template or library item.
 */
return new class () implements InstallerScriptInterface {
    private const TABLES = ['#__layoutsync_events', '#__layoutsync_blobs', '#__layoutsync_state'];

    public function install(InstallerAdapter $adapter): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')
            ->where([$db->quoteName('element') . ' = ' . $db->quote('layoutsync'), $db->quoteName('folder') . ' = ' . $db->quote('system'), $db->quoteName('type') . ' = ' . $db->quote('plugin')]);
        $db->setQuery($query)->execute();

        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where([$db->quoteName('element') . ' = ' . $db->quote('layoutsync'), $db->quoteName('folder') . ' = ' . $db->quote('system'), $db->quoteName('type') . ' = ' . $db->quote('plugin')]);
        $params = json_decode((string) $db->setQuery($query)->loadResult(), true);

        if (is_array($params) && filter_var($params['delete_on_uninstall'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            foreach (self::TABLES as $table) {
                $db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName($table))->execute();
            }
        }

        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        $problems = [];
        // Joomla ignores a minimum PHP in the install manifest; this is the only guard. The plugin's
        // code targets PHP 8.3 and would break every request on older PHP with a parse error.
        if (PHP_VERSION_ID < 80300) {
            $problems[] = 'PHP 8.3 or newer (this site runs ' . PHP_VERSION . ')';
        }
        // The oldest supported branch and the current one, at the releases that fixed the critical
        // 2026 core advisories (CVE-2026-123214, CVE-2026-133347).
        $minimum = version_compare(JVERSION, '6.0', '>=') ? '6.2.2' : '5.4.12';
        if (version_compare(JVERSION, $minimum, '<')) {
            $problems[] = 'Joomla ' . $minimum . ' or newer (this site runs ' . JVERSION . ')';
        }
        if ($problems === []) {
            return true;
        }

        Factory::getApplication()->enqueueMessage(
            htmlspecialchars('Yoolab Layout Sync for YOOtheme Pro needs ' . implode(' and ', $problems) . '. Nothing was installed.', ENT_QUOTES, 'UTF-8'),
            'error',
        );

        return false;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }
};
