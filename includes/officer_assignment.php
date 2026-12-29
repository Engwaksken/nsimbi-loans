<?php
declare(strict_types=1);

/**
 * Loan officers own clients by district.
 *
 * A client who named a referring officer at sign-up (customers.referred_by,
 * Officer Referrals) belongs to that officer while they are an active loan
 * officer. Everyone else follows the district rules.
 *
 * Rules (Loans > Loan Settings, stored in app_settings 'officer_district_rules'):
 *   {"districts": {"Mbarara": 12}, "default": 15}
 * A client in a listed district goes to that officer; everyone else goes to
 * the default officer. The district comes from the client's district field,
 * or a known district found in their address (includes/districts.php).
 *
 * Each client (customers, members, startups, organisations) has
 * assigned_officer_id, and each loan has loan.assigned_officer_id = the
 * client's officer. Loan officers (role 2) see their own clients and loans,
 * plus any client categories and districts an administrator has granted
 * (Roles & Permissions). Administrators see everything.
 */

require_once __DIR__ . '/loan_offers.php';   // app_setting_get/set
require_once __DIR__ . '/loan_workflow.php';  // loan_table_has_column, loan_resolve_client_type
require_once __DIR__ . '/districts.php';
require_once __DIR__ . '/organisations.php';

const OFFICER_ROLE = 2;
const OFFICER_CLIENT_TABLES = [
    'customer'     => 'customers',
    'member'       => 'members',
    'startup'      => 'startups',
    'organisation' => 'organisations',
];

/* ---------------------------------------------------------------------------
 | Schema
 * ------------------------------------------------------------------------- */

function officer_assignment_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    organisations_ensure_table($conn);
    foreach (OFFICER_CLIENT_TABLES as $table) {
        try {
            $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE 'assigned_officer_id'");
            if ($res && $res->num_rows === 0) {
                $conn->query("ALTER TABLE `{$table}` ADD COLUMN assigned_officer_id INT NULL, ADD KEY idx_{$table}_officer (assigned_officer_id)");
            }
        } catch (Throwable $e) {
            error_log("Adding {$table}.assigned_officer_id failed: " . $e->getMessage());
        }
    }
}

/* ---------------------------------------------------------------------------
 | Rules
 * ------------------------------------------------------------------------- */

/** @return array{districts: array<string,int>, default: int} */
function officer_rules(mysqli $conn): array
{
    $raw = json_decode(app_setting_get($conn, 'officer_district_rules', ''), true);
    $rules = ['districts' => [], 'default' => 0];
    if (is_array($raw)) {
        foreach ((array)($raw['districts'] ?? []) as $district => $officerId) {
            $name = location_district((string)$district);
            if ($name !== '' && (int)$officerId > 0) {
                $rules['districts'][$name] = (int)$officerId;
            }
        }
        $rules['default'] = max(0, (int)($raw['default'] ?? 0));
    }
    return $rules;
}

function officer_rules_configured(array $rules): bool
{
    return $rules['default'] > 0 || $rules['districts'];
}

function officer_rules_save(mysqli $conn, array $rules, int $actorId): void
{
    app_setting_set($conn, 'officer_district_rules', (string)json_encode([
        'districts' => (object)$rules['districts'],
        'default'   => (int)$rules['default'],
    ]), $actorId);
}

/** Active loan officers: [id => 'First Last']. */
function officer_list(mysqli $conn): array
{
    $statusSql = loan_table_has_column($conn, 'user', 'status') ? ' AND COALESCE(status, 1) = 1' : '';
    $result = $conn->query('SELECT id, fname, lname FROM user WHERE role = ' . OFFICER_ROLE . $statusSql . ' ORDER BY fname, lname');
    $list = [];
    while ($result && ($row = $result->fetch_assoc())) {
        $list[(int)$row['id']] = trim((string)$row['fname'] . ' ' . (string)$row['lname']) ?: 'Officer #' . $row['id'];
    }
    return $list;
}

