<?php
declare(strict_types=1);

/*
 * People > Organisations: companies that can be given loans. Active
 * organisations appear under "Organisations" in the New Loan form.
 * Add, view, edit and delete all happen in modals on this page.
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/db.php';
if (empty($_SESSION['logged_in']) || !in_array((int)($_SESSION['role'] ?? 0), [1, 2], true)) {
    header('Location: ../login.php');
    exit;
}
$conn->set_charset('utf8mb4');

require_once dirname(__DIR__) . '/includes/organisations.php';
require_once dirname(__DIR__) . '/includes/officer_assignment.php';
require_once dirname(__DIR__) . '/includes/bulk_delete.php';
organisations_ensure_table($conn);

const ORG_FIELDS = [
    'company_name'     => 'Company name',
    'ceo_name'         => 'Name of CEO',
    'phone'            => 'Phone number',
    'email'            => 'Email',
    'bank'             => 'Bank',
    'account_name'     => 'Account name',
    'account_number'   => 'Account number',
    'bank_branch'      => 'Bank branch',
    'company_location' => 'Company location',
];

if (empty($_SESSION['org_csrf'])) {
    $_SESSION['org_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['org_csrf'];

function org_done(string $message): never
{
    $_SESSION['org_flash'] = $message;
    header('Location: organisations.php', true, 303);
    exit;
}

/** Loans recorded against an organisation (0 when loan.client_type is missing). */
function org_loan_count(mysqli $conn, int $id): int
{
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM loan WHERE client_id = ? AND LOWER(COALESCE(client_type, '')) = 'organisation'");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $count = (int)$stmt->get_result()->fetch_row()[0];
        $stmt->close();
        return $count;
    } catch (Throwable $e) {
        return 0;
    }
}

