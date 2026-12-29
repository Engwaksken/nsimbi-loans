<?php
declare(strict_types=1);

/*
 * System > Manage Sectors: the business sector scores used in credit scoring
 * (0-10, higher = a safer business to lend to). Credit scoring uses this
 * table only after an admin switches it on below; until then it uses the
 * built-in list in includes/loan_assessment.php. See includes/sector_scores.php.
 */

require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/loan_assessment.php';
require_once dirname(__DIR__) . '/includes/sector_scores.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$canEditSectors = (int)($_SESSION['role'] ?? 0) === 1;
if (empty($_SESSION['sector_csrf'])) {
    $_SESSION['sector_csrf'] = bin2hex(random_bytes(32));
}
$sectorCsrf = (string)$_SESSION['sector_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sector_source'])) {
    $msg = ['', 'success'];
    if (!$canEditSectors) {
        $msg = ['Only reviewers can change where sector scores come from.', 'error'];
    } elseif (!hash_equals($sectorCsrf, (string)($_POST['csrf_token'] ?? ''))) {
        $msg = ['Your session expired. Please try again.', 'error'];
    } else {
        try {
            switch ((string)$_POST['sector_source']) {
                case 'copy_and_use':
                    $n = sector_copy_builtin($conn);
                    sector_set_use_table($conn, true);
                    $msg = ['Credit scoring now uses this table. ' . $n . " sector(s) were added or set to the scores in use, so no client's score changed.", 'success'];
                    break;
                case 'use_as_is':
                    sector_set_use_table($conn, true);
                    $msg = ['Credit scoring now uses this table as it is. Use Recalculate Loan Limits to update saved scores and limits.', 'success'];
                    break;
                case 'stop':
                    sector_set_use_table($conn, false);
                    $msg = ['Credit scoring is back on the built-in list.', 'success'];
                    break;
            }
        } catch (Throwable $e) {
            error_log('Sector source: ' . $e->getMessage());
            $msg = ['Could not change it: ' . $e->getMessage(), 'error'];
        }
    }
    $_SESSION['sector_flash'] = $msg;
    header('Location: manage-sectors.php', true, 303);
    exit;
}
$sectorFromTable = sector_use_table($conn);
$sectorDiffs = sector_differences($conn);
[$sectorFlash, $sectorFlashType] = $_SESSION['sector_flash'] ?? ['', ''];
unset($_SESSION['sector_flash']);

require "nav-head.php";