/** Officer id by full name (case-insensitive), 0 when none or more than one match. */
function officer_find_by_name(mysqli $conn, string $fullName): int
{
    $want = strtolower(preg_replace('/\s+/', ' ', trim($fullName)));
    $found = [];
    foreach (officer_list($conn) as $id => $name) {
        if (strtolower(preg_replace('/\s+/', ' ', $name)) === $want) {
            $found[] = $id;
        }
    }
    return count($found) === 1 ? $found[0] : 0;
}

/**
 * Officer for a client row (from officer_client_rows): their referring
 * officer while active, otherwise the district rules.
 */
function officer_for_client_row(mysqli $conn, array $rules, array $row): int
{
    static $active = null;
    $active ??= officer_list($conn);
    $referrer = (int)($row['referred_by'] ?? 0);
    if ($referrer > 0 && isset($active[$referrer])) {
        return $referrer;
    }
    return officer_for_place($rules, (string)$row['district'], (string)$row['location']);
}

/** Officer for a place under the rules (0 when no rule applies). */
function officer_for_place(array $rules, string $district, string $location = ''): int
{
    $name = location_district($district, $location);
    if ($name !== '' && isset($rules['districts'][$name])) {
        return $rules['districts'][$name];
    }
    return $rules['default'];
}

/* ---------------------------------------------------------------------------
 | Clients and loans
 * ------------------------------------------------------------------------- */

/** Rows of one client table with their place: [id, district, location, assigned_officer_id]. */
function officer_client_rows(mysqli $conn, string $kind, string $where = '1 = 1', int $limit = 0): array
{
    // Before the columns exist (first run), treat everyone as unassigned.
    $officerCol = officer_has_column($conn, $kind) ? 'assigned_officer_id' : 'NULL AS assigned_officer_id';
    if (!officer_has_column($conn, $kind)) {
        $where = str_replace(['(assigned_officer_id IS NULL OR assigned_officer_id = 0)'], ['1 = 1'], $where);
    }
    $referredCol = $kind === 'customer' && loan_table_has_column($conn, 'customers', 'referred_by')
        ? 'referred_by' : 'NULL AS referred_by';
    $sql = match ($kind) {
        'customer'     => "SELECT user_id AS id, COALESCE(district, '') AS district, COALESCE(location, '') AS location, {$officerCol}, {$referredCol} FROM customers",
        'member'       => "SELECT user_id AS id, '' AS district, COALESCE(home_address, '') AS location, {$officerCol}, NULL AS referred_by FROM members",
        'startup'      => "SELECT id, '' AS district, COALESCE(company_location, '') AS location, {$officerCol}, NULL AS referred_by FROM startups",
        'organisation' => "SELECT id, '' AS district, COALESCE(company_location, '') AS location, {$officerCol}, NULL AS referred_by FROM organisations",
    };
    $sql .= ' WHERE ' . $where . ($limit > 0 ? ' LIMIT ' . $limit : '');
    try {
        $result = $conn->query($sql);
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    } catch (Throwable $e) {
        error_log("officer_client_rows({$kind}) failed: " . $e->getMessage());
        return [];
    }
}

/** Whether this client table has assigned_officer_id yet. */
function officer_has_column(mysqli $conn, string $kind): bool
{
    static $known = [];
    if (!isset($known[$kind])) {
        try {
            $res = $conn->query('SHOW COLUMNS FROM `' . OFFICER_CLIENT_TABLES[$kind] . "` LIKE 'assigned_officer_id'");
            $known[$kind] = $res && $res->num_rows > 0;
        } catch (Throwable $e) {
            return false;
        }
        if (!$known[$kind]) {
            unset($known[$kind]); // look again: the column may be added later this request
            return false;
        }
    }
    return true;
}

