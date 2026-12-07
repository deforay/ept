<?php

/**
 * Builds the paging, sorting and search parts of a server-side DataTables
 * query from the legacy request parameters (iDisplayStart, iSortCol_0,
 * sSearch and so on).
 *
 * Every grid endpoint should use this class instead of reading those
 * parameters itself. Request values never reach the SQL as written:
 * - Offset and page size become integers, and the page size is capped.
 * - Sorting accepts only columns from the list the caller passes in, and
 *   only ASC or DESC.
 * - Search text is quoted, and % and _ in it match only themselves.
 *
 * The column lists come from code, never from the request. They may hold
 * SQL expressions such as "DATE_FORMAT(s.shipment_date, '%d-%b-%Y')".
 */
final class Pt_Commons_DataTable
{
    /** The largest page a grid may ask for. Matches the biggest lengthMenu option in main.js.php. */
    public const MAX_PAGE_LENGTH = 500;

    /** Words of the global search box used. Later words are ignored. */
    public const MAX_SEARCH_TERMS = 10;

    /** Characters of any one search value used. The rest is ignored. */
    public const MAX_SEARCH_LENGTH = 200;

    /**
     * The offset and page size for the request, as ints.
     *
     * Both are null when the request has no paging parameters. That happens
     * only when server code calls a grid query for every row, such as an
     * export. A page size of -1 ("All"), 0, a non-number or anything over
     * $maxLength gives $maxLength.
     *
     * @return array{0: ?int, 1: ?int} [offset, limit]
     */
    public static function paging(array $request, int $maxLength = self::MAX_PAGE_LENGTH): array
    {
        if (!isset($request['iDisplayStart'], $request['iDisplayLength'])) {
            return [null, null];
        }

        $offset = is_numeric($request['iDisplayStart']) ? max(0, (int) $request['iDisplayStart']) : 0;
        $length = is_numeric($request['iDisplayLength']) ? (int) $request['iDisplayLength'] : 0;
        if ($length <= 0 || $length > $maxLength) {
            $length = $maxLength;
        }

        return [$offset, $length];
    }

    /**
     * The ORDER BY terms for the request, one Zend_Db_Expr per sorted column.
     *
     * $orderColumns maps the grid's column index to its SQL column, a string
     * or a Zend_Db_Expr. A null or empty entry marks a column that cannot be
     * sorted. Indexes that are not
     * in the list, and columns the request does not mark bSortable, are
     * skipped.
     *
     * @param array<int, string|Zend_Db_Expr|null> $orderColumns
     * @return list<Zend_Db_Expr>
     */
    public static function order(array $request, array $orderColumns): array
    {
        if (!isset($request['iSortCol_0'])) {
            return [];
        }

        $order = [];
        $sortingCols = min(self::intParam($request, 'iSortingCols'), count($orderColumns));

        for ($i = 0; $i < $sortingCols; $i++) {
            if (!isset($request['iSortCol_' . $i]) || !is_numeric($request['iSortCol_' . $i])) {
                continue;
            }

            $columnIndex = (int) $request['iSortCol_' . $i];
            $column = self::columnSql($orderColumns[$columnIndex] ?? null);
            if ($column === null) {
                continue;
            }

            if (($request['bSortable_' . $columnIndex] ?? null) !== 'true') {
                continue;
            }

            $direction = Pt_Commons_General::sanitizeSortDirection(self::stringParam($request, 'sSortDir_' . $i));
            $order[] = new Zend_Db_Expr($column . ' ' . $direction);
        }

        return $order;
    }

