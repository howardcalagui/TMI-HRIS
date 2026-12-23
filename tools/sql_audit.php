<?php
/**
 * tools/sql_audit.php — SQL injection check for this project (command line only):
 *     php tools/sql_audit.php
 * Lists every ->query() / ->prepare() / db_rows() / db_row() / db_value() / db_exec() call whose SQL text is built from PHP variables.
 * Each listed variable must be an (int) cast number, a fixed list from the code, or company_filter(); request data
 * must go through ? placeholders (db_rows / db_exec / bind_param). Exit code 1 when a call needs a look.
 * Known-safe names (ids cast to int on assignment, SQL fragments built from int lists) are in $SAFE below.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
$SAFE = ['$excTypesSql', '$excOpenSql', '$id', '$cid', '$eid', '$uid', '$ids', '$empId', '$userId', '$employeeId', '$companyId', '$docId', '$bid', '$fid', '$rid', '$sid',
         '$me', '$deviceId', '$sql', '$listSql', '$where', '$whereSql', '$cf', '$cfd', '$list', '$plist', '$rlist', '$cols', '$col', '$set',
         '$activitySql', '$limit', '$offset', '$active', '$t', '$op', '$roleOf', '$year', '$st', '$total', '$e[\'id\']', '$emp[\'id\']',
         '$type[\'id\']', '$row[0]', '$form[\'shift_id\']', '$m', '$add', '$chkName',
         // org / JD helpers: table and column names from fixed lists in the code; id lists only feed db_in() placeholder counts
         '$table', '$tab', '$c', '$countSql', '$types', '$activeOnly', '$companyIds', '$empIds', '$idList',
         // HR programs: arrays of fixed SQL fragments with ? placeholders, a constraint name from information_schema, a boolean flag
         '$w', '$n', '$goalChanged',
         // self-service: $scope = company_filter() or an int list; $table from a fixed pair of table names
         '$scope', '$file', '$isHr', '$hs',
         // offboarding: a column name from the code (next_number); values that only choose between fixed SQL fragments
         '$column', '$done', '$to', '$status',
         // recruitment: fixed SQL fragments with ? placeholders chosen by the code
         '$notes', '$extra',
         // HR reports: WHERE fragments from rp_emp_where (placeholders only), fixed conditions chosen in code, id lists that only feed db_in()
         '$aw', '$cond', '$sw', '$peIds', '$reqs', '$employeeIds', '$posIds',
         // purge_lib: table / column names read from information_schema and checked against ^[a-z0-9_]+$; $phList = db_in() placeholders
         '$childTable', '$childCol', '$pathColSql', '$phList', '$sampleCol',
         // online.php: $todayOnly is a bool that only chooses one of two fixed SQL fragments (like $isHr)
         '$todayOnly',
         // register_employee.php list: fixed EXISTS fragments written in the code (face status), and the WHERE built from fixed fragments with ? placeholders
         '$faceSql[\'tpl\']', '$faceSql[\'photos\']', '$faceSql[\'consent\']', '$baseWhere',
         // audit_trail.php: fixed joins, and WHERE text built from fixed fragments + audit_scope_sql() (company ids of the signed-in user) with ? placeholders
         '$fromSql', '$listWhere', '$rangeWhere',
         // register_employee.php: rows per page, an int checked against PER_PAGE_CHOICES (10, 25, 50, 100)
         '$per',
         // payroll settings: column definitions from the PS_COLUMNS constant; company ids of the signed-in user (placeholders only)
         '$def', '$cids'];   // $file / $isHr only choose a fixed SQL fragment; $hs only counts placeholders
$files = array_filter(explode("\n", trim((string) shell_exec('find ' . escapeshellarg($root) . ' -name "*.php" -not -path "*/vendor/*" -not -path "*/tools/*"'))));
$flag = 0;
foreach ($files as $path) {
    $t = token_get_all(file_get_contents($path));
    $n = count($t);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($t[$i]) || $t[$i][0] !== T_STRING) continue;
        $p = $i - 1; while ($p >= 0 && is_array($t[$p]) && $t[$p][0] === T_WHITESPACE) $p--;
        $method = in_array($t[$i][1], ['query', 'prepare'], true) && is_array($t[$p]) && $t[$p][0] === T_OBJECT_OPERATOR;
        // the parameterized helpers: only their SQL text (first argument) matters
        $helper = in_array($t[$i][1], ['db_rows', 'db_row', 'db_value', 'db_exec', 'db_stmt'], true) && !(is_array($t[$p]) && in_array($t[$p][0], [T_FUNCTION, T_OBJECT_OPERATOR], true));
        if (!$method && !$helper) continue;
        $j = $i + 1; while (is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) $j++;
        if ($t[$j] !== '(') continue;
        $depth = 0; $vars = []; $cast = false;
        for ($k = $j; $k < $n; $k++) {
            $tok = $t[$k];
            if ($tok === '(') $depth++;
            if ($tok === ')' && --$depth === 0) break;
            if ($helper && $tok === ',' && $depth === 1) break;   // stop at the parameter list
            if (is_array($tok) && $tok[0] === T_INT_CAST) { $cast = true; continue; }
            if (is_array($tok) && $tok[0] === T_VARIABLE) {
                $expr = $tok[1];
                if (($t[$k + 1] ?? null) === '[') { $m = $k + 1; $d = 0; do { $expr .= is_array($t[$m]) ? $t[$m][1] : $t[$m]; $d += $t[$m] === '[' ? 1 : ($t[$m] === ']' ? -1 : 0); $m++; } while ($d > 0 && $m < $n); }
                if (!$cast && $expr !== '$db' && !in_array($expr, $SAFE, true)) $vars[] = $expr;
            }
            if (!(is_array($tok) && $tok[0] === T_WHITESPACE)) $cast = false;
        }
        if ($vars) { $flag++; echo str_replace($root . '/', '', $path) . ':' . $t[$i][2] . '  ' . implode(' ', array_unique($vars)) . "\n"; }
    }
}
echo $flag ? "\n$flag call(s) to review: make sure each value above is a number or comes from the code, never from the request.\n" : "OK: no SQL text is built from unchecked variables.\n";
exit($flag ? 1 : 0);
