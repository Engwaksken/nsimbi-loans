<?php
require 'nav-head.php';

function lp_e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function lp_money($value): string
{
    return 'UGX ' . number_format((float)$value);
}

require_once dirname(__DIR__) . '/includes/loan_products.php';
loan_products_ensure_schema($conn);

$can_edit_products = (int)$role === 1;
if (empty($_SESSION['loan_product_csrf'])) {
    $_SESSION['loan_product_csrf'] = bin2hex(random_bytes(32));
}
$lp_csrf = $_SESSION['loan_product_csrf'];

$products = mysqli_query($conn, "
    SELECT *
    FROM loan_products
    ORDER BY id DESC
");

if (!$products) {
    page_error(500, '', 'Loan products query failed: ' . mysqli_error($conn));
}
?>

<div class="container-fluid">

    <div class="page-header">
        <div>
            <h3 class="title">Loan Products</h3>
            <p class="sub">Clients pick one of these when they request a loan. The product sets the period, interest (per month), processing fee and late penalty. Editing a product does not change loans already requested.</p>
        </div>

        <?php if ($can_edit_products): ?>
        <button type="button" class="btn btn-primary" onclick="openProductModal('addProductModal')">
            <i class="fas fa-plus-circle me-1"></i> Add Loan Product
        </button>
        <?php endif; ?>
    </div>

    <?php if (isset($_GET['success'])): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle me-1"></i> <?= $_GET['success'] === '1' ? 'Loan product saved successfully.' : lp_e($_GET['success']) ?>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['error'])): ?>
        <div class="alert alert-danger">
            <i class="fas fa-exclamation-circle me-1"></i> <?= lp_e($_GET['error']) ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header">
            <span class="card-title">
                <i class="fas fa-list me-1"></i> Loan Products List
            </span>
        </div>

        <div class="card-body no-pad table-wrap">
            <table class="table data-table lp-table">
                <thead>
                <tr>
                    <th>#</th>
                    <th>Code</th>
                    <th>Product</th>
                    <th>Period</th>
                    <th>Interest / month</th>
                    <th>Amount Range</th>
                    <th>Processing Fee</th>
                    <th>Penalty</th>
                    <th>Frequency</th>
                    <th>Type</th>
                    <th>Available to</th>
                    <th>Status</th>
                    <th class="text-end">Action</th>
                </tr>
                </thead>

                <tbody>
                <?php $i = 1; while ($row = mysqli_fetch_assoc($products)): ?>
                    <tr>
                        <td><?= $i++ ?></td>

                        <td>
                            <strong><?= lp_e($row['product_code']) ?></strong>
                        </td>

                        <td>
                            <strong><?= lp_e($row['product_name']) ?></strong><br>
                            <span class="text-secondary fs-sm"><?= lp_e($row['description'] ?? '') ?></span>
                        </td>

                        <td><?= lp_e(loan_term_label((int)$row['loan_period_months'], (string)($row['period_unit'] ?? 'month'))) ?></td>

                        <td><?= number_format((float)$row['interest_rate'], 2) ?>%</td>

                        <td>
                            <?= lp_money($row['minimum_amount']) ?>
                            -
                            <?= (float)$row['maximum_amount'] > 0 ? lp_money($row['maximum_amount']) : 'No maximum' ?>
                        </td>

                        <td><?= lp_money($row['processing_fee']) ?></td>

                        <td><?= number_format((float)$row['penalty_rate'], 2) ?>% <span class="text-secondary fs-sm">/ 30 days late</span></td>

                        <td><?= lp_e(ucfirst((string)$row['repayment_frequency'])) ?></td>

                        <td><?= lp_e(ucfirst((string)$row['interest_type'])) ?></td>

                        <td><?= lp_e(LOAN_PRODUCT_CATEGORIES[$row['client_category'] ?? 'all'] ?? 'All clients') ?></td>

                        <td>
                            <span class="badge <?= $row['status'] === 'active' ? 'badge-success' : 'badge-danger' ?>">
                                <?= lp_e(ucfirst((string)$row['status'])) ?>
                            </span>
                        </td>

                        <td class="text-end">
                            <div class="d-flex justify-end gap-2">
                                <?php if ($can_edit_products): ?>
                                <button type="button"
                                        class="btn btn-sm btn-info"
                                        data-product='<?= lp_e(json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)) ?>'
                                        onclick="editProductFromButton(this)">
                                    <i class="fas fa-edit"></i>
                                </button>

                                <form method="POST" action="includes/process-loan-product.php" class="d-inline"
                                      onsubmit="return confirm('Delete this loan product?')">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= lp_e($lp_csrf) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger"><i class="fas fa-trash"></i></button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ADD PRODUCT MODAL -->
<div class="modal-overlay lp-modal" id="addProductModal" aria-hidden="true">
    <div class="modal-box lg" role="dialog" aria-modal="true" aria-labelledby="addProductModalTitle">
        <form method="POST" action="includes/process-loan-product.php">
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="csrf_token" value="<?= lp_e($lp_csrf) ?>">

            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-plus-circle"></i></div>
                    <span class="modal-title-text" id="addProductModalTitle">Add Loan Product</span></div>

                <button type="button" class="modal-close" aria-label="Close" onclick="closeProductModal('addProductModal')">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="modal-body">
                <div class="grid-2 lp-form-grid">

                    <div>
                        <label class="form-label">Product Code</label>
                        <input type="text" name="product_code" class="form-control" placeholder="LP-001" required>
                    </div>

                    <div>
                        <label class="form-label">Product Name</label>
                        <input type="text" name="product_name" class="form-control" placeholder="1 Month Business Loan" required>
                    </div>

                    <div class="full">
                        <label class="form-label">Description</label>
                        <textarea name="description" class="form-control" rows="3"></textarea>
                    </div>

                    <div>
                        <label class="form-label">Loan Period</label>
                        <div style="display:flex;gap:.5rem">
                            <input type="number" name="loan_period_months" class="form-control" min="1" max="120" required>
                            <select name="period_unit" class="form-select">
                                <option value="month">Months</option>
                                <option value="week">Weeks</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="form-label">Available To</label>
                        <select name="client_category" class="form-select">
                            <?php foreach (LOAN_PRODUCT_CATEGORIES as $value => $label): ?>
                                <option value="<?= lp_e($value) ?>"><?= lp_e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="form-label">Interest Rate (% per month)</label>
                        <input type="number" name="interest_rate" class="form-control" step="0.01" min="0" required>
                    </div>

                    <div>
                        <label class="form-label">Minimum Amount</label>
                        <input type="number" name="minimum_amount" class="form-control" step="0.01" min="0" value="0">
                    </div>

                    <div>
                        <label class="form-label">Maximum Amount (0 = no maximum)</label>
                        <input type="number" name="maximum_amount" class="form-control" step="0.01" min="0" value="0">
                    </div>

                    <div>
                        <label class="form-label">Processing Fee (UGX, taken off the payout)</label>
                        <input type="number" name="processing_fee" class="form-control" step="0.01" min="0" value="0">
                    </div>

                    <div>
                        <label class="form-label">Penalty Rate (% of unpaid balance per 30 days late)</label>
                        <input type="number" name="penalty_rate" class="form-control" step="0.01" min="0" value="0">
                    </div>

                    <div>
                        <label class="form-label">Repayment Frequency</label>
                        <select name="repayment_frequency" class="form-select">
                            <option value="daily">Daily</option>
                            <option value="weekly">Weekly</option>
                            <option value="monthly" selected>Monthly</option>
                            <option value="quarterly">Quarterly</option>
                            <option value="yearly">Yearly</option>
                        </select>
                    </div>

                    <div>
                        <label class="form-label">Interest Type</label>
                        <select name="interest_type" class="form-select">
                            <option value="flat">Flat</option>
                            <option value="reducing">Reducing Balance</option>
                        </select>
                    </div>

                    <div>
                        <label class="form-label">Status</label>
                        <select name="status" class="form-select">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>

                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" onclick="closeProductModal('addProductModal')">
                    Cancel
                </button>

                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save me-1"></i> Save Product
                </button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT PRODUCT MODAL -->
<div class="modal-overlay lp-modal" id="editProductModal" aria-hidden="true">
    <div class="modal-box lg" role="dialog" aria-modal="true" aria-labelledby="editProductModalTitle">
        <form method="POST" action="includes/process-loan-product.php">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="csrf_token" value="<?= lp_e($lp_csrf) ?>">
            <input type="hidden" name="id" id="edit_id">

            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-edit"></i></div>
                    <span class="modal-title-text" id="editProductModalTitle">Edit Loan Product</span></div>

                <button type="button" class="modal-close" aria-label="Close" onclick="closeProductModal('editProductModal')">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="modal-body">
                <div class="grid-2 lp-form-grid">

                    <div>
                        <label class="form-label">Product Code</label>
                        <input type="text" name="product_code" id="edit_product_code" class="form-control" required>
                    </div>

                    <div>
                        <label class="form-label">Product Name</label>
                        <input type="text" name="product_name" id="edit_product_name" class="form-control" required>
                    </div>

                    <div class="full">
                        <label class="form-label">Description</label>
                        <textarea name="description" id="edit_description" class="form-control" rows="3"></textarea>
                    </div>

                    <div>
                        <label class="form-label">Loan Period</label>
                        <div style="display:flex;gap:.5rem">
                            <input type="number" name="loan_period_months" id="edit_loan_period_months" class="form-control" min="1" max="120" required>
                            <select name="period_unit" id="edit_period_unit" class="form-select">
                                <option value="month">Months</option>
                                <option value="week">Weeks</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="form-label">Available To</label>
                        <select name="client_category" id="edit_client_category" class="form-select">
                            <?php foreach (LOAN_PRODUCT_CATEGORIES as $value => $label): ?>
                                <option value="<?= lp_e($value) ?>"><?= lp_e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="form-label">Interest Rate (% per month)</label>
                        <input type="number" name="interest_rate" id="edit_interest_rate" class="form-control" step="0.01" min="0" required>
                    </div>

                    <div>
                        <label class="form-label">Minimum Amount</label>
                        <input type="number" name="minimum_amount" id="edit_minimum_amount" class="form-control" step="0.01" min="0">
                    </div>

                    <div>
                        <label class="form-label">Maximum Amount (0 = no maximum)</label>
                        <input type="number" name="maximum_amount" id="edit_maximum_amount" class="form-control" step="0.01" min="0">
                    </div>

                    <div>
                        <label class="form-label">Processing Fee (UGX, taken off the payout)</label>
                        <input type="number" name="processing_fee" id="edit_processing_fee" class="form-control" step="0.01" min="0">
                    </div>

                    <div>
                        <label class="form-label">Penalty Rate (% of unpaid balance per 30 days late)</label>
                        <input type="number" name="penalty_rate" id="edit_penalty_rate" class="form-control" step="0.01" min="0">
                    </div>

                    <div>
                        <label class="form-label">Repayment Frequency</label>
                        <select name="repayment_frequency" id="edit_repayment_frequency" class="form-select">
                            <option value="daily">Daily</option>
                            <option value="weekly">Weekly</option>
                            <option value="monthly">Monthly</option>
                            <option value="quarterly">Quarterly</option>
                            <option value="yearly">Yearly</option>
                        </select>
                    </div>

                    <div>
                        <label class="form-label">Interest Type</label>
                        <select name="interest_type" id="edit_interest_type" class="form-select">
                            <option value="flat">Flat</option>
                            <option value="reducing">Reducing Balance</option>
                        </select>
                    </div>

                    <div>
                        <label class="form-label">Status</label>
                        <select name="status" id="edit_status" class="form-select">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>

                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" onclick="closeProductModal('editProductModal')">
                    Cancel
                </button>

                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save me-1"></i> Update Product
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openProductModal(id) {
    const modal = document.getElementById(id);

    if (!modal) return;

    if (window.Modal) { Modal.open(id); } else { modal.classList.add('open'); document.body.style.overflow = 'hidden'; }
    modal.setAttribute('aria-hidden', 'false');
}

function closeProductModal(id) {
    const modal = document.getElementById(id);

    if (!modal) return;

    if (window.Modal) { Modal.close(id); } else { modal.classList.remove('open'); document.body.style.overflow = ''; }
    modal.setAttribute('aria-hidden', 'true');
}

function setField(id, value) {
    const field = document.getElementById(id);

    if (field) {
        field.value = value ?? '';
    }
}

function editProductFromButton(button) {
    try {
        const raw = button.getAttribute('data-product');
        const row = JSON.parse(raw);

        setField('edit_id', row.id);
        setField('edit_product_code', row.product_code);
        setField('edit_product_name', row.product_name);
        setField('edit_description', row.description || '');
        setField('edit_loan_period_months', row.loan_period_months);
        setField('edit_period_unit', row.period_unit || 'month');
        setField('edit_client_category', row.client_category || 'all');
        setField('edit_interest_rate', row.interest_rate);
        setField('edit_minimum_amount', row.minimum_amount);
        setField('edit_maximum_amount', row.maximum_amount);
        setField('edit_processing_fee', row.processing_fee);
        setField('edit_penalty_rate', row.penalty_rate);
        setField('edit_repayment_frequency', row.repayment_frequency || 'monthly');
        setField('edit_interest_type', row.interest_type || 'flat');
        setField('edit_status', row.status || 'active');

        openProductModal('editProductModal');

    } catch (error) {
        console.error(error);
        alert('Failed to load product details.');
    }
}

document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        document.querySelectorAll('.lp-modal.open').forEach(modal => {
            closeProductModal(modal.id);
        });
    }
});

document.addEventListener('click', function(event) {
    const overlay = event.target.closest('.lp-modal');

    if (overlay && event.target === overlay) {
        closeProductModal(overlay.id);
    }
});
</script>

<?php require 'footer.php'; ?>