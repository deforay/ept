<?php

declare(strict_types=1);

// Checks Pt_Commons_DataTable against hostile and ordinary DataTables requests.
// Needs no database: Zend_Test_DbAdapter quotes the way MySQL does.
// Run: php tests/datatable.php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../library/Pt/Commons/General.php';
require_once __DIR__ . '/../library/Pt/Commons/DataTable.php';

// Counts failed checks. Call with 1 to add a failure, with no argument to read.
function failures(int $add = 0): int
{
    static $count = 0;

    return $count += $add;
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        failures(1);
        fwrite(STDERR, "FAIL: $message\n");
    }
}

function same(mixed $expected, mixed $actual, string $message): void
{
    check($expected === $actual, $message . "\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true));
}

$db = new Zend_Test_DbAdapter();
$db->setQuoteIdentifierSymbol('`');

$sql = static function (Zend_Db_Select $select): string {
    return preg_replace('/\s+/', ' ', trim($select->assemble()));
};

// ---- paging ----------------------------------------------------------------

$max = Pt_Commons_DataTable::MAX_PAGE_LENGTH;
$pagingCases = [
    'a normal page' => [['iDisplayStart' => '20', 'iDisplayLength' => '10'], [20, 10]],
    'no paging sent' => [[], [null, null]],
    'length missing' => [['iDisplayStart' => '0'], [null, null]],
    'start missing' => [['iDisplayLength' => '10'], [null, null]],
    '"All" is capped' => [['iDisplayStart' => '0', 'iDisplayLength' => '-1'], [0, $max]],
    'a huge page is capped' => [['iDisplayStart' => '0', 'iDisplayLength' => '9999999'], [0, $max]],
    'the largest allowed page passes' => [['iDisplayStart' => '0', 'iDisplayLength' => (string) $max], [0, $max]],
    'zero length is capped' => [['iDisplayStart' => '0', 'iDisplayLength' => '0'], [0, $max]],
    'SQL in the offset is dropped' => [['iDisplayStart' => '0; DROP TABLE participant', 'iDisplayLength' => '10'], [0, 10]],
    'SQL in the length is dropped' => [['iDisplayStart' => '0', 'iDisplayLength' => '10 UNION SELECT 1'], [0, $max]],
    'negative offset becomes zero' => [['iDisplayStart' => '-5', 'iDisplayLength' => '10'], [0, 10]],
    'array values are ignored' => [['iDisplayStart' => ['1'], 'iDisplayLength' => ['10']], [0, $max]],
];
foreach ($pagingCases as $name => [$request, $expected]) {
    same($expected, Pt_Commons_DataTable::paging($request), "paging: $name");
}
same([0, 50], Pt_Commons_DataTable::paging(['iDisplayStart' => '0', 'iDisplayLength' => '-1'], 50), 'paging: a caller can set a smaller cap');

// ---- order -----------------------------------------------------------------

$orderColumns = ['p.unique_identifier', null, "DATE_FORMAT(s.shipment_date, '%d-%b-%Y')", 'p.status'];
$orderSql = static fn (array $request): array => array_map('strval', Pt_Commons_DataTable::order($request, $orderColumns));

same([], $orderSql([]), 'order: nothing when the request does not sort');
same(['p.unique_identifier ASC'], $orderSql([
    'iSortCol_0' => '0', 'iSortingCols' => '1', 'bSortable_0' => 'true', 'sSortDir_0' => 'asc',
]), 'order: one column ascending');
same(['p.status DESC', 'p.unique_identifier ASC'], $orderSql([
    'iSortCol_0' => '3', 'iSortCol_1' => '0', 'iSortingCols' => '2',
    'bSortable_0' => 'true', 'bSortable_3' => 'true', 'sSortDir_0' => 'desc', 'sSortDir_1' => 'asc',
]), 'order: two columns keep their order');
same(["DATE_FORMAT(s.shipment_date, '%d-%b-%Y') DESC"], $orderSql([
    'iSortCol_0' => '2', 'iSortingCols' => '1', 'bSortable_2' => 'true', 'sSortDir_0' => 'DESC',
]), 'order: an expression column is kept as written');
same(['p.status ASC'], $orderSql([
    'iSortCol_0' => '3', 'iSortingCols' => '1', 'bSortable_3' => 'true', 'sSortDir_0' => 'desc; DROP TABLE participant',
]), 'order: an injected direction becomes ASC');
same([], $orderSql([
    'iSortCol_0' => '99', 'iSortingCols' => '1', 'bSortable_99' => 'true', 'sSortDir_0' => 'asc',
]), 'order: an index outside the list is skipped');
same([], $orderSql([
    'iSortCol_0' => '1', 'iSortingCols' => '1', 'bSortable_1' => 'true', 'sSortDir_0' => 'asc',
]), 'order: a null column cannot be sorted');
same([], $orderSql([
    'iSortCol_0' => '0', 'iSortingCols' => '1', 'bSortable_0' => 'false', 'sSortDir_0' => 'asc',
]), 'order: a column the grid marks unsortable is skipped');
same([], $orderSql([
    'iSortCol_0' => '0 OR 1=1', 'iSortingCols' => '1', 'bSortable_0' => 'true',
]), 'order: a non-numeric index is skipped');
same(['p.unique_identifier ASC'], $orderSql([
    'iSortCol_0' => '0', 'iSortingCols' => '100000000', 'bSortable_0' => 'true',
]), 'order: a huge iSortingCols is bounded by the column list');
same(['CONCAT(p.first_name, p.last_name) DESC'], array_map('strval', Pt_Commons_DataTable::order([
    'iSortCol_0' => '0', 'iSortingCols' => '1', 'bSortable_0' => 'true', 'sSortDir_0' => 'desc',
], [new Zend_Db_Expr('CONCAT(p.first_name, p.last_name)')])), 'order: a Zend_Db_Expr column is sorted');
same([], Pt_Commons_DataTable::order([
    'iSortCol_0' => '0', 'iSortingCols' => '1', 'bSortable_0' => 'true',
], [new Zend_Db_Expr(' ')]), 'order: an empty Zend_Db_Expr column cannot be sorted');

// ---- escapeLike / likeContains ---------------------------------------------

same('50\\%', Pt_Commons_DataTable::escapeLike('50%'), 'escapeLike: percent');
same('a\\_b', Pt_Commons_DataTable::escapeLike('a_b'), 'escapeLike: underscore');
same('c:\\\\x', Pt_Commons_DataTable::escapeLike('c:\\x'), 'escapeLike: backslash');
same("'%O\\'Brien%'", Pt_Commons_DataTable::likeContains($db, "O'Brien"), 'likeContains: quotes are escaped');
same("'%\\\\_%'", Pt_Commons_DataTable::likeContains($db, '_'), 'likeContains: _ matches only itself');

// ---- searchWhere -----------------------------------------------------------

$columns = ['p.unique_identifier', 'p.institute_name', null, 'p.status'];

same(null, Pt_Commons_DataTable::searchWhere($db, [], $columns), 'search: nothing when nothing is searched');
same(null, Pt_Commons_DataTable::searchWhere($db, ['sSearch' => '   '], $columns), 'search: blank text is ignored');
same(null, Pt_Commons_DataTable::searchWhere($db, ['sSearch' => 'x'], [null, '']), 'search: no searchable columns');

same(
    "(p.unique_identifier LIKE '%lab%' OR p.institute_name LIKE '%lab%' OR p.status LIKE '%lab%')"
        . " AND (p.unique_identifier LIKE '%one%' OR p.institute_name LIKE '%one%' OR p.status LIKE '%one%')",
    Pt_Commons_DataTable::searchWhere($db, ['sSearch' => ' lab   one '], $columns),
    'search: each word must match some column'
);
same(
    "(p.unique_identifier LIKE '%lab one%' OR p.institute_name LIKE '%lab one%' OR p.status LIKE '%lab one%')",
    Pt_Commons_DataTable::searchWhere($db, ['sSearch' => 'lab one'], $columns, false),
    'search: without split the whole text is one term'
);
same(
    "(p.unique_identifier LIKE '%0%' OR p.institute_name LIKE '%0%' OR p.status LIKE '%0%')",
    Pt_Commons_DataTable::searchWhere($db, ['sSearch' => '0'], $columns),
    'search: "0" is a real search'
);
same(
    "(p.unique_identifier LIKE '%\\' OR 1=1 --%' OR p.institute_name LIKE '%\\' OR 1=1 --%' OR p.status LIKE '%\\' OR 1=1 --%')",
    Pt_Commons_DataTable::searchWhere($db, ['sSearch' => "' OR 1=1 -- "], [$columns[0], $columns[1], $columns[3]], false),
    'search: an injected quote stays inside the literal'
);

$many = implode(' ', array_map(static fn (int $n): string => "w$n", range(1, 50)));
$where = Pt_Commons_DataTable::searchWhere($db, ['sSearch' => $many], ['c']);
same(Pt_Commons_DataTable::MAX_SEARCH_TERMS, substr_count((string) $where, 'LIKE'), 'search: only the first words are used');
same(1, substr_count((string) Pt_Commons_DataTable::searchWhere($db, ['sSearch' => 'a a a a'], ['c']), 'LIKE'), 'search: repeated words count once');

$long = str_repeat('x', 5000);
$where = (string) Pt_Commons_DataTable::searchWhere($db, ['sSearch' => $long], ['c']);
check(strlen($where) < Pt_Commons_DataTable::MAX_SEARCH_LENGTH + 30, 'search: long text is clipped');

same(
    "p.status LIKE '%active%'",
    Pt_Commons_DataTable::searchWhere($db, ['bSearchable_3' => 'true', 'sSearch_3' => 'active'], $columns),
    'search: per-column search uses the grid column index'
);
same(
    null,
    Pt_Commons_DataTable::searchWhere($db, ['bSearchable_2' => 'true', 'sSearch_2' => 'x'], $columns),
    'search: per-column search on a null column is ignored'
);
same(
    null,
    Pt_Commons_DataTable::searchWhere($db, ['bSearchable_3' => 'false', 'sSearch_3' => 'active'], $columns),
    'search: per-column search needs bSearchable'
);
same(
    "(p.status LIKE '%a%') AND p.status LIKE '%b%'",
    Pt_Commons_DataTable::searchWhere($db, ['sSearch' => 'a', 'bSearchable_0' => 'true', 'sSearch_0' => 'b'], ['p.status']),
    'search: global and per-column searches combine with AND'
);
same(null, Pt_Commons_DataTable::searchWhere($db, ['sSearch' => ['x'], 'bSearchable_0' => 'true', 'sSearch_0' => ['y']], ['c']), 'search: array values are ignored');
same(
    "(CONCAT_WS(' ', p.first_name, p.last_name) LIKE '%ann%' OR p.status LIKE '%ann%') AND CONCAT_WS(' ', p.first_name, p.last_name) LIKE '%b%'",
    Pt_Commons_DataTable::searchWhere($db, ['sSearch' => 'ann', 'bSearchable_0' => 'true', 'sSearch_0' => 'b'], [new Zend_Db_Expr("CONCAT_WS(' ', p.first_name, p.last_name)"), 'p.status']),
    'search: a Zend_Db_Expr column is searched'
);
same(
    "(p.unique_identifier LIKE '%in%' OR c.iso_name LIKE '%in%' OR p.state LIKE '%in%') AND (c.iso_name LIKE '%India Karnataka%' OR p.state LIKE '%India Karnataka%')",
    Pt_Commons_DataTable::searchWhere($db, ['sSearch' => 'in', 'bSearchable_1' => 'true', 'sSearch_1' => 'India Karnataka'], ['p.unique_identifier', ['c.iso_name', 'p.state']]),
    'search: a column of several fields matches when any one field contains the text'
);
same(
    "p.state LIKE '%x%'",
    Pt_Commons_DataTable::searchWhere($db, ['bSearchable_0' => 'true', 'sSearch_0' => 'x'], [[null, 'p.state', '']]),
    'search: empty fields in a column list are dropped'
);
same(null, Pt_Commons_DataTable::searchWhere($db, ['sSearch' => 'x'], [[null, ' ']]), 'search: a column list with no fields is not searchable');
same([], Pt_Commons_DataTable::order([
    'iSortCol_0' => '0', 'iSortingCols' => '1', 'bSortable_0' => 'true',
], [['p.state', 'p.district']]), 'order: a column list cannot be sorted');

// ---- apply (whole query) ---------------------------------------------------

$select = $db->select()->from(['p' => 'participant'], ['participant_id']);
Pt_Commons_DataTable::apply($select, [
    'sSearch' => 'lab',
    'iSortCol_0' => '1', 'iSortingCols' => '1', 'bSortable_1' => 'true', 'sSortDir_0' => 'desc',
    'iDisplayStart' => '40', 'iDisplayLength' => '20',
], ['p.unique_identifier', 'p.institute_name']);
same(
    "SELECT `p`.`participant_id` FROM `participant` AS `p` WHERE ((p.unique_identifier LIKE '%lab%' OR p.institute_name LIKE '%lab%')) ORDER BY p.institute_name DESC LIMIT 40,20",
    $sql($select),
    'apply: search, order and page together'
);

$select = $db->select()->from(['p' => 'participant'], ['participant_id'])->where('p.status = ?', 'active');
Pt_Commons_DataTable::apply($select, [
    'sSearch' => 'lab',
    'iSortCol_0' => '0', 'iSortingCols' => '1', 'bSortable_0' => 'true', 'sSortDir_0' => 'asc',
], ['p.unique_identifier'], ["DATE_FORMAT(p.created_on, '%Y')"]);
same(
    "SELECT `p`.`participant_id` FROM `participant` AS `p` WHERE (p.status = 'active') AND ((p.unique_identifier LIKE '%lab%')) ORDER BY DATE_FORMAT(p.created_on, '%Y') ASC",
    $sql($select),
    'apply: keeps existing WHERE, uses separate order columns, no LIMIT without paging'
);

$select = $db->select()->from(['h' => 'login_history'], ['id']);
Pt_Commons_DataTable::applyOrder($select, [], ['h.id'], 'h.login_attempted_datetime DESC');
same('SELECT `h`.`id` FROM `login_history` AS `h` ORDER BY h.login_attempted_datetime DESC', $sql($select), 'applyOrder: uses the default when the request does not sort');

$select = $db->select()->from(['h' => 'login_history'], ['id']);
Pt_Commons_DataTable::applyOrder($select, ['iSortCol_0' => '0', 'iSortingCols' => '1', 'bSortable_0' => 'true', 'sSortDir_0' => 'asc'], ['h.id'], 'h.login_attempted_datetime DESC');
same('SELECT `h`.`id` FROM `login_history` AS `h` ORDER BY h.id ASC', $sql($select), 'applyOrder: the request sort replaces the default');

// ---- countRows -------------------------------------------------------------

// Runs countRows() on the test adapter and returns [count, the SQL it ran].
// The fake result has 3 rows, each with dt_rows = 7. The database-count path
// reads 7. The fallback path counts the 3 rows.
$count = static function (Zend_Db_Select $select) use ($db): array {
    $db->appendStatementToStack(Zend_Test_DbStatement::createSelectStatement(array_fill(0, 3, ['dt_rows' => '7'])));
    $rows = Pt_Commons_DataTable::countRows($select);
    $query = $db->getProfiler()->getLastQueryProfile();

    return [$rows, preg_replace('/\s+/', ' ', trim($query === false ? '' : $query->getQuery()))];
};

$select = $db->select()->from(['p' => 'participant'])
    ->joinLeft(['c' => 'countries'], "c.id = p.country")
    ->where("p.status = 'active'")
    ->order('p.first_name')
    ->limit(10, 20);
same(
    [7, "SELECT COUNT(*) AS `dt_rows` FROM (SELECT 1 AS `dt_one` FROM `participant` AS `p` LEFT JOIN `countries` AS `c` ON c.id = p.country WHERE (p.status = 'active')) AS `dt_count`"],
    $count($select),
    'countRows: drops order, limit and the clashing * columns'
);
same(' LIMIT 20,10', substr($sql($select), -12), 'countRows: leaves the original query alone');

$select = $db->select()->from(['t' => 'testkit'], ['TestKitName_ID'])->group('t.TestKitName_ID');
same(
    [7, 'SELECT COUNT(*) AS `dt_rows` FROM (SELECT 1 AS `dt_one` FROM `testkit` AS `t` GROUP BY `t`.`TestKitName_ID`) AS `dt_count`'],
    $count($select),
    'countRows: counts groups, not rows'
);

$select = $db->select()->from(['s' => 'shipment'], ['scheme_type', 'n' => new Zend_Db_Expr('COUNT(*)')])->group('s.scheme_type');
same(
    [7, 'SELECT COUNT(*) AS `dt_rows` FROM (SELECT 1 AS `dt_one` FROM `shipment` AS `s` GROUP BY `s`.`scheme_type`) AS `dt_count`'],
    $count($select),
    'countRows: an aggregate column with GROUP BY a plain column keeps the database count'
);

// Each of these needs its columns, so countRows() runs the query without LIMIT and counts the rows.
$fallbacks = [
    'DISTINCT' => $db->select()->distinct()->from(['p' => 'participant'], ['country'])->limit(5),
    'HAVING' => $db->select()->from(['s' => 'shipment'], ['n' => new Zend_Db_Expr('COUNT(*)')])->group('s.scheme_type')->having('n > 1'),
    'GROUP BY an alias' => $db->select()->from(['v' => 'vals'], ['bucket' => new Zend_Db_Expr('FLOOR(v.val / 10)')])->group('bucket'),
    'GROUP BY a position' => $db->select()->from(['v' => 'vals'], ['val'])->group(new Zend_Db_Expr('1')),
    'an aggregate without GROUP BY' => $db->select()->from(['v' => 'vals'], ['n' => new Zend_Db_Expr('COUNT(*)')]),
    'bound parameters' => $db->select()->from(['v' => 'vals'], ['label' => new Zend_Db_Expr(':label')])->bind([':label' => 'x']),
    'a UNION' => $db->select()->union([$db->select()->from('a', ['id']), $db->select()->from('b', ['id'])]),
    'an aggregate the old regex missed' => $db->select()->from(['v' => 'vals'], ['sd' => new Zend_Db_Expr('STDDEV_POP(v.val)')]),
    'GROUP BY an expression on an alias' => $db->select()->from(['v' => 'vals'], ['bucket' => new Zend_Db_Expr('FLOOR(v.val / 10)')])->group(new Zend_Db_Expr('bucket + 0')),
];
foreach ($fallbacks as $name => $select) {
    [$rows, $ran] = $count($select);
    same(3, $rows, "countRows: $name counts the rows the query returns");
    check(!str_contains($ran, 'dt_count') && !str_contains($ran, 'LIMIT'), "countRows: $name runs the query as written, without LIMIT\n  ran: $ran");
}

if (failures() > 0) {
    fwrite(STDERR, failures() . " DataTable check(s) failed.\n");
    exit(1);
}
echo "DataTable checks passed.\n";