    /**
     * The WHERE condition for the global search box and the per-column
     * searches, as quoted SQL, or null when nothing is searched.
     *
     * With $split, each word of the search box must match at least one
     * column. Without it, the whole text must match one column. Per-column
     * searches (sSearch_N) apply to $columns[N] when the request marks it
     * bSearchable_N. A column is a string or a Zend_Db_Expr. A list of them
     * makes one grid column that shows several fields: the text matches when
     * any one field contains it. A null or empty entry marks a column that
     * cannot be searched.
     *
     * @param array<int, string|Zend_Db_Expr|list<string|Zend_Db_Expr>|null> $columns
     */
    public static function searchWhere(Zend_Db_Adapter_Abstract $db, array $request, array $columns, bool $split = true): ?string
    {
        // Each grid column becomes the list of SQL fields it searches.
        $searchable = [];
        foreach ($columns as $i => $column) {
            $fields = array_values(array_filter(array_map(self::columnSql(...), is_array($column) ? $column : [$column]), static fn (?string $field): bool => $field !== null));
            if ($fields !== []) {
                $searchable[$i] = $fields;
            }
        }
        if ($searchable === []) {
            return null;
        }

        $match = static fn (array $fields, string $like): string => implode(' OR ', array_map(static fn (string $field): string => $field . ' LIKE ' . $like, $fields));
        $clauses = [];

        foreach (self::searchTerms(self::stringParam($request, 'sSearch'), $split) as $term) {
            $like = self::likeContains($db, $term);
            $clauses[] = '(' . implode(' OR ', array_map(static fn (array $fields): string => $match($fields, $like), $searchable)) . ')';
        }

        foreach ($searchable as $i => $fields) {
            if (($request['bSearchable_' . $i] ?? null) !== 'true') {
                continue;
            }
            $value = self::clip(self::stringParam($request, 'sSearch_' . $i));
            if ($value !== '') {
                $clause = $match($fields, self::likeContains($db, $value));
                $clauses[] = count($fields) > 1 ? '(' . $clause . ')' : $clause;
            }
        }

        return $clauses === [] ? null : implode(' AND ', $clauses);
    }

    /**
     * A quoted '%value%' literal that matches $value anywhere in a column.
     * The % and _ wildcards in $value are escaped, so they match only themselves.
     */
    public static function likeContains(Zend_Db_Adapter_Abstract $db, string $value): string
    {
        return $db->quote('%' . self::escapeLike($value) . '%');
    }

    /** Escapes the LIKE wildcards % and _, and the escape character itself. */
    public static function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    /** Applies the request's search, sorting and paging to $select. */
    public static function apply(Zend_Db_Select $select, array $request, array $searchColumns, ?array $orderColumns = null, bool $split = true): Zend_Db_Select
    {
        self::applySearch($select, $request, $searchColumns, $split);
        self::applyOrder($select, $request, $orderColumns ?? $searchColumns);
        self::applyPaging($select, $request);

        return $select;
    }

    /**
     * The number of rows $select returns, ignoring its LIMIT.
     *
     * Use it for iTotalDisplayRecords. When the selected columns do not
     * change the row count, the database counts the rows: the columns become
     * a constant inside SELECT COUNT(*) FROM (...). This counts groups
     * correctly and avoids clashes between joined tables that share a column
     * name. Otherwise $select runs without its LIMIT and its rows are counted
     * here, which is always correct but fetches every row.
     */
    public static function countRows(Zend_Db_Select $select): int
    {
        $db = $select->getAdapter();

        if (!self::columnsAreDroppable($select)) {
            $all = (clone $select)
                ->reset(Zend_Db_Select::LIMIT_COUNT)
                ->reset(Zend_Db_Select::LIMIT_OFFSET);

            return count($db->fetchAll($all, $select->getBind()));
        }

        $inner = (clone $select)
            ->reset(Zend_Db_Select::ORDER)
            ->reset(Zend_Db_Select::LIMIT_COUNT)
            ->reset(Zend_Db_Select::LIMIT_OFFSET)
            ->reset(Zend_Db_Select::COLUMNS)
            ->columns(['dt_one' => new Zend_Db_Expr('1')]);
        $count = $db->select()->from(['dt_count' => $inner], ['dt_rows' => new Zend_Db_Expr('COUNT(*)')]);

        return (int) $db->fetchOne($count);
    }