if (!isset($conn)) {
    page_error(500, '', 'Database connection not established.');
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function riskBadgeClass(float $score): string
{
    // Higher = a safer business to lend to.
    if ($score >= 7) return 'badge-success';
    if ($score >= 5) return 'badge-warning';
    return 'badge-danger';
}

$sectors = [];

$stmt = $conn->prepare("
    SELECT id, name, score
    FROM sectorRiskScores
    ORDER BY name ASC
");

if (!$stmt) {
    page_error(500, '', 'Sector query failed: ' . $conn->error);
}

$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $sectors[] = $row;
}

$stmt->close();

$totalSectors = count($sectors);
$totalScore = 0;
$highRisk = 0;
$mediumRisk = 0;
$lowRisk = 0;

foreach ($sectors as $sector) {
    $score = (float)($sector['score'] ?? 0);
    $totalScore += $score;

    if ($score >= 7) {
        $highRisk++;
    } elseif ($score >= 5) {
        $mediumRisk++;
    } else {
        $lowRisk++;
    }
}

$avgScore = $totalSectors > 0 ? $totalScore / $totalSectors : 0;
?>


<div class="container-fluid py-4">

    <div class="page-header mb-4">
        <div>
            <div class="title">Manage Sectors</div>
            <div class="sub"><?= number_format($totalSectors) ?> sector<?= $totalSectors === 1 ? '' : 's' ?> configured</div>
        </div>

        <button class="btn btn-primary" type="button" id="addSectorBtn">
            <i class="fas fa-plus me-1"></i> Add Sector
        </button>
    </div>

    <?php if ($sectorFlash !== ''): ?>
        <div class="alert <?= $sectorFlashType === 'error' ? 'alert-danger' : 'alert-success' ?>" role="status"><?= h($sectorFlash) ?></div>
    <?php endif; ?>

    <div class="alert d-block <?= $sectorFromTable ? 'alert-success' : 'alert-warning' ?>">
        <?php if ($sectorFromTable): ?>
            <strong><i class="fas fa-check-circle me-1"></i>Credit scoring uses this table.</strong>
            Changes here change clients' scores and loan recommendations straight away. Saved scores and limits update the next time they are recalculated (Recalculate Loan Limits).
        <?php else: ?>
            <strong><i class="fas fa-info-circle me-1"></i>Credit scoring does not use this table yet.</strong>
            It uses a built-in list of <?= count(LOAN_ASSESSMENT_SCORES) ?> sectors, so editing here has no effect until you switch it on.
            <?php if ($sectorDiffs): ?>
                <div class="sector-diff">
                    <div class="mt-2 mb-1">Where this table and the scores in use differ:</div>
                    <table>
                        <thead><tr><th>Sector</th><th>In this table</th><th>In use now</th></tr></thead>
                        <tbody>
                        <?php foreach ($sectorDiffs as $d): ?>
                            <tr>
                                <td><?= h($d['name']) ?></td>
                                <td><?= $d['table'] !== null ? h(number_format($d['table'], 1)) : '<em>missing</em>' ?></td>
                                <td><?= $d['builtin'] !== null ? h(number_format($d['builtin'], 1)) : '<em>not used (scores ' . (int)LOAN_ASSESSMENT_DEFAULT_SCORE . ')</em>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="mt-1">This table matches the scores in use.</div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($canEditSectors): ?>
            <form method="post" class="d-flex flex-wrap gap-2 mt-3">
                <input type="hidden" name="csrf_token" value="<?= h($sectorCsrf) ?>">
                <?php if ($sectorFromTable): ?>
                    <button class="btn btn-sm btn-secondary" name="sector_source" value="stop" type="submit"
                        onclick="return confirm('Go back to the built-in list? Scores from this table will stop counting.');">Stop using this table</button>
                <?php else: ?>
                    <button class="btn btn-sm btn-primary" name="sector_source" value="copy_and_use" type="submit"
                        onclick="return confirm('Copy the scores in use into this table and start using it? No client score changes.');"><i class="fas fa-copy me-1"></i>Copy the scores in use here and switch on</button>
                    <?php if ($sectorDiffs): ?>
                        <button class="btn btn-sm btn-secondary" name="sector_source" value="use_as_is" type="submit"
                            onclick="return confirm('Use this table as it is? Clients in the sectors listed above will get different scores.');">Use this table as it is</button>
                    <?php endif; ?>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </div>

    <div class="stats-grid">
        <div class="stat-card c-blue">
            <div class="stat-flex">
                <div>
                    <p class="stat-label">Total Sectors</p>
                    <h4 class="stat-value"><?= number_format($totalSectors) ?></h4>
                </div>
                <div class="stat-ico c-blue">
                    <i class="fas fa-layer-group"></i>
                </div>
            </div>
        </div>

        <div class="stat-card c-red">
            <div class="stat-flex">
                <div>
                    <p class="stat-label">Strong (7+)</p>
                    <h4 class="stat-value"><?= number_format($highRisk) ?></h4>
                </div>
                <div class="stat-ico c-red">
                    <i class="fas fa-exclamation-triangle"></i>
                </div>
            </div>
        </div>

        <div class="stat-card c-orange">
            <div class="stat-flex">
                <div>
                    <p class="stat-label">Average (5-6.9)</p>
                    <h4 class="stat-value"><?= number_format($mediumRisk) ?></h4>
                </div>
                <div class="stat-ico c-orange">
                    <i class="fas fa-chart-line"></i>
                </div>
            </div>
        </div>

        <div class="stat-card c-green">
            <div class="stat-flex">
                <div>
                    <p class="stat-label">Average Score</p>
                    <h4 class="stat-value"><?= number_format($avgScore, 1) ?>/10</h4>
                </div>
                <div class="stat-ico c-green">
                    <i class="fas fa-calculator"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div>
                <h5 class="card-title">Sector Scores</h5>
                <p class="card-sub">Higher means a safer business to lend to. A client's business type is matched to these names; anything else scores <?= (int)LOAN_ASSESSMENT_DEFAULT_SCORE ?>.</p>
            </div>

            <div class="btn-row">
                <input type="text" id="sectorSearch" class="form-control form-control-sm sector-search" placeholder="Search sector...">

                <button type="button" class="btn btn-sm btn-outline-success" onclick="downloadSectorCSV()">
                    <i class="fas fa-file-csv me-1"></i> CSV
                </button>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table sector-table" id="sectorTable">
                <thead>
                <tr>
                    <th>#</th>
                    <th>Sector Name</th>
                    <th>Score</th>
                    <th>Rating</th>
                    <th class="text-center">Actions</th>
                </tr>
                </thead>

                <tbody>
                <?php if (!empty($sectors)): ?>
                    <?php foreach ($sectors as $index => $sector): ?>
                        <?php
                        $id = (int)($sector['id'] ?? 0);
                        $name = (string)($sector['name'] ?? '');
                        $score = (float)($sector['score'] ?? 0);
                        $scorePercent = max(0, min(100, $score * 10));
                        $riskClass = riskBadgeClass($score);
                        $barClass = $score >= 7 ? '' : ($score >= 5 ? 'warning' : 'danger');
                        $riskLabel = $score >= 7 ? 'Strong' : ($score >= 5 ? 'Average' : 'Weak');
                        ?>
                        <tr>
                            <td><?= number_format($index + 1) ?></td>

                            <td>
                                <div class="fw-700 text-dark"><?= h($name) ?></div>
                            </td>

                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <strong><?= number_format($score, 1) ?></strong>
                                    <div class="sector-score-bar">
                                        <div class="sector-score-fill <?= h($barClass) ?>"
                                             style="width: <?= h($scorePercent) ?>%;"></div>
                                    </div>
                                </div>
                            </td>

                            <td>
                                <span class="badge <?= h($riskClass) ?>">
                                    <?= h($riskLabel) ?>
                                </span>
                            </td>

                            <td class="text-center">
                                <div class="d-flex justify-center gap-2">
                                    <button type="button"
                                            class="btn btn-sm btn-info js-edit-sector"
                                            data-id="<?= $id ?>"
                                            data-name="<?= h($name) ?>"
                                            data-score="<?= h($score) ?>">
                                        <i class="fas fa-edit"></i>
                                    </button>

                                    <button type="button"
                                            class="btn btn-sm btn-danger js-delete-sector"
                                            data-id="<?= $id ?>"
                                            data-name="<?= h($name) ?>">
                                        <i class="fas fa-trash-alt"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5">
                            <div class="empty-state">
                                <i class="fas fa-layer-group fa-2x mb-2"></i>
                                <h6>No sectors found</h6>
                                <p class="mb-0">Add your first sector to begin.</p>
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add/Edit Sector Modal -->
<div class="modal-overlay sector-modal" id="sectorModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="sectorModalTitle">
        <div class="modal-header">
            <h5 class="modal-title"><span class="modal-ico"><i class="fas fa-layer-group"></i></span><span class="modal-title-text" id="sectorModalTitle">Add Sector</span></h5>
            <button type="button" class="modal-close js-close-sector-modal" aria-label="Close"><i class="fas fa-times"></i></button>
        </div>

        <div class="modal-body">
            <div id="sectorFormAlert" class="d-none"></div>

            <form id="sectorForm">
                <input type="hidden" id="sectorId">

                <div class="mb-3">
                    <label class="form-label">Sector Name</label>
                    <input type="text" class="form-control" id="sectorName" required>
                </div>

                <div class="mb-3">
                    <label class="form-label">Score</label>
                    <input type="number"
                           class="form-control"
                           id="sectorScore"
                           step="0.1"
                           min="0"
                           max="10"
                           required>
                    <small class="form-help d-block">0 to 10. Higher means a safer business to lend to.</small>
                </div>
            </form>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-light js-close-sector-modal">Cancel</button>
            <button type="button" class="btn btn-primary" id="saveSector">
                <i class="fas fa-save me-1"></i> Save Sector
            </button>
        </div>
    </div>
</div>

<!-- Delete Modal -->
<div class="modal-overlay sector-modal" id="deleteModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="deleteModalTitle">
        <div class="modal-header">
            <h5 class="modal-title"><span class="modal-ico"><i class="fas fa-trash-alt"></i></span><span class="modal-title-text" id="deleteModalTitle">Delete Sector</span></h5>
            <button type="button" class="modal-close js-close-sector-modal" aria-label="Close"><i class="fas fa-times"></i></button>
        </div>

        <div class="modal-body">
            <div id="deleteFormAlert" class="d-none"></div>

            <p class="mb-0">
                Are you sure you want to delete this sector:
                <strong id="deleteSectorName"></strong>?
            </p>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-light js-close-sector-modal">Cancel</button>
            <button type="button" class="btn btn-danger" id="confirmDelete">
                <i class="fas fa-trash-alt me-1"></i> Delete
            </button>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const sectorModal = document.getElementById('sectorModal');
    const deleteModal = document.getElementById('deleteModal');

    const sectorId = document.getElementById('sectorId');
    const sectorName = document.getElementById('sectorName');
    const sectorScore = document.getElementById('sectorScore');
    const sectorModalTitle = document.getElementById('sectorModalTitle');
    const sectorFormAlert = document.getElementById('sectorFormAlert');

    const deleteSectorName = document.getElementById('deleteSectorName');
    const deleteFormAlert = document.getElementById('deleteFormAlert');
    const confirmDelete = document.getElementById('confirmDelete');

    function openModal(modal) {
        if (window.Modal) { Modal.open(modal.id); } else { modal.classList.add('open'); document.body.style.overflow = 'hidden'; }
        modal.setAttribute('aria-hidden', 'false');
    }

    function closeModals() {
        document.querySelectorAll('.sector-modal').forEach(modal => {
            if (window.Modal) { Modal.close(modal.id); } else { modal.classList.remove('open'); }
            modal.setAttribute('aria-hidden', 'true');
        });
        document.body.style.overflow = '';
    }

    function showAlert(el, message, type = 'error') {
        el.className = 'alert ' + (type === 'success' ? 'alert-success' : 'alert-danger');
        el.textContent = message;
    }

    function clearAlert(el) {
        el.className = 'd-none';
        el.textContent = '';
    }

    document.getElementById('addSectorBtn')?.addEventListener('click', function () {
        sectorModalTitle.textContent = 'Add Sector';
        sectorId.value = '';
        sectorName.value = '';
        sectorScore.value = '';
        clearAlert(sectorFormAlert);
        openModal(sectorModal);
    });

    document.querySelectorAll('.js-edit-sector').forEach(btn => {
        btn.addEventListener('click', function () {
            sectorModalTitle.textContent = 'Edit Sector';
            sectorId.value = this.dataset.id || '';
            sectorName.value = this.dataset.name || '';
            sectorScore.value = this.dataset.score || '';
            clearAlert(sectorFormAlert);
            openModal(sectorModal);
        });
    });

    document.querySelectorAll('.js-delete-sector').forEach(btn => {
        btn.addEventListener('click', function () {
            confirmDelete.dataset.id = this.dataset.id || '';
            deleteSectorName.textContent = this.dataset.name || '';
            clearAlert(deleteFormAlert);
            openModal(deleteModal);
        });
    });

    document.querySelectorAll('.js-close-sector-modal').forEach(btn => {
        btn.addEventListener('click', closeModals);
    });

    document.querySelectorAll('.sector-modal').forEach(modal => {
        modal.addEventListener('click', function (event) {
            if (event.target === modal) {
                closeModals();
            }
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeModals();
        }
    });

    document.getElementById('saveSector')?.addEventListener('click', async function () {
        const id = sectorId.value.trim();
        const name = sectorName.value.trim();
        const score = parseFloat(sectorScore.value);

        clearAlert(sectorFormAlert);

        if (!name) {
            showAlert(sectorFormAlert, 'Sector name is required.');
            return;
        }

        if (Number.isNaN(score) || score < 0 || score > 10) {
            showAlert(sectorFormAlert, 'Score must be between 0 and 10.');
            return;
        }

        const btn = this;
        const oldHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Saving...';

        try {
            const response = await fetch('manage_sector.php', {
                method: id ? 'PUT' : 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({
                    id: id || null,
                    name: name,
                    score: score
                })
            });

            const data = await response.json();

            if (!data.success) {
                throw new Error(data.message || 'Error saving sector.');
            }

            showAlert(sectorFormAlert, data.message || 'Sector saved successfully.', 'success');

            setTimeout(() => {
                window.location.reload();
            }, 600);

        } catch (error) {
            showAlert(sectorFormAlert, error.message || 'Error saving sector.');
        } finally {
            btn.disabled = false;
            btn.innerHTML = oldHtml;
        }
    });

    confirmDelete?.addEventListener('click', async function () {
        const id = this.dataset.id || '';

        clearAlert(deleteFormAlert);

        if (!id) {
            showAlert(deleteFormAlert, 'Invalid sector selected.');
            return;
        }

        const btn = this;
        const oldHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Deleting...';

        try {
            const response = await fetch('manage_sector.php?id=' + encodeURIComponent(id), {
                method: 'DELETE',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });

            const data = await response.json();

            if (!data.success) {
                throw new Error(data.message || 'Error deleting sector.');
            }

            showAlert(deleteFormAlert, data.message || 'Sector deleted successfully.', 'success');

            setTimeout(() => {
                window.location.reload();
            }, 600);

        } catch (error) {
            showAlert(deleteFormAlert, error.message || 'Error deleting sector.');
        } finally {
            btn.disabled = false;
            btn.innerHTML = oldHtml;
        }
    });

    document.getElementById('sectorSearch')?.addEventListener('keyup', function () {
        const value = this.value.toLowerCase();

        document.querySelectorAll('#sectorTable tbody tr').forEach(row => {
            row.style.display = row.textContent.toLowerCase().includes(value) ? '' : 'none';
        });
    });
});

function downloadSectorCSV() {
    const rows = document.querySelectorAll('#sectorTable tr');
    let csv = [];

    rows.forEach(row => {
        const cols = row.querySelectorAll('th,td');
        let rowData = [];

        cols.forEach(col => {
            rowData.push('"' + col.innerText.replace(/"/g, '""') + '"');
        });

        csv.push(rowData.join(','));
    });

    const blob = new Blob([csv.join('\n')], { type: 'text/csv' });
    const link = document.createElement('a');

    link.href = URL.createObjectURL(blob);
    link.download = 'sectors.csv';
    link.click();
}
</script>

<?php require "footer.php"; ?>