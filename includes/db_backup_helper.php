<?php
/*
 * Full database backup to a gzip-ed SQL file (.sql.gz), used by:
 *   - tools/db_backup_cron.php: the daily backup at 23:55 (last 15 days kept);
 *   - tools/database_import.php: a backup of the present database just before an import.
 *
 * Folder: "biz-sql-backup" next to the app folder, outside the website, so a backup can never be
 * downloaded by a link and stays when the app folder is deleted or replaced. On the present cPanel
 * hosting: /home/youwalle/biz-sql-backup. (When You2 Biz moves to the cloud, change it here.)
 */

function db_backup_dir()
{
    return rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/') . '/biz-sql-backup';
}

function db_backup_log($dir, $text)
{
    @file_put_contents($dir . '/backup_log.txt', date('Y-m-d H:i:s') . '  ' . $text . "\n", FILE_APPEND | LOCK_EX);
}

/*
 * Writes the whole database to $target (a .sql.gz path). Returns [true, 'N tables, N rows, N MB']
 * or [false, 'why']. The app is not locked meanwhile: every table is read in one consistent
 * snapshot (InnoDB), row by row, so memory stays small for a large database.
 */
function db_backup_write($conn, $db_name, $target)
{
    @set_time_limit(0);
    $dir = dirname($target);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) return [false, 'the backup folder could not be made'];
    $part = $target . '.part';
    $gz = @gzopen($part, 'wb6');
    if (!$gz) return [false, 'could not write in the backup folder'];
    $quote = fn($name) => '`' . str_replace('`', '``', (string)$name) . '`';
    $tables = [];
    $rows_total = 0;
    try {
        mysqli_set_charset($conn, 'utf8mb4');
        mysqli_query($conn, 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        mysqli_query($conn, 'START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $put = function ($text) use ($gz) {
            if (gzwrite($gz, $text) === false) throw new RuntimeException('disk write failed (disk full?)');
        };
        $put("-- You2 Biz full database backup\n-- Database: {$db_name}\n-- Made at: " . date('Y-m-d H:i:s') . " (Asia/Dhaka)\n\n"
            . "SET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\nSET time_zone = \"+06:00\";\nSET NAMES utf8mb4;\n\n");
        $result = mysqli_query($conn, 'SHOW FULL TABLES WHERE Table_type = "BASE TABLE"');
        while ($result && ($row = mysqli_fetch_row($result))) $tables[] = $row[0];
        foreach ($tables as $table) {
            $q = $quote($table);
            $create = mysqli_fetch_row(mysqli_query($conn, "SHOW CREATE TABLE {$q}"));
            $put("\n-- Table {$q}\nDROP TABLE IF EXISTS {$q};\n" . ($create[1] ?? '') . ";\n\n");
            // INSERTs of up to 200 rows (one line each row: a value's line breaks are escaped).
            $data = mysqli_query($conn, "SELECT * FROM {$q}", MYSQLI_USE_RESULT);
            if (!$data) continue;
            $columns = null;
            $batch = [];
            $batch_size = 0;
            while ($row = mysqli_fetch_assoc($data)) {
                if ($columns === null) $columns = implode(', ', array_map($quote, array_keys($row)));
                $values = [];
                foreach ($row as $value) $values[] = $value === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, (string)$value) . "'";
                $line = '(' . implode(', ', $values) . ')';
                $batch[] = $line;
                $batch_size += strlen($line);
                $rows_total++;
                if (count($batch) >= 200 || $batch_size > 500000) {
                    $put("INSERT INTO {$q} ({$columns}) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                    $batch_size = 0;
                }
            }
            mysqli_free_result($data);
            if ($batch) $put("INSERT INTO {$q} ({$columns}) VALUES\n" . implode(",\n", $batch) . ";\n");
        }
        $put("\nSET FOREIGN_KEY_CHECKS=1;\n-- End of backup\n");
        mysqli_query($conn, 'COMMIT');
    } catch (Throwable $e) {
        gzclose($gz);
        @unlink($part);
        @mysqli_query($conn, 'ROLLBACK');
        return [false, $e->getMessage()];
    }
    gzclose($gz);
    if (!@filesize($part) || !@rename($part, $target)) {
        @unlink($part);
        return [false, 'the backup file could not be finished'];
    }
    return [true, sprintf('%d tables, %d rows, %.1f MB', count($tables), $rows_total, filesize($target) / 1048576)];
}

// Backups older than $keep_days days (by the date in their name) are removed. Returns how many.
function db_backup_cleanup($dir, $keep_days)
{
    $oldest_kept = (new DateTime('now', new DateTimeZone('Asia/Dhaka')))->modify('-' . (max(1, (int)$keep_days) - 1) . ' days')->format('Y-m-d');
    $removed = 0;
    foreach (glob($dir . '/you2biz_*.sql.gz') ?: [] as $file) {
        if (preg_match('/^you2biz_(\d{4}-\d{2}-\d{2})/', basename($file), $m) && $m[1] < $oldest_kept && @unlink($file)) $removed++;
    }
    return $removed;
}
