<?php
// Auto-purges post-rental damage photos older than 1 year (365 days).
// Keeps reservations.damage_notes intact (text audit trail), while removing
// aged rows from damage_images and their local files in assets/images/uploads/.

function purge_old_damage_photos(int $days = 365, bool $dryRun = false): array
{
    $days = max(1, $days);
    $db = db();

    $stmt = $db->prepare(
        "SELECT id, image_path, created_at
           FROM damage_images
          WHERE created_at < now() - make_interval(days => :days)
          ORDER BY created_at ASC"
    );
    $stmt->execute(['days' => $days]);
    $oldRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$oldRows || $dryRun) {
        return [
            'rows_deleted'  => $dryRun ? 0 : 0,
            'files_deleted' => 0,
            'candidates'    => $oldRows,
        ];
    }

    $ids = array_column($oldRows, 'id');
    $paths = array_values(array_unique(array_column($oldRows, 'image_path')));

    $db->beginTransaction();
    try {
        $del = $db->prepare(
            "DELETE FROM damage_images
              WHERE id = ANY(string_to_array(:ids, ',')::uuid[])"
        );
        $del->execute(['ids' => implode(',', $ids)]);
        $rowsDeleted = $del->rowCount();
        $db->commit();
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        throw $ex;
    }

    // Safely unlink local uploaded files only if no remaining row references them.
    $filesDeleted = 0;
    $rootDir = realpath(__DIR__ . '/..');
    $chkDmg = $db->prepare('SELECT COUNT(*) FROM damage_images WHERE image_path = :p');
    $chkItm = $db->prepare('SELECT COUNT(*) FROM item_images WHERE image_path = :p');

    foreach ($paths as $relPath) {
        if (!str_starts_with($relPath, 'storage/damage_photos/') && !str_starts_with($relPath, 'assets/images/uploads/')) {
            continue;
        }
        $chkDmg->execute(['p' => $relPath]);
        if ((int) $chkDmg->fetchColumn() > 0) continue;
        $chkItm->execute(['p' => $relPath]);
        if ((int) $chkItm->fetchColumn() > 0) continue;

        $abs = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
        if (is_file($abs) && @unlink($abs)) {
            $filesDeleted++;
        }
    }

    return [
        'rows_deleted'  => $rowsDeleted,
        'files_deleted' => $filesDeleted,
        'candidates'    => $oldRows,
    ];
}

/**
 * Runs purge_old_damage_photos(365) at most once every 24 hours (fail-safe).
 */
function maybe_purge_old_damage_photos(int $days = 365): void
{
    $stampFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'dara_damage_purge.stamp';
    if (is_file($stampFile) && (time() - (int) @filemtime($stampFile)) < 86400) {
        return;
    }
    @file_put_contents($stampFile, (string) time(), LOCK_EX);
    try {
        purge_old_damage_photos($days, false);
    } catch (Throwable) {
        // Never interrupt normal page requests if cleanup fails.
    }
}
