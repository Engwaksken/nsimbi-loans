<?php
declare(strict_types=1);

require "nav-head.php";

if (!isset($conn)) {
    page_error(500, '', 'Database connection not established.');
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($value): string
{
    return 'UGX ' . number_format((float)$value, 2);
}

$selected_month = isset($_GET['month']) && $_GET['month'] !== '' ? (int)$_GET['month'] : 0;
$selected_year  = isset($_GET['year']) && $_GET['year'] !== '' ? (int)$_GET['year'] : (int)date('Y');

$categories = [];
$catStmt = $conn->prepare("SELECT id, name FROM expense_categories ORDER BY name ASC");
$catStmt->execute();
$catResult = $catStmt->get_result();

while ($cat = $catResult->fetch_assoc()) {
    $categories[] = $cat;
}
$catStmt->close();

if ($selected_month > 0) {
    $stmt = $conn->prepare("
        SELECT *
        FROM expenses
        WHERE MONTH(expense_date) = ?
        AND YEAR(expense_date) = ?
        ORDER BY expense_date DESC, id DESC
    ");
    $stmt->bind_param("ii", $selected_month, $selected_year);
} else {
    $stmt = $conn->prepare("
        SELECT *
        FROM expenses
        ORDER BY expense_date DESC, id DESC
    ");
}

$stmt->execute();
$result = $stmt->get_result();

$expenses = [];
while ($row = $result->fetch_assoc()) {
    $expenses[] = $row;
}
$stmt->close();

$totalAmount = 0;
$cashTotal = 0;
$mobileTotal = 0;
$bankTotal = 0;

foreach ($expenses as $expense) {
    $amount = (float)($expense['amount'] ?? 0);
    $totalAmount += $amount;

    $method = strtolower((string)($expense['payment_method'] ?? ''));

    if ($method === 'cash') {
        $cashTotal += $amount;
    } elseif ($method === 'mobile money') {
        $mobileTotal += $amount;
    } elseif ($method === 'bank transfer') {
        $bankTotal += $amount;
    }
}

$reportTitle = $selected_month > 0
    ? "Expenses Report for " . date('F', mktime(0, 0, 0, $selected_month, 1)) . " {$selected_year}"
    : "All Expenses Report";
?>


<div class="container-fluid py-4">

    <div class="page-header mb-4">
        <div>
            <div class="title">Expenses</div>
            <div class="sub"><?= h($reportTitle) ?></div>
        </div>

        <div class="d-flex gap-2 flex-wrap">
            <a href="expense_categories.php" class="btn btn-warning">
                <i class="fa-solid fa-folder-tree me-1"></i> Categories
            </a>

            <button type="button" class="btn btn-primary" id="openAddExpense">
                <i class="fas fa-plus-circle me-1"></i> Add Expense
            </button>

            <button class="btn bg-gradient-success" onclick="download_table_as_csv('report')">
                <i class="fas fa-download me-1"></i> CSV
            </button>

            <button class="btn bg-gradient-info" onclick="printReport()">
                <i class="fas fa-print me-1"></i> Print
            </button>
        </div>
    </div>

    <div class="stats-grid">
        <div class="stat-card c-blue">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Total Expenses</div>
                    <div class="stat-value"><?= number_format(count($expenses)) ?></div>
                </div>
                <div class="stat-ico c-blue">
                    <i class="fas fa-receipt"></i>
                </div>
            </div>
        </div>

        <div class="stat-card c-green">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Total Amount</div>
                    <div class="stat-value"><?= money($totalAmount) ?></div>
                </div>
                <div class="stat-ico c-green">
                    <i class="fas fa-coins"></i>
                </div>
            </div>
        </div>

        <div class="stat-card c-orange">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Cash Payments</div>
                    <div class="stat-value"><?= money($cashTotal) ?></div>
                </div>
                <div class="stat-ico c-orange">
                    <i class="fas fa-money-bill-wave"></i>
                </div>
            </div>
        </div>

        <div class="stat-card c-indigo">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Bank / Mobile</div>
                    <div class="stat-value"><?= money($bankTotal + $mobileTotal) ?></div>
                </div>
                <div class="stat-ico c-indigo">
                    <i class="fas fa-university"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div>
                <h5 class="card-title mb-0"><?= h($reportTitle) ?></h5>
                <small class="text-muted">Filter, add, and edit expenses without leaving this page.</small>
            </div>

            <form data-auto-filter method="GET" class="d-flex align-items-end gap-2 flex-wrap">
                <div>
                    <label class="form-label mb-1">Month</label>
                    <select name="month" class="form-select form-select-sm">
                        <option value="">All</option>
                        <?php for ($m = 1; $m <= 12; $m++): ?>
                            <option value="<?= $m ?>" <?= $m === $selected_month ? 'selected' : '' ?>>
                                <?= h(date('F', mktime(0, 0, 0, $m, 10))) ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>

                <div>
                    <label class="form-label mb-1">Year</label>
                    <input type="number" name="year" class="form-control form-control-sm" value="<?= h($selected_year) ?>">
                </div>

                <div>
                    <button type="submit" class="btn btn-sm btn-primary">
                        <i class="fas fa-filter me-1"></i> Filter
                    </button>
                </div>
            </form>
        </div>

        <div class="table-wide">
            <table class="table table-nowrap" id="report">
                <thead>
                <tr>
                    <th>#</th>
                    <th>Date</th>
                    <th>Category</th>
                    <th>Description</th>
                    <th>Amount</th>
                    <th>Payment Method</th>
                    <th>Paid To</th>
                    <th>Action</th>
                </tr>
                </thead>

                <tbody>
                <?php if (!empty($expenses)): ?>
                    <?php foreach ($expenses as $index => $row): ?>
                        <tr>
                            <td><?= number_format($index + 1) ?></td>
                            <td><?= h($row['expense_date'] ?? '') ?></td>
                            <td>
                                <div class="fw-700 text-dark"><?= h($row['category'] ?? '') ?></div>
                            </td>
                            <td>
                                <span class="expense-description"><?= h($row['description'] ?? '') ?></span>
                            </td>
                            <td><strong><?= money($row['amount'] ?? 0) ?></strong></td>
                            <td><?= h($row['payment_method'] ?? '') ?></td>
                            <td><?= h($row['paid_to'] ?? '') ?></td>
                            <td>
                                <button type="button"
                                        class="btn btn-sm btn-info js-edit-expense"
                                        data-id="<?= (int)$row['id'] ?>"
                                        data-category="<?= h($row['category'] ?? '') ?>"
                                        data-description="<?= h($row['description'] ?? '') ?>"
                                        data-amount="<?= h($row['amount'] ?? 0) ?>"
                                        data-payment-method="<?= h($row['payment_method'] ?? '') ?>"
                                        data-paid-to="<?= h($row['paid_to'] ?? '') ?>"
                                        data-expense-date="<?= h($row['expense_date'] ?? '') ?>">
                                    <i class="fas fa-edit"></i>
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="8" class="text-center py-4">No expense found.</td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add/Edit Expense Modal -->
<div class="modal-overlay" id="expenseModal" aria-hidden="true">
    <div class="modal-box lg" role="dialog" aria-modal="true" aria-labelledby="expenseModalTitle">
        <form id="expenseForm">
            <div class="modal-header">
                <h5 class="modal-title"><span class="modal-ico"><i class="fas fa-receipt"></i></span><span class="modal-title-text" id="expenseModalTitle">Add Expense</span></h5>
                <button type="button" class="modal-close js-close-expense-modal" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>

            <div class="modal-body">
                <div id="expenseFormAlert" class="d-none"></div>

                <input type="hidden" name="id" id="expense_id">
                <input type="hidden" name="action" id="expense_action" value="create">

                <div class="grid-2">
                    <div>
                        <label class="form-label fw-bold">Category *</label>
                        <select name="category_name" id="expense_category" class="form-select" required>
                            <option value="">Select Category</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= h($cat['name']) ?>"><?= h($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="form-label fw-bold">Amount *</label>
                        <input type="number" step="0.01" min="1" name="amount" id="expense_amount" class="form-control" required>
                    </div>

                    <div>
                        <label class="form-label fw-bold">Payment Method</label>
                        <select name="payment_method" id="expense_payment_method" class="form-select">
                            <option value="">Select Payment Method</option>
                            <option value="Cash">Cash</option>
                            <option value="Mobile Money">Mobile Money</option>
                            <option value="Bank Transfer">Bank Transfer</option>
                        </select>
                    </div>

                    <div>
                        <label class="form-label fw-bold">Paid To</label>
                        <input type="text" name="paid_to" id="expense_paid_to" class="form-control">
                    </div>

                    <div>
                        <label class="form-label fw-bold">Expense Date *</label>
                        <input type="date" name="expense_date" id="expense_date" class="form-control" required>
                    </div>
                </div>

                <div class="mt-3">
                    <label class="form-label fw-bold">Description</label>
                    <textarea name="description" id="expense_description" class="form-control" rows="3"></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-light js-close-expense-modal">Cancel</button>
                <button type="submit" class="btn btn-success" id="saveExpenseBtn">
                    <i class="fas fa-save me-1"></i> Save Expense
                </button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('expenseModal');
    const form = document.getElementById('expenseForm');
    const alertBox = document.getElementById('expenseFormAlert');

    function openModal() {
        if (window.Modal) { Modal.open(modal.id); } else { modal.classList.add('open'); document.body.style.overflow = 'hidden'; }
        modal.setAttribute('aria-hidden', 'false');
    }

    function closeModal() {
        if (window.Modal) { Modal.close(modal.id); } else { modal.classList.remove('open'); }
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
    }

    function showAlert(message, type = 'error') {
        alertBox.className = 'alert ' + (type === 'success' ? 'alert-success' : 'alert-danger');
        alertBox.textContent = message;
    }

    function clearAlert() {
        alertBox.className = 'd-none';
        alertBox.textContent = '';
    }

    function resetForm() {
        form.reset();
        document.getElementById('expense_id').value = '';
        document.getElementById('expense_action').value = 'create';
        document.getElementById('expense_date').value = new Date().toISOString().slice(0, 10);
        document.getElementById('expenseModalTitle').textContent = 'Add Expense';
        clearAlert();
    }

    document.getElementById('openAddExpense')?.addEventListener('click', function () {
        resetForm();
        openModal();
    });

    document.querySelectorAll('.js-edit-expense').forEach(btn => {
        btn.addEventListener('click', function () {
            resetForm();

            document.getElementById('expenseModalTitle').textContent = 'Edit Expense';
            document.getElementById('expense_action').value = 'update';
            document.getElementById('expense_id').value = this.dataset.id || '';
            document.getElementById('expense_category').value = this.dataset.category || '';
            document.getElementById('expense_description').value = this.dataset.description || '';
            document.getElementById('expense_amount').value = this.dataset.amount || '';
            document.getElementById('expense_payment_method').value = this.dataset.paymentMethod || '';
            document.getElementById('expense_paid_to').value = this.dataset.paidTo || '';
            document.getElementById('expense_date').value = this.dataset.expenseDate || '';

            openModal();
        });
    });

    document.querySelectorAll('.js-close-expense-modal').forEach(btn => {
        btn.addEventListener('click', closeModal);
    });

    modal?.addEventListener('click', function (event) {
        if (event.target === modal) {
            closeModal();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeModal();
        }
    });

    form?.addEventListener('submit', async function (event) {
        event.preventDefault();

        clearAlert();

        const btn = document.getElementById('saveExpenseBtn');
        const oldHtml = btn.innerHTML;

        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Saving...';

        try {
            const response = await fetch('includes/process-expense.php', {
                method: 'POST',
                body: new FormData(form),
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });

            const data = await response.json();

            if (!data.success) {
                throw new Error(data.message || 'Failed to save expense.');
            }

            showAlert(data.message || 'Expense saved successfully.', 'success');

            setTimeout(() => {
                window.location.reload();
            }, 700);

        } catch (error) {
            showAlert(error.message || 'Failed to save expense.');
        } finally {
            btn.disabled = false;
            btn.innerHTML = oldHtml;
        }
    });
});

function printReport() {
    const printWindow = window.open('', '_blank');
    const originalTable = document.getElementById('report');
    const reportTitle = <?= json_encode($reportTitle) ?>;
    const tableClone = originalTable.cloneNode(true);

    tableClone.querySelectorAll('tr').forEach(row => {
        if (row.lastElementChild) row.removeChild(row.lastElementChild);
    });

    printWindow.document.write(`
        <html>
        <head>
            <title>${reportTitle}</title>
            <style>
                body { font-family: Arial, sans-serif; margin: 20px; }
                h2 { text-align: center; margin-bottom: 20px; color: #333; }
                table { width: 100%; border-collapse: collapse; margin: 20px 0; }
                th, td { border: 1px solid #ddd; padding: 8px; text-align: left; font-size: 12px; }
                th { background-color: #f2f2f2; font-weight: bold; text-align: center; }
            </style>
        </head>
        <body>
            <h2>${reportTitle}</h2>
            <p style="text-align: center;">Generated on: ${new Date().toLocaleDateString()}</p>
            ${tableClone.outerHTML}
        </body>
        </html>
    `);

    printWindow.document.close();
    printWindow.focus();

    setTimeout(() => {
        printWindow.print();
        printWindow.close();
    }, 250);
}

function download_table_as_csv(table_id) {
    const table = document.getElementById(table_id);
    const rows = table.querySelectorAll('tr');
    const csv = [];

    rows.forEach(row => {
        const cols = Array.from(row.querySelectorAll('td, th'));

        if (cols.length > 0) {
            cols.pop();
        }

        const rowData = cols.map(col => {
            const text = col.innerText.replace(/,/g, '').replace(/"/g, '""');
            return `"${text}"`;
        });

        csv.push(rowData.join(','));
    });

    const csvString = csv.join('\n');
    const filename = 'expense_report_' + new Date().toISOString().slice(0, 10) + '.csv';

    const link = document.createElement('a');
    link.style.display = 'none';
    link.setAttribute('href', 'data:text/csv;charset=utf-8,' + encodeURIComponent(csvString));
    link.setAttribute('download', filename);

    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}
</script>

<?php require "footer.php"; ?>