    /**
     * Whether $select returns the same number of rows with its columns
     * replaced by a constant and its ORDER BY removed. The check is strict:
     * any doubt sends countRows() to the row-counting fallback. It is false
     * when:
     * - The query is a UNION, which has no single FROM to select from.
     * - DISTINCT or HAVING depends on the columns.
     * - A GROUP BY entry is not a plain column such as p.participant_id. A
     *   column alias or a position such as 1 counts as not plain.
     * - There is no GROUP BY and a column is an expression. An aggregate
     *   such as COUNT(*) or STDDEV_POP(x) makes the result one row.
     * - The query has bound parameters, which may sit in the dropped columns
     *   or ORDER BY.
     */
    private static function columnsAreDroppable(Zend_Db_Select $select): bool
    {
        if (
            $select->getPart(Zend_Db_Select::UNION) !== []
            || $select->getBind() !== []
            || $select->getPart(Zend_Db_Select::DISTINCT)
            || $select->getPart(Zend_Db_Select::HAVING) !== []
        ) {
            return false;
        }

        $aliases = [];
        $hasExpression = false;
        foreach ($select->getPart(Zend_Db_Select::COLUMNS) as $part) {
            [, $column, $alias] = $part;
            if (is_string($alias) && $alias !== '') {
                $aliases[strtolower($alias)] = true;
            }
            if ($column instanceof Zend_Db_Expr || str_contains((string) $column, '(')) {
                $hasExpression = true;
            }
        }

        $group = $select->getPart(Zend_Db_Select::GROUP);
        if ($group === []) {
            return !$hasExpression;
        }
        foreach ($group as $term) {
            $term = trim((string) $term);
            if (!preg_match('/^`?\w+`?(\.`?\w+`?)?$/', $term) || ctype_digit($term)) {
                return false;
            }
            if (isset($aliases[strtolower(trim($term, '`'))])) {
                return false;
            }
        }

        return true;
    }

    /** Adds the request's search condition to $select, if there is one. */
    public static function applySearch(Zend_Db_Select $select, array $request, array $columns, bool $split = true): Zend_Db_Select
    {
        $where = self::searchWhere($select->getAdapter(), $request, $columns, $split);
        if ($where !== null) {
            $select->where($where);
        }

        return $select;
    }

    /**
     * Adds the request's sort order to $select. If the request sorts by no
     * column, adds $default instead, such as "created_on DESC".
     */
    public static function applyOrder(Zend_Db_Select $select, array $request, array $orderColumns, ?string $default = null): Zend_Db_Select
    {
        $order = self::order($request, $orderColumns);
        if ($order === [] && $default !== null) {
            $order = [new Zend_Db_Expr($default)];
        }
        if ($order !== []) {
            $select->order($order);
        }

        return $select;
    }

    /** Adds the request's page to $select, if the request asks for one. */
    public static function applyPaging(Zend_Db_Select $select, array $request, int $maxLength = self::MAX_PAGE_LENGTH): Zend_Db_Select
    {
        [$offset, $limit] = self::paging($request, $maxLength);
        if ($limit !== null) {
            $select->limit($limit, $offset);
        }

        return $select;
    }

    /** @return list<string> */
    private static function searchTerms(string $text, bool $split): array
    {
        $text = trim(self::clip($text));
        if ($text === '') {
            return [];
        }
        if (!$split) {
            return [$text];
        }

        $terms = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_unique($terms)), 0, self::MAX_SEARCH_TERMS);
    }

    private static function clip(string $value): string
    {
        return mb_substr($value, 0, self::MAX_SEARCH_LENGTH);
    }

    // A request value as a string. Arrays (sSearch[]=x) count as empty.
    private static function stringParam(array $request, string $key): string
    {
        $value = $request[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /** The SQL of a grid column, or null when the column is empty or not a column. */
    private static function columnSql(mixed $column): ?string
    {
        if ($column instanceof Zend_Db_Expr) {
            $column = (string) $column;
        }

        return is_string($column) && trim($column) !== '' ? $column : null;
    }

    private static function intParam(array $request, string $key): int
    {
        $value = $request[$key] ?? 0;

        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}
