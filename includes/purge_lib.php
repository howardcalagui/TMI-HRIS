<?php
/**
 * Deleting records together with everything that depends on them, found through the database's own foreign keys
 * (so it stays correct when tables are added). Used by tools/reset_employees.php.
 *
 *  - rows OWNED by a deleted row (an employee_id / user_id link, or any required link) are deleted the same way, level by level;
 *  - optional links from other records (e.g. approved_by, head_employee_id, supervisor_id) are cleared, never deleted;
 *  - the audit log is kept: the user is detached, the history stays;
 *  - files: every *_path column of a deleted row is collected; purge_delete_files() removes those files from storage/
 *    after the transaction is committed (only paths that really are inside storage/).
 */

require_once __DIR__ . '/db.php';

final class Purge
{
    /** @var array<string,int> rows deleted per table */
    public array $deleted = [];
    /** @var array<string,int> links cleared per table.column */
    public array $cleared = [];
    /** @var string[] storage-relative file paths of deleted rows */
    public array $files = [];
    private array $children = [];
    private array $columns = [];

    private static function ok(string $name): bool { return (bool) preg_match('/^[a-z0-9_]+$/i', $name); }

    /** [[child table, column, nullable], …] for tables referencing $table.id */
    private function children(string $table): array
    {
        if (isset($this->children[$table])) return $this->children[$table];
        $out = [];
        foreach (db_rows("SELECT k.TABLE_NAME t, k.COLUMN_NAME c, c.IS_NULLABLE n FROM information_schema.KEY_COLUMN_USAGE k
                          JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
                          WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = ? AND k.REFERENCED_COLUMN_NAME = 'id'", [$table]) as $r) {
            if (self::ok($r['t']) && self::ok($r['c'])) $out[] = [$r['t'], $r['c'], $r['n'] === 'YES'];
        }
        return $this->children[$table] = $out;
    }

    private function columns(string $table): array
    {
        return $this->columns[$table] ??= array_column(db_rows('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]), 'COLUMN_NAME');
    }

    /** Deletes rows of $table by id, after their dependants. */
    public function ids(string $table, array $ids, int $depth = 0): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids || $depth > 8 || !self::ok($table)) return;
        foreach (array_chunk($ids, 500) as $chunk) $this->chunk($table, $chunk, $depth);
    }

    /** Deletes only the dependants of rows (the rows themselves stay), optionally skipping some child tables. */
    public function dependants(string $table, array $ids, array $skipTables = []): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return;
        foreach (array_chunk($ids, 500) as $chunk) $this->children_of($table, $chunk, 0, $skipTables);
    }

    private function chunk(string $table, array $ids, int $depth): void
    {
        $this->children_of($table, $ids, $depth, []);
        $phList = db_in(count($ids));
        $pathCols = array_values(array_filter($this->columns($table), fn ($c) => self::ok($c) && str_ends_with($c, '_path')));
        if ($pathCols) {
            $pathColSql = '`' . implode('`, `', $pathCols) . '`';            // names checked by self::ok()
            foreach (db_rows("SELECT $pathColSql FROM `$table` WHERE id IN ($phList)", $ids) as $r) {
                foreach ($r as $v) if (is_string($v) && $v !== '' && !str_contains($v, '://')) $this->files[] = $v;
            }
        }
        $n = db_exec("DELETE FROM `$table` WHERE id IN ($phList)", $ids);
        $this->deleted[$table] = ($this->deleted[$table] ?? 0) + $n;
    }

    private function children_of(string $table, array $ids, int $depth, array $skipTables): void
    {
        $phList = db_in(count($ids));
        foreach ($this->children($table) as [$childTable, $childCol, $nullable]) {
            if (in_array($childTable, $skipTables, true)) continue;
            $owned = !$nullable || in_array($childCol, ['employee_id', 'user_id'], true);
            if ($childTable === 'audit_logs' || ($nullable && !$owned) || $childTable === $table) {
                if ($nullable) {
                    $n = db_exec("UPDATE `$childTable` SET `$childCol` = NULL WHERE `$childCol` IN ($phList)", $ids);
                    if ($n) $this->cleared["$childTable.$childCol"] = ($this->cleared["$childTable.$childCol"] ?? 0) + $n;
                }
                continue;
            }
            if (in_array('id', $this->columns($childTable), true)) {
                $this->ids($childTable, array_column(db_rows("SELECT id FROM `$childTable` WHERE `$childCol` IN ($phList)", $ids), 'id'), $depth + 1);
            } else {
                $n = db_exec("DELETE FROM `$childTable` WHERE `$childCol` IN ($phList)", $ids);
                $this->deleted[$childTable] = ($this->deleted[$childTable] ?? 0) + $n;
            }
        }
    }
}

/** Removes collected files that are really inside storage/; returns how many were removed. */
function purge_delete_files(array $relPaths): int
{
    $root = realpath(rtrim(STORAGE_PATH, '/\\'));
    if ($root === false) return 0;
    $n = 0;
    foreach (array_unique($relPaths) as $rel) {
        $abs = realpath($root . DIRECTORY_SEPARATOR . ltrim(str_replace('\\', '/', $rel), '/'));
        if ($abs === false || !is_file($abs) || !str_starts_with($abs, $root . DIRECTORY_SEPARATOR)) continue;   // never outside storage/
        if (@unlink($abs)) $n++;
    }
    return $n;
}
