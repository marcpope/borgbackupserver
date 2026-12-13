<?php

namespace BBS\Services;

use BBS\Core\Database;

/**
 * Keeps one storage location marked default and every local repository
 * assigned to a location.
 *
 * Fresh installs never created a location: migration 065 seeded one from
 * storage_path, but on a new install schema.sql already has the table, so
 * the file stopped at its first statement. Repositories made while no
 * location was default were stored with none, and a location added later
 * without ticking Default counted none of them (#590).
 */
class StorageLocationService
{
    /**
     * Make sure a default exists, at storage_path when one has to be picked
     * or created, then assign it the local repositories that have no
     * location. A repository is assigned only when its path on disk stays
     * the same and lies under the default, so nothing moves.
     *
     * @return array{default_id: ?int, created: bool, made_default: bool, assigned: int}
     */
    public static function ensureDefault(): array
    {
        $db = Database::getInstance();
        $result = ['default_id' => null, 'created' => false, 'made_default' => false, 'assigned' => 0];

        $default = $db->fetchOne("SELECT id, path FROM storage_locations WHERE is_default = 1 ORDER BY id LIMIT 1");
        if (!$default) {
            $setting = $db->fetchOne("SELECT `value` FROM settings WHERE `key` = 'storage_path'");
            $storagePath = rtrim(trim((string) ($setting['value'] ?? '')), '/');
            if ($storagePath === '') {
                // The install isn't finished; storage_path comes later.
                return $result;
            }

            $match = null;
            foreach ($db->fetchAll("SELECT id, path FROM storage_locations ORDER BY id") as $loc) {
                if (rtrim($loc['path'], '/') === $storagePath) {
                    $match = $loc;
                    break;
                }
            }

            if ($match) {
                $db->update('storage_locations', ['is_default' => 1], 'id = ?', [(int) $match['id']]);
                $default = $match;
                $result['made_default'] = true;
            } else {
                $id = $db->insert('storage_locations', [
                    'label' => 'Default',
                    'path' => $storagePath,
                    'is_default' => 1,
                ]);
                $default = ['id' => $id, 'path' => $storagePath];
                $result['created'] = true;
                self::syncAllowedPaths();
            }
        }

        $defaultId = (int) $default['id'];
        $defaultPath = rtrim($default['path'], '/');
        $result['default_id'] = $defaultId;

        $unassigned = $db->fetchAll(
            "SELECT * FROM repositories
              WHERE storage_location_id IS NULL
                AND (storage_type = 'local' OR storage_type IS NULL)"
        );
        foreach ($unassigned as $repo) {
            $before = BorgCommandBuilder::getLocalRepoPath($repo);
            $after = BorgCommandBuilder::getLocalRepoPath(['storage_location_id' => $defaultId] + $repo);
            if ($before === null || $before !== $after || !str_starts_with($before, $defaultPath . '/')) {
                continue;
            }
            $db->update('repositories', ['storage_location_id' => $defaultId], 'id = ? AND storage_location_id IS NULL', [(int) $repo['id']]);
            $result['assigned']++;
        }

        return $result;
    }

    /** Tell bbs-ssh-helper which storage roots it may work under. */
    public static function syncAllowedPaths(): void
    {
        $paths = array_column(Database::getInstance()->fetchAll("SELECT path FROM storage_locations"), 'path');
        $cmd = array_merge(['sudo', '/usr/local/bin/bbs-ssh-helper', 'update-allowed-paths'], $paths);
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $output, $ret);
    }
}