$error = '';
$formValues = null; // posted values to put back into the form after an error

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'update' || $action === 'delete') {
        // Loan officers may only change organisations assigned to them.
        officer_require_client($conn, 'organisation', $id);
    }

    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Your session expired. Please try again.';
    } elseif ($action === 'bulk_delete') {
        // The organisations ticked in the table; ones with loans stay.
        $deleted = 0;
        $skipped = [];
        foreach (bulk_ids() as $orgId) {
            $stmt = $conn->prepare('SELECT company_name FROM organisations WHERE id = ? LIMIT 1');
            $stmt->bind_param('i', $orgId);
            $stmt->execute();
            $orgName = $stmt->get_result()->fetch_row()[0] ?? null;
            $stmt->close();
            if ($orgName === null) {
                continue; // already gone
            }
            if (!officer_may_access_client($conn, 'organisation', $orgId)) {
                $skipped[] = $orgName . ' (not one of your organisations)';
                continue;
            }
            $loans = org_loan_count($conn, $orgId);
            if ($loans > 0) {
                $skipped[] = $orgName . " ({$loans} loan(s); set it to Inactive instead)";
                continue;
            }
            $stmt = $conn->prepare('DELETE FROM organisations WHERE id = ?');
            $stmt->bind_param('i', $orgId);
            $stmt->execute();
            $stmt->close();
            $deleted++;
        }
        $summary = bulk_summary($deleted, $skipped, 'organisation', 'organisations');
        if ($deleted > 0) {
            org_done($summary);
        }
        $error = $summary;
    } elseif ($action === 'delete') {
        $loans = org_loan_count($conn, $id);
        if ($loans > 0) {
            $error = "This organisation has {$loans} loan(s), so it can't be deleted. Edit it and set Status to Inactive instead.";
        } else {
            $stmt = $conn->prepare('DELETE FROM organisations WHERE id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            org_done('Organisation deleted.');
        }
    } elseif ($action === 'create' || $action === 'update') {
        $values = [];
        foreach (ORG_FIELDS as $field => $label) {
            $values[$field] = mb_substr(trim((string)($_POST[$field] ?? '')), 0, 190, 'UTF-8');
            if ($values[$field] === '' && $error === '') {
                $error = $label . ' is required.';
            }
        }
        $status = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        if ($error === '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid email address.';
        }
        if ($error === '') {
            try {
                if ($action === 'create') {
                    $stmt = $conn->prepare('INSERT INTO organisations (company_name, ceo_name, phone, email, bank, account_name, account_number, bank_branch, company_location, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmt->bind_param('ssssssssss', ...[...array_values($values), $status]);
                } else {
                    $stmt = $conn->prepare('UPDATE organisations SET company_name = ?, ceo_name = ?, phone = ?, email = ?, bank = ?, account_name = ?, account_number = ?, bank_branch = ?, company_location = ?, status = ? WHERE id = ?');
                    $stmt->bind_param('ssssssssssi', ...[...array_values($values), $status, $id]);
                }
                $stmt->execute();
                $newId = (int)$conn->insert_id;
                $stmt->close();
                if ($action === 'create' && $newId > 0) {
                    // Give the new organisation its officer now, so it shows up straight away.
                    officer_of_client($conn, 'organisation', $newId);
                }
                org_done($action === 'create'
                    ? 'Organisation added. Choose it under "Organisations" in the New Loan form.'
                    : 'Organisation updated.');
            } catch (Throwable $e) {
                error_log('Organisation save failed: ' . $e->getMessage());
                $error = 'Could not save the organisation. Please try again.';
            }
        }
        $formValues = $values + ['id' => $action === 'update' ? $id : 0, 'status' => $status];
    } else {
        $error = 'Invalid request.';
    }
}

$flash = (string)($_SESSION['org_flash'] ?? '');
unset($_SESSION['org_flash']);

// Per-organisation loan figures (loan.organisation_id is added by organisations_ensure_table).
$orgLoanCols = "
    (SELECT COUNT(*) FROM loan l WHERE l.organisation_id = o.id AND UPPER(COALESCE(l.status, '')) <> 'PENDING') AS active_loans,
    (SELECT COALESCE(SUM(l.loan_balance), 0) FROM loan l WHERE l.organisation_id = o.id
        AND UPPER(COALESCE(l.status, '')) NOT IN ('PENDING', 'CLEARED', 'REJECTED', 'DELETED')) AS outstanding,
    TRIM(CONCAT(COALESCE(ou.fname, ''), ' ', COALESCE(ou.lname, ''))) AS officer_name";
$orgFrom = "FROM organisations o LEFT JOIN user ou ON ou.id = o.assigned_officer_id
    WHERE 1 = 1" . officer_client_sql('o', 'organisation') . "
    ORDER BY o.status = 'active' DESC, o.company_name";
officer_assignment_ensure_schema($conn);

$organisations = [];
try {
    $result = $conn->query("
        SELECT o.*,
               (SELECT COUNT(*) FROM loan l WHERE l.client_id = o.id AND LOWER(COALESCE(l.client_type, '')) = 'organisation') AS loans,
               $orgLoanCols
        $orgFrom
    ");
    $organisations = $result->fetch_all(MYSQLI_ASSOC);
} catch (Throwable $e) {
    // Older databases without loan.client_type: list without the loan count.
    $result = $conn->query("SELECT o.*, NULL AS loans, $orgLoanCols $orgFrom");
    $organisations = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}
foreach ($organisations as &$org) {
    $org['district'] = location_district('', (string)$org['company_location']);
}
unset($org);

// ---- Search and filters (applied to the list and the statistics) ----
$showOfficer = officer_scope_id() <= 0;
$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = in_array($_GET['status'] ?? '', ['active', 'inactive'], true) ? $_GET['status'] : '';
$loansFilter = in_array($_GET['loans'] ?? '', ['with', 'without', 'outstanding'], true) ? $_GET['loans'] : '';
$districtFilter = trim((string)($_GET['district'] ?? ''));
$officerFilter = $showOfficer ? trim((string)($_GET['officer'] ?? '')) : '';
if ($officerFilter !== '' && $officerFilter !== 'none' && !ctype_digit($officerFilter)) {
    $officerFilter = '';
}

// Dropdown options come from every organisation the user can see.
$districtOptions = array_values(array_unique(array_filter(array_column($organisations, 'district'))));
sort($districtOptions);
$hasNoDistrict = in_array('', array_column($organisations, 'district'), true);
$officerOptions = [];
foreach ($organisations as $org) {
    if ((int)$org['assigned_officer_id'] > 0 && $org['officer_name'] !== '') {
        $officerOptions[(int)$org['assigned_officer_id']] = $org['officer_name'];
    }
}
asort($officerOptions);

$allCount = count($organisations);
$organisations = array_values(array_filter($organisations, static function (array $o) use ($search, $statusFilter, $loansFilter, $districtFilter, $officerFilter): bool {
    if ($search !== '') {
        $haystack = implode(' ', [$o['company_name'], $o['ceo_name'], $o['phone'], $o['email'], $o['company_location'], $o['bank'], $o['account_number']]);
        if (mb_stripos($haystack, $search, 0, 'UTF-8') === false) {
            return false;
        }
    }
    if ($statusFilter !== '' && $o['status'] !== $statusFilter) {
        return false;
    }
    if ($loansFilter === 'with' && (int)$o['active_loans'] === 0) {
        return false;
    }
    if ($loansFilter === 'without' && (int)$o['active_loans'] > 0) {
        return false;
    }
    if ($loansFilter === 'outstanding' && (float)$o['outstanding'] <= 0) {
        return false;
    }
    if ($districtFilter === 'none' ? $o['district'] !== '' : ($districtFilter !== '' && strcasecmp($o['district'], $districtFilter) !== 0)) {
        return false;
    }
    if ($officerFilter === 'none' ? $o['officer_name'] !== '' : ($officerFilter !== '' && (int)$o['assigned_officer_id'] !== (int)$officerFilter)) {
        return false;
    }
    return true;
}));
$filtered = $search !== '' || $statusFilter !== '' || $loansFilter !== '' || $districtFilter !== '' || $officerFilter !== '';

// ---- Statistics (the organisations listed below) ----
$orgTotal = count($organisations);
$orgActive = count(array_filter($organisations, static fn($o) => $o['status'] === 'active'));
$orgStats = [
    'with_loans'  => count(array_filter($organisations, static fn($o) => (int)$o['active_loans'] > 0)),
    'outstanding' => array_sum(array_map(static fn($o) => (float)$o['outstanding'], $organisations)),
];

function org_e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function org_json(array $data): string
{
    return org_e(json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE));
}

$phead = 'Organisations';
require 'nav-head.php';
?>

<style>
.org-page { padding: 1rem; }
.org-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; padding: 1.1rem; }
.org-table { width: 100%; border-collapse: collapse; font-size: .88rem; }
.org-table th, .org-table td { padding: .55rem .6rem; border-bottom: 1px solid #f0f1f3; text-align: left; vertical-align: middle; }
.org-table th { font-size: .74rem; text-transform: uppercase; color: #64748b; background: #f8fafc; }
.org-muted { color: #64748b; font-size: .8rem; }
.org-actions { display: flex; gap: .35rem; justify-content: flex-end; }
.org-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: .75rem; }
.org-view { display: grid; grid-template-columns: 150px 1fr; gap: .45rem .9rem; font-size: .9rem; margin: 0; }
.org-view dt { color: #64748b; font-weight: 600; }
.org-view dd { margin: 0; word-break: break-word; }
.org-filters { display: flex; align-items: center; gap: .5rem; flex-wrap: nowrap; overflow-x: auto; margin-bottom: .85rem; }
.org-filters .org-filter-search { flex: 1 1 260px; min-width: 220px; }
.org-filters .form-select { width: auto; flex: 0 0 auto; max-width: 200px; }
.org-filters .btn { flex: 0 0 auto; white-space: nowrap; }
@media (max-width: 991px) { .org-filters { flex-wrap: wrap; } .org-filters .org-filter-search { flex-basis: 100%; } }
@media (max-width: 520px) { .org-view { grid-template-columns: 1fr; } .org-view dd { margin-bottom: .4rem; } }
</style>

<div class="org-page">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h4 class="mb-0 fw-bold">Organisations</h4>
            <div class="org-muted">Active organisations appear under "Organisations" in the New Loan form (Loans &gt; All Loans &gt; New Loan).</div>
        </div>
        <button type="button" class="btn btn-primary" data-org-add>
            <i class="fas fa-plus-circle me-1"></i> Add organisation
        </button>
    </div>

    <?php if ($error !== '' && $formValues === null): ?>
        <div class="alert alert-danger"><?= org_e($error) ?></div>
    <?php elseif ($flash !== ''): ?>
        <div class="alert alert-success"><?= org_e($flash) ?></div>
    <?php endif; ?>

    <div class="stats-grid clients-stats-grid">
        <div class="stat-card c-blue">
            <div class="stat-head"><div class="stat-ico c-blue"><i class="fas fa-city"></i></div></div>
            <div class="stat-value sm"><?= number_format($orgTotal) ?></div>
            <div class="stat-label"><?= $filtered ? 'Matching Organisations' : 'Total Organisations' ?></div>
        </div>
        <div class="stat-card c-green">
            <div class="stat-head"><div class="stat-ico c-green"><i class="fas fa-check-circle"></i></div></div>
            <div class="stat-value sm"><?= number_format($orgActive) ?></div>
            <div class="stat-label">Active<?= $orgTotal > $orgActive ? ' (' . number_format($orgTotal - $orgActive) . ' inactive)' : '' ?></div>
        </div>
        <div class="stat-card c-indigo">
            <div class="stat-head"><div class="stat-ico c-indigo"><i class="fas fa-file-invoice-dollar"></i></div></div>
            <div class="stat-value sm"><?= number_format($orgStats['with_loans']) ?></div>
            <div class="stat-label">Have Loans</div>
        </div>
        <div class="stat-card c-orange">
            <div class="stat-head"><div class="stat-ico c-orange"><i class="fas fa-balance-scale"></i></div></div>
            <div class="stat-value">UGX <?= number_format($orgStats['outstanding']) ?></div>
            <div class="stat-label">Total Outstanding</div>
        </div>
    </div>

    <div class="org-card">
        <form method="get" class="org-filters">
            <div class="input-group org-filter-search">
                <span class="input-group-text"><i class="fas fa-search"></i></span>
                <input type="text" name="q" class="form-control" value="<?= org_e($search) ?>"
                       placeholder="Search company, CEO, phone, email, location..." aria-label="Search">
            </div>
            <select name="status" class="form-select" aria-label="Status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                <option value="active"<?= $statusFilter === 'active' ? ' selected' : '' ?>>Active</option>
                <option value="inactive"<?= $statusFilter === 'inactive' ? ' selected' : '' ?>>Inactive</option>
            </select>
            <select name="loans" class="form-select" aria-label="Loans" onchange="this.form.submit()">
                <option value="">All loans</option>
                <option value="with"<?= $loansFilter === 'with' ? ' selected' : '' ?>>Have loans</option>
                <option value="outstanding"<?= $loansFilter === 'outstanding' ? ' selected' : '' ?>>Balance outstanding</option>
                <option value="without"<?= $loansFilter === 'without' ? ' selected' : '' ?>>No loans</option>
            </select>
            <select name="district" class="form-select" aria-label="District" onchange="this.form.submit()">
                <option value="">All districts</option>
                <?php foreach ($districtOptions as $opt): ?>
                    <option value="<?= org_e($opt) ?>"<?= strcasecmp($opt, $districtFilter) === 0 ? ' selected' : '' ?>><?= org_e($opt) ?></option>
                <?php endforeach; ?>
                <?php if ($hasNoDistrict): ?>
                    <option value="none"<?= $districtFilter === 'none' ? ' selected' : '' ?>>District not recognised</option>
                <?php endif; ?>
            </select>
            <?php if ($showOfficer): ?>
                <select name="officer" class="form-select" aria-label="Loan officer" onchange="this.form.submit()">
                    <option value="">All officers</option>
                    <option value="none"<?= $officerFilter === 'none' ? ' selected' : '' ?>>Unassigned</option>
                    <?php foreach ($officerOptions as $optId => $optName): ?>
                        <option value="<?= (int)$optId ?>"<?= $officerFilter === (string)$optId ? ' selected' : '' ?>><?= org_e($optName) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <button class="btn btn-primary" type="submit"><i class="fas fa-filter"></i> Filter</button>
            <?php if ($filtered): ?>
                <a href="organisations.php" class="btn btn-light">Reset</a>
            <?php endif; ?>
        </form>
        <?php if ($filtered): ?>
            <div class="org-muted mb-2">Showing <?= number_format($orgTotal) ?> of <?= number_format($allCount) ?> organisations.</div>
        <?php endif; ?>
        <?= bulk_form('orgBulk', 'organisations.php', 'organisation', 'organisations',
            'Organisations with loans are skipped.', false,
            '<input type="hidden" name="csrf_token" value="' . org_e($csrf) . '">') ?>
        <div class="table-responsive">
            <table class="org-table">
                <thead>
                <tr><?= bulk_th('orgBulk') ?><th>Company</th><th>CEO</th><th>Contact</th><th>Location</th><th>Loans</th><th>Status</th><th class="text-end">Actions</th></tr>
                </thead>
                <tbody>
                <?php if (!$organisations): ?>
                    <tr><td colspan="8" class="text-center org-muted py-4"><?= $filtered
                        ? 'No organisations match these filters. <a href="organisations.php">Reset</a>'
                        : 'No organisations yet. Click "Add organisation" to add one.' ?></td></tr>
                <?php endif; ?>
                <?php foreach ($organisations as $org):
                    $active = $org['status'] === 'active';
                    $data = ['id' => (int)$org['id'], 'status' => $org['status'], 'loans' => $org['loans'] === null ? null : (int)$org['loans'],
                             'created_at' => (string)$org['created_at']];
                    foreach (array_keys(ORG_FIELDS) as $field) {
                        $data[$field] = (string)$org[$field];
                    }
                ?>
                    <tr>
                        <?= bulk_td('orgBulk', (int)$org['id'], (string)$org['company_name']) ?>
                        <td><strong><?= org_e($org['company_name']) ?></strong></td>
                        <td><?= org_e($org['ceo_name']) ?></td>
                        <td><?= org_e($org['phone']) ?><div class="org-muted"><?= org_e($org['email']) ?></div></td>
                        <td><?= org_e($org['company_location']) ?></td>
                        <td><?= $org['loans'] === null ? '-' : (int)$org['loans'] ?></td>
                        <td><span class="badge <?= $active ? 'bg-success' : 'bg-secondary' ?>"><?= $active ? 'Active' : 'Inactive' ?></span></td>
                        <td>
                            <div class="org-actions">
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-org-view="<?= org_json($data) ?>" title="View" aria-label="View <?= org_e($org['company_name']) ?>"><i class="fas fa-eye"></i></button>
                                <a class="btn btn-sm btn-outline-info" href="discussion.php?kind=organisation&amp;client=<?= (int)$org['id'] ?>" title="Staff discussion" aria-label="Staff discussion about <?= org_e($org['company_name']) ?>"><i class="fas fa-comments"></i></a>
                                <button type="button" class="btn btn-sm btn-outline-primary" data-org-edit="<?= org_json($data) ?>" title="Edit" aria-label="Edit <?= org_e($org['company_name']) ?>"><i class="fas fa-edit"></i></button>
                                <button type="button" class="btn btn-sm btn-outline-danger" data-org-delete="<?= org_json($data) ?>" title="Delete" aria-label="Delete <?= org_e($org['company_name']) ?>"><i class="fas fa-trash"></i></button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add / edit -->
<div class="modal-overlay org-modal" id="orgFormModal" aria-hidden="true">
    <div class="modal-box lg" role="dialog" aria-modal="true" aria-labelledby="orgFormTitle">
        <form method="post" id="orgForm" novalidate>
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-city"></i></div>
                    <span class="modal-title-text" id="orgFormTitle">Add organisation</span></div>
                <button type="button" class="modal-close" data-org-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger" id="orgFormError" <?= $error !== '' && $formValues !== null ? '' : 'hidden' ?>><?= org_e($error) ?></div>
                <input type="hidden" name="csrf_token" value="<?= org_e($csrf) ?>">
                <input type="hidden" name="action" id="orgAction" value="create">
                <input type="hidden" name="id" id="orgId" value="0">
                <div class="org-grid">
                    <?php foreach (ORG_FIELDS as $key => $label): ?>
                        <div>
                            <label class="form-label fs-sm" for="org_<?= $key ?>"><?= org_e($label) ?></label>
                            <input class="form-control" id="org_<?= $key ?>" name="<?= $key ?>" required maxlength="190"
                                   type="<?= $key === 'email' ? 'email' : ($key === 'phone' ? 'tel' : 'text') ?>">
                        </div>
                    <?php endforeach; ?>
                    <div>
                        <label class="form-label fs-sm" for="org_status">Status</label>
                        <select class="form-select" id="org_status" name="status">
                            <option value="active">Active (can be given loans)</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-org-close>Cancel</button>
                <button type="submit" class="btn btn-primary" id="orgSubmit"><i class="fas fa-save me-1"></i> Save organisation</button>
            </div>
        </form>
    </div>
</div>

<!-- View -->
<div class="modal-overlay org-modal" id="orgViewModal" aria-hidden="true">
    <div class="modal-box md" role="dialog" aria-modal="true" aria-labelledby="orgViewTitle">
        <div class="modal-header">
            <div class="modal-title"><div class="modal-ico"><i class="fas fa-eye"></i></div>
                <span class="modal-title-text" id="orgViewTitle">Organisation</span></div>
            <button type="button" class="modal-close" data-org-close aria-label="Close"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body"><dl class="org-view" id="orgViewBody"></dl></div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-org-close>Close</button>
            <button type="button" class="btn btn-primary" id="orgViewEdit"><i class="fas fa-edit me-1"></i> Edit</button>
        </div>
    </div>
</div>

<!-- Delete -->
<div class="modal-overlay org-modal" id="orgDeleteModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="orgDeleteTitle">
        <form method="post">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-trash"></i></div>
                    <span class="modal-title-text" id="orgDeleteTitle">Delete organisation</span></div>
                <button type="button" class="modal-close" data-org-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= org_e($csrf) ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" id="orgDeleteId" value="0">
                <p class="mb-0" id="orgDeleteText"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-org-close>Cancel</button>
                <button type="submit" class="btn btn-danger" id="orgDeleteSubmit"><i class="fas fa-trash me-1"></i> Delete</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var FIELDS = <?= json_encode(ORG_FIELDS, JSON_HEX_TAG) ?>;
    var REOPEN = <?= json_encode($formValues, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
    var $ = function (id) { return document.getElementById(id); };
    var viewing = null;

    function open(id) {
        var m = $(id);
        if (window.Modal) { Modal.open(id); } else { m.classList.add('open'); }
        m.setAttribute('aria-hidden', 'false');
    }
    function close(m) {
        if (window.Modal) { Modal.close(m.id); } else { m.classList.remove('open'); }
        m.setAttribute('aria-hidden', 'true');
    }
    function parse(el, attr) { return JSON.parse(el.getAttribute(attr)); }

    function showForm(org, errorText) {
        var editing = org && org.id > 0;
        $('orgFormTitle').textContent = editing ? 'Edit ' + org.company_name : 'Add organisation';
        $('orgSubmit').innerHTML = '<i class="fas fa-save me-1"></i> ' + (editing ? 'Save changes' : 'Save organisation');
        $('orgAction').value = editing ? 'update' : 'create';
        $('orgId').value = editing ? org.id : 0;
        Object.keys(FIELDS).forEach(function (key) { $('org_' + key).value = org ? (org[key] || '') : ''; });
        $('org_status').value = org && org.status === 'inactive' ? 'inactive' : 'active';
        var err = $('orgFormError');
        err.textContent = errorText || '';
        err.hidden = !errorText;
        open('orgFormModal');
        setTimeout(function () { $('org_company_name').focus(); }, 50);
    }

    function showView(org) {
        viewing = org;
        $('orgViewTitle').textContent = org.company_name;
        var rows = Object.keys(FIELDS).map(function (key) { return [FIELDS[key], org[key]]; });
        rows.push(['Status', org.status === 'active' ? 'Active' : 'Inactive']);
        rows.push(['Loans', org.loans === null ? '-' : String(org.loans)]);
        rows.push(['Added', org.created_at ? org.created_at.slice(0, 10) : '-']);
        var body = $('orgViewBody');
        body.innerHTML = '';
        rows.forEach(function (r) {
            var dt = document.createElement('dt'); dt.textContent = r[0];
            var dd = document.createElement('dd'); dd.textContent = r[1] || '-';
            body.appendChild(dt); body.appendChild(dd);
        });
        open('orgViewModal');
    }

    function showDelete(org) {
        $('orgDeleteId').value = org.id;
        var blocked = org.loans > 0;
        $('orgDeleteText').textContent = blocked
            ? org.company_name + ' has ' + org.loans + ' loan(s), so it can\'t be deleted. Edit it and set Status to Inactive instead.'
            : 'Delete ' + org.company_name + '? This cannot be undone.';
        $('orgDeleteSubmit').hidden = blocked;
        open('orgDeleteModal');
    }

    document.addEventListener('click', function (e) {
        var t;
        if (e.target.closest('[data-org-add]')) { showForm(null); return; }
        if ((t = e.target.closest('[data-org-view]'))) { showView(parse(t, 'data-org-view')); return; }
        if ((t = e.target.closest('[data-org-edit]'))) { showForm(parse(t, 'data-org-edit')); return; }
        if ((t = e.target.closest('[data-org-delete]'))) { showDelete(parse(t, 'data-org-delete')); return; }
        if (e.target.closest('#orgViewEdit') && viewing) { close($('orgViewModal')); showForm(viewing); return; }
        var modal = e.target.closest('.org-modal');
        if (modal && (e.target === modal || e.target.closest('[data-org-close]'))) close(modal);
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') document.querySelectorAll('.org-modal.open').forEach(close);
    });

    $('orgForm').addEventListener('submit', function (e) {
        for (var key in FIELDS) {
            var input = $('org_' + key);
            if (!input.value.trim()) { e.preventDefault(); $('orgFormError').textContent = FIELDS[key] + ' is required.'; $('orgFormError').hidden = false; input.focus(); return; }
        }
        if (!$('org_email').checkValidity()) { e.preventDefault(); $('orgFormError').textContent = 'Enter a valid email address.'; $('orgFormError').hidden = false; $('org_email').focus(); }
    });

    // A save that failed on the server reopens the form with what was typed.
    if (REOPEN) showForm(REOPEN, $('orgFormError').textContent);
})();
</script>

<?php require 'footer.php'; ?>