function officer_set_client(mysqli $conn, string $kind, int $clientId, int $officerId): void
{
    if (!officer_has_column($conn, $kind)) {
        return;
    }
    $table = OFFICER_CLIENT_TABLES[$kind];
    $key = in_array($kind, ['customer', 'member'], true) ? 'user_id' : 'id';
    $stmt = $conn->prepare("UPDATE `{$table}` SET assigned_officer_id = ? WHERE {$key} = ?");
    $stmt->bind_param('ii', $officerId, $clientId);
    $stmt->execute();
    $stmt->close();
}

/** Which client a loan belongs to: [kind, id] (kind '' when unknown). */
function officer_loan_client(mysqli $conn, array $loan): array
{
    if ((int)($loan['organisation_id'] ?? 0) > 0) {
        return ['organisation', (int)$loan['organisation_id']];
    }
    $clientId = (int)($loan['client_id'] ?? 0);
    $type = strtolower(trim((string)($loan['client_type'] ?? '')));
    if (!in_array($type, ['customer', 'member', 'startup'], true)) {
        $type = loan_resolve_client_type($conn, $clientId);
    }
    if ($type === 'startup') {
        // Loans store startups.id, or startups.startup_id on older records.
        $stmt = $conn->prepare('SELECT id FROM startups WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $clientId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row && loan_table_has_column($conn, 'startups', 'startup_id')) {
            $stmt = $conn->prepare('SELECT id FROM startups WHERE startup_id = ? LIMIT 1');
            $stmt->bind_param('i', $clientId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
        return $row ? ['startup', (int)$row['id']] : ['', 0];
    }
    return in_array($type, ['customer', 'member'], true) ? [$type, $clientId] : ['', 0];
}

/** The client's officer, assigning one by the rules when missing. 0 when none applies. */
function officer_of_client(mysqli $conn, string $kind, int $clientId, ?array $rules = null): int
{
    if ($kind === '' || $clientId <= 0) {
        return 0;
    }
    $key = in_array($kind, ['customer', 'member'], true) ? 'user_id' : 'id';
    $rows = officer_client_rows($conn, $kind, "{$key} = " . $clientId, 1);
    if (!$rows) {
        return 0;
    }
    if ((int)$rows[0]['assigned_officer_id'] > 0) {
        return (int)$rows[0]['assigned_officer_id'];
    }
    $officerId = officer_for_client_row($conn, $rules ?? officer_rules($conn), $rows[0]);
    if ($officerId > 0) {
        officer_set_client($conn, $kind, $clientId, $officerId);
    }
    return $officerId;
}

/**
 * Assign a loan to its client's officer. Returns the officer id, or 0 when no
 * rule applies (the caller can then fall back to another method).
 */
function officer_assign_loan(mysqli $conn, int $loanId, bool $overwrite = false): int
{
    // No schema changes here: this runs inside loan transactions.
    $rules = officer_rules($conn);
    if (!officer_rules_configured($rules)) {
        return 0;
    }
    $stmt = $conn->prepare('SELECT * FROM loan WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $loan = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$loan) {
        return 0;
    }
    if (!$overwrite && (int)($loan['assigned_officer_id'] ?? 0) > 0) {
        return (int)$loan['assigned_officer_id'];
    }
    [$kind, $clientId] = officer_loan_client($conn, $loan);
    $officerId = officer_of_client($conn, $kind, $clientId, $rules) ?: $rules['default'];
    if ($officerId > 0) {
        $stmt = $conn->prepare('UPDATE loan SET assigned_officer_id = ? WHERE id = ?');
        $stmt->bind_param('ii', $officerId, $loanId);
        $stmt->execute();
        $stmt->close();
    }
    return $officerId;
}

/**
 * Assign clients and loans that have no officer yet (new sign-ups from any
 * route). With $overwrite every client and loan is reassigned by the rules.
 * @return array{clients: int, loans: int}
 */
function officer_sync(mysqli $conn, bool $overwrite = false): array
{
    officer_assignment_ensure_schema($conn);
    $rules = officer_rules($conn);
    $counts = ['clients' => 0, 'loans' => 0];
    if (!officer_rules_configured($rules)) {
        return $counts;
    }
    $where = $overwrite ? '1 = 1' : '(assigned_officer_id IS NULL OR assigned_officer_id = 0)';
    foreach (array_keys(OFFICER_CLIENT_TABLES) as $kind) {
        foreach (officer_client_rows($conn, $kind, $where, $overwrite ? 0 : 500) as $row) {
            $officerId = officer_for_client_row($conn, $rules, $row);
            if ($officerId > 0 && $officerId !== (int)$row['assigned_officer_id']) {
                officer_set_client($conn, $kind, (int)$row['id'], $officerId);
                $counts['clients']++;
            }
        }
    }
    $result = $conn->query('SELECT id FROM loan WHERE ' . ($overwrite ? '1 = 1' : '(assigned_officer_id IS NULL OR assigned_officer_id = 0)')
        . ($overwrite ? '' : ' LIMIT 500'));
    while ($result && ($row = $result->fetch_assoc())) {
        if (officer_assign_loan($conn, (int)$row['id'], $overwrite) > 0) {
            $counts['loans']++;
        }
    }
    return $counts;
}

/**
 * First setup: Mbarara to Ruth Musiimenta, every other district to Esther
 * Kayondo, then reassign every existing client and loan once. Skipped (and
 * left for Loan Settings) when either officer can't be found by name.
 */
function officer_assignment_bootstrap(mysqli $conn): void
{
    if (app_setting_get($conn, 'officer_assignment_bootstrap', '') !== '') {
        return;
    }
    $ruth = officer_find_by_name($conn, 'Ruth Musiimenta');
    $esther = officer_find_by_name($conn, 'Esther Kayondo');
    if ($ruth <= 0 || $esther <= 0) {
        app_setting_set($conn, 'officer_assignment_bootstrap', 'officers-not-found', 0);
        error_log('Officer assignment: Ruth Musiimenta or Esther Kayondo not found as a loan officer; set the rules in Loan Settings.');
        return;
    }
    if (!officer_rules_configured(officer_rules($conn))) {
        officer_rules_save($conn, ['districts' => ['Mbarara' => $ruth], 'default' => $esther], 0);
    }
    $counts = officer_sync($conn, true);
    app_setting_set($conn, 'officer_assignment_bootstrap', 'done ' . date('Y-m-d H:i') . " ({$counts['clients']} clients, {$counts['loans']} loans)", 0);
}

/**
 * Once: clients who named a referring officer are moved (with their loans)
 * to that officer. Later sign-ups get their referrer through officer_sync().
 */
function officer_apply_referrals_once(mysqli $conn): void
{
    if (app_setting_get($conn, 'officer_referral_assignment', '') !== '') {
        return;
    }
    officer_apply_referrals($conn);
}

/**
 * Move every client who named an active referring officer (and their loans)
 * to that officer. Safe to run again (Officer Referrals button).
 * @return array{clients: int, loans: int}
 */
function officer_apply_referrals(mysqli $conn): array
{
    if (!loan_table_has_column($conn, 'customers', 'referred_by') || !officer_has_column($conn, 'customer')) {
        return ['clients' => 0, 'loans' => 0];
    }
    $active = officer_list($conn);
    $moved = 0;
    $loans = 0;
    $result = $conn->query('SELECT user_id, referred_by FROM customers WHERE referred_by IS NOT NULL AND referred_by > 0');
    while ($result && ($row = $result->fetch_assoc())) {
        $officerId = (int)$row['referred_by'];
        $userId = (int)$row['user_id'];
        if (!isset($active[$officerId])) {
            continue;
        }
        officer_set_client($conn, 'customer', $userId, $officerId);
        // Their loans follow (officer_assign_loan resolves whose loan it is).
        $stmt = $conn->prepare('SELECT id FROM loan WHERE client_id = ? AND organisation_id IS NULL');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $ids = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
        $stmt->close();
        foreach ($ids as $loanId) {
            $loanRow = (array)$conn->query('SELECT * FROM loan WHERE id = ' . (int)$loanId)->fetch_assoc();
            [$kind, $ownerId] = officer_loan_client($conn, $loanRow);
            if ($kind === 'customer' && $ownerId === $userId && officer_assign_loan($conn, (int)$loanId, true) === $officerId) {
                $loans++;
            }
        }
        $moved++;
    }
    app_setting_set($conn, 'officer_referral_assignment', 'done ' . date('Y-m-d H:i') . " ({$moved} clients, {$loans} loans)", 0);
    return ['clients' => $moved, 'loans' => $loans];
}

/* ---------------------------------------------------------------------------
 | What a loan officer may see
 * ------------------------------------------------------------------------- */

/**
 * Per-request cache of officer_permissions(), keyed by user id. Reset with
 * officer_permissions_cache_clear() after the permissions are saved.
 *
 * @return array<int, array{categories: string[], all_districts: bool, districts: string[]}>
 */
function &officer_permissions_cache(): array
{
    static $cache = [];
    return $cache;
}

function officer_permissions_cache_clear(): void
{
    $cache =& officer_permissions_cache();
    $cache = [];
}

/** Per-officer scope configuration, stored without schema changes (cached per request). */
function officer_permissions(mysqli $conn, int $userId): array
{
    if ($userId <= 0) {
        return ['categories' => [], 'all_districts' => false, 'districts' => []];
    }
    $cache =& officer_permissions_cache();
    if (!isset($cache[$userId])) {
        $cache[$userId] = officer_permissions_load($conn, $userId);
    }
    return $cache[$userId];
}

/** Stored scope for one officer, before caching (see officer_permissions()). */
function officer_permissions_load(mysqli $conn, int $userId): array
{
    $empty = ['categories' => [], 'all_districts' => false, 'districts' => []];
    $all = json_decode(app_setting_get($conn, 'officer_client_permissions', '{}'), true);
    $p = is_array($all) && isset($all[$userId]) && is_array($all[$userId]) ? $all[$userId] : null;
    // Preserve previously granted all-client settings when the new setting has not been configured.
    if ($p === null) {
        $legacy = json_decode(app_setting_get($conn, 'officer_global_client_access', '[]'), true);
        if (is_array($legacy) && in_array($userId, array_map('intval', $legacy), true)) {
            return ['categories' => array_keys(OFFICER_CLIENT_TABLES), 'all_districts' => true, 'districts' => []];
        }
        return $empty;
    }
    $categories = array_values(array_intersect(array_keys(OFFICER_CLIENT_TABLES), array_map('strval', (array)($p['categories'] ?? []))));
    $districts = [];
    foreach ((array)($p['districts'] ?? []) as $district) {
        $name = location_district((string)$district);
        if ($name !== '') {
            $districts[] = $name;
        }
    }
    return ['categories' => $categories, 'all_districts' => !empty($p['all_districts']), 'districts' => array_values(array_unique($districts))];
}

/**
 * The mobile API has no web session. After it has verified an officer's token
 * it calls this with the officer's user id, so the scope helpers below apply
 * the same rules as the website. Pass 0 to clear.
 */
function officer_scope_set_api(int $officerId): void
{
    $GLOBALS['officer_api_scope_id'] = max(0, $officerId);
}

/** The signed-in officer's scope, or 0 for users who see everything. */
function officer_scope_id(): int
{
    $apiScope = (int)($GLOBALS['officer_api_scope_id'] ?? 0);
    if ($apiScope > 0) {
        return $apiScope;
    }
    if ((int)($_SESSION['role'] ?? 0) !== OFFICER_ROLE) {
        return 0;
    }
    return (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0);
}

/**
 * SQL to add to a WHERE on loans: '' or " AND (...)". A loan is in scope when
 * it is assigned to the officer, or it is of a permitted category (loan.client_type)
 * whose client is in a permitted district. A full grant (every category and
 * every district, including legacy grants) applies no restriction.
 */
function officer_loan_sql(string $alias = 'l'): string
{
    $id = officer_scope_id();
    if ($id <= 0) {
        return '';
    }
    global $conn;
    if (!$conn instanceof mysqli) {
        return " AND {$alias}.assigned_officer_id = {$id}";
    }
    $p = officer_permissions($conn, $id);
    if ($p['all_districts'] && count($p['categories']) === count(OFFICER_CLIENT_TABLES)) {
        return '';
    }
    $terms = [];
    foreach ($p['categories'] as $kind) {
        if (!$p['all_districts'] && !$p['districts']) {
            continue;
        }
        $terms[] = officer_loan_client_sql($conn, $kind, $alias, $p['all_districts'] ? null : $p['districts']);
    }
    return ' AND (' . $alias . ".assigned_officer_id = {$id}" . ($terms ? ' OR ' . implode(' OR ', $terms) : '') . ')';
}

/**
 * One permitted category as a loan predicate. The loan must be of this category
 * (loan.client_type, normalised as in officer_loan_client()), its client must
 * exist in the category's client table (matched by client_id), and, when
 * $districts is given, that client must be in one of them. client_id values
 * overlap across categories, so the type check is what stops a customer grant
 * exposing a startup loan, and the reverse.
 *
 * @param string[]|null $districts null for all districts
 */
function officer_loan_client_sql(mysqli $conn, string $kind, string $alias, ?array $districts): string
{
    $table = OFFICER_CLIENT_TABLES[$kind];
    $typeSql = "LOWER(TRIM(COALESCE({$alias}.client_type, ''))) = '{$kind}'";
    if ($kind === 'organisation') {
        // Organisation loans: client_type 'organisation', with client_id = organisations.id (or organisation_id).
        $guard = $typeSql;
        $link = "x.id = COALESCE({$alias}.organisation_id, {$alias}.client_id)";
    } else {
        // Organisation loans are never a person's loan (see officer_loan_client()).
        $guard = "{$alias}.organisation_id IS NULL AND {$typeSql}";
        if ($kind === 'startup') {
            // Loans store startups.id, or startups.startup_id on older records.
            $link = "x.id = {$alias}.client_id";
            if (loan_table_has_column($conn, 'startups', 'startup_id')) {
                $link = "(x.id = {$alias}.client_id OR x.startup_id = {$alias}.client_id)";
            }
        } else {
            $link = "x.user_id = {$alias}.client_id";
        }
    }
    $districtSql = $districts === null ? '' : ' AND ' . officer_district_predicate($conn, $kind, 'x', $districts);
    return "({$guard} AND EXISTS (SELECT 1 FROM `{$table}` x WHERE {$link}{$districtSql}))";
}

/**
 * SQL to add to a WHERE on a client table (customers/members/startups/organisations).
 * Returns '' when the officer has the category for every district, otherwise a
 * restriction to their own clients plus, for granted districts, the clients in them.
 *
 * $kind is the category (customer|member|startup|organisation). Pass it
 * explicitly wherever the alias is short or ambiguous (c, m, s, o, oc, ...).
 * When omitted it is inferred from the table name or a known alias.
 */
function officer_client_sql(string $alias, ?string $kind = null): string
{
    $id = officer_scope_id();
    if ($id <= 0) {
        return '';
    }
    global $conn;
    if (!$conn instanceof mysqli) {
        return " AND {$alias}.assigned_officer_id = {$id}";
    }
    if ($kind === null) {
        foreach (OFFICER_CLIENT_TABLES as $k => $table) {
            if ($alias === $table || preg_match('/(?:^|\.)' . preg_quote($table, '/') . '$/i', $alias)) {
                $kind = $k;
                break;
            }
        }
        // Known query aliases, by the table they select from.
        $map = ['c' => 'customer', 'customers' => 'customer', 'm' => 'member', 'members' => 'member', 's' => 'startup', 'startups' => 'startup', 'o' => 'organisation', 'organisations' => 'organisation', 'oc' => 'customer', 'om' => 'member', 'os' => 'startup'];
        $kind ??= $map[$alias] ?? null;
    }
    if ($kind === null || !isset(OFFICER_CLIENT_TABLES[$kind])) {
        return " AND {$alias}.assigned_officer_id = {$id}";
    }
    $p = officer_permissions($conn, $id);
    if (!in_array($kind, $p['categories'], true)) {
        return " AND {$alias}.assigned_officer_id = {$id}";
    }
    if ($p['all_districts']) {
        return ''; // this category is granted for every district: no restriction
    }
    $scope = "{$alias}.assigned_officer_id = {$id}";
    if (!$p['districts']) {
        return " AND {$scope}";
    }
    $predicate = officer_district_predicate($conn, $kind, $alias, $p['districts']);
    return ' AND (' . $scope . ' OR ((' . $alias . '.assigned_officer_id IS NULL OR ' . $alias . '.assigned_officer_id <> ' . $id . ') AND ' . $predicate . '))';
}

/**
 * Regex (no delimiters) matching a district name as a whole word in lowercased
 * text. Used both in PHP (preg_match with '/' delimiters) and in MySQL REGEXP.
 */
function officer_district_regex(string $district): string
{
    return '(^|[^a-z])' . preg_quote(strtolower(trim($district)), '/') . '([^a-z]|$)';
}

/**
 * SQL predicate for a client alias in a client table: the structured district
 * (customers only) equals a permitted district exactly, or the address/location
 * names one as a whole word. Matches officer_district_matches() in PHP.
 */
function officer_district_predicate(mysqli $conn, string $kind, string $alias, array $districts): string
{
    $dc = $kind === 'customer' ? "LOWER(TRIM(COALESCE({$alias}.district,'')))" : "''";
    $lc = match ($kind) { 'member' => "COALESCE({$alias}.home_address,'')", 'startup','organisation' => "COALESCE({$alias}.company_location,'')", default => "COALESCE({$alias}.location,'')" };
    $checks = [];
    foreach ($districts as $district) {
        $name = strtolower(trim((string)$district));
        if ($name === '') {
            continue;
        }
        // Regex metacharacters are escaped first (officer_district_regex), then the whole pattern is SQL-escaped.
        $exact = $conn->real_escape_string($name);
        $pattern = $conn->real_escape_string(officer_district_regex($name));
        $checks[] = "({$dc} = '{$exact}' OR LOWER({$lc}) REGEXP '{$pattern}')";
    }
    return $checks ? '(' . implode(' OR ', $checks) . ')' : '0 = 1';
}

/**
 * PHP twin of officer_district_predicate(): does this client fall in one of
 * the permitted districts? $district is the structured district (customers
 * only; '' for other kinds) and $location the address for the kind.
 *
 * @param string[] $districts
 */
function officer_district_matches(string $kind, string $district, string $location, array $districts): bool
{
    $structured = $kind === 'customer' ? strtolower(trim($district)) : '';
    $place = strtolower($location);
    foreach ($districts as $name) {
        $name = strtolower(trim((string)$name));
        if ($name === '') {
            continue;
        }
        if ($structured === $name) {
            return true;
        }
        if (preg_match('/' . officer_district_regex($name) . '/', $place) === 1) {
            return true;
        }
    }
    return false;
}

/**
 * Stop the page when a loan officer opens a loan that isn't theirs. A loan that
 * doesn't exist is not refused here: the page's own not-found handling applies.
 */
function officer_require_loan(mysqli $conn, int $loanId): void
{
    if (officer_scope_id() <= 0) {
        return;
    }
    $stmt = $conn->prepare('SELECT id FROM loan WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_assoc() !== null;
    $stmt->close();
    if ($exists && !officer_may_access_loan($conn, $loanId)) {
        officer_forbidden();
    }
}

/**
 * True for non-officers, or when the loan is in the signed-in officer's scope:
 * assigned to them, or granted by category and district (officer_loan_sql()).
 * Use this rather than comparing loan.assigned_officer_id with officer_scope_id().
 */
function officer_may_access_loan(mysqli $conn, int $loanId): bool
{
    if (officer_scope_id() <= 0) {
        return true;
    }
    $stmt = $conn->prepare('SELECT id FROM loan WHERE id = ?' . officer_loan_sql('loan') . ' LIMIT 1');
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row !== null;
}

/** True when the signed-in officer records payments on every loan (Esther Kayondo). */
function officer_records_all_payments(mysqli $conn): bool
{
    require_once __DIR__ . '/roles.php';
    return role_records_all_payments($conn, OFFICER_ROLE, officer_scope_id());
}

/** officer_loan_sql() for the payment pages: no restriction for Esther Kayondo. */
function officer_payment_sql(mysqli $conn, string $alias = 'l'): string
{
    $sql = officer_loan_sql($alias);
    return $sql !== '' && officer_records_all_payments($conn) ? '' : $sql;
}

/** May the signed-in user record payments on this loan, and see its payments? */
function officer_may_record_payment(mysqli $conn, int $loanId): bool
{
    return officer_may_access_loan($conn, $loanId) || officer_records_all_payments($conn);
}

/** Like officer_require_loan(), for recording and viewing payments. */
function officer_require_payment_loan(mysqli $conn, int $loanId): void
{
    if (!officer_may_record_payment($conn, $loanId)) {
        officer_require_loan($conn, $loanId);
    }
}

/**
 * Stop the page unless the client is the signed-in officer's own (no-op for
 * everyone else). A record that isn't a client of this kind is refused too, so
 * officers can't act on admins, other officers or unknown ids.
 */
function officer_require_client(mysqli $conn, string $kind, int $clientId): void
{
    if (!officer_may_access_client($conn, $kind, $clientId)) {
        officer_forbidden();
    }
}

/** True for non-officers, or when the client is the signed-in officer's own. */
function officer_may_access_client(mysqli $conn, string $kind, int $clientId): bool
{
    $id = officer_scope_id();
    if ($id <= 0) {
        return true;
    }
    if (!isset(OFFICER_CLIENT_TABLES[$kind])) {
        return false;
    }
    $key = in_array($kind, ['customer', 'member'], true) ? 'user_id' : 'id';
    $p = officer_permissions($conn, $id);
    $rows = officer_client_rows($conn, $kind, "{$key} = " . $clientId, 1);
    if (!$rows) {
        return false;
    }
    $row = $rows[0];
    if ((int)($row['assigned_officer_id'] ?? 0) === $id) {
        return true;
    }
    if (!in_array($kind, $p['categories'], true)) {
        return false;
    }
    if ($p['all_districts']) {
        return true;
    }
    if (!$p['districts']) {
        return false;
    }
    // Same rules as the list SQL (officer_district_predicate); officer_client_rows() gives `location` for each kind.
    return officer_district_matches($kind, (string)($row['district'] ?? ''), (string)($row['location'] ?? ''), $p['districts']);
}

/** For actions on any user id: an officer may only act on their own customer or staff borrower. */
function officer_require_user(mysqli $conn, int $userId): void
{
    $id = officer_scope_id();
    if ($id <= 0) {
        return;
    }
    foreach (['customer', 'member'] as $kind) {
        $rows = officer_client_rows($conn, $kind, 'user_id = ' . $userId, 1);
        if ($rows && officer_may_access_client($conn, $kind, $userId)) {
            return;
        }
    }
    officer_forbidden();
}

function officer_forbidden(): never
{
    page_error(403, 'This client is assigned to another loan officer.');
}
