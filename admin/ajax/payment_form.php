<?php
require_once __DIR__.'/../db.php';
if (session_status()===PHP_SESSION_NONE) session_start();
require_once dirname(__DIR__, 2) . '/includes/staff_guard.php';
staff_area_require('html');
$lid=(int)($_GET['loan_id']??0);
$loan=$conn->query("SELECT * FROM loan WHERE id=$lid LIMIT 1")->fetch_assoc();
if (!$loan) { echo '<div class="alert alert-danger">Loan not found.</div>'; exit; }
// Loan officers take payments on their own loans; Esther Kayondo on every loan.
require_once __DIR__ . '/../../includes/officer_assignment.php';
officer_require_payment_loan($conn, $lid);
require_once dirname(__DIR__, 2) . '/includes/payment_date.php';
?>
<div style="background:var(--body-bg);border:1px solid var(--border);border-radius:var(--r);padding:.9rem 1.1rem;margin-bottom:1.2rem;display:grid;grid-template-columns:1fr 1fr 1fr;gap:.75rem">
  <div><div class="fs-xs text-muted" style="text-transform:uppercase;letter-spacing:.05em">Loan Amount</div><div style="font-weight:700;color:var(--text-dark)">UGX <?= number_format($loan['amount']) ?></div></div>
  <div><div class="fs-xs text-muted" style="text-transform:uppercase;letter-spacing:.05em">Balance</div><div style="font-weight:700;color:var(--warning)">UGX <?= number_format($loan['loan_balance']) ?></div></div>
  <div><div class="fs-xs text-muted" style="text-transform:uppercase;letter-spacing:.05em">Status</div><span class="badge badge-warning"><?= $loan['status'] ?></span></div>
</div>
<form id="form-add-payment" class="ajax-form" method="post" action="added_payment.php" enctype="multipart/form-data">
  <input type="hidden" name="loan" value="<?= (int)$loan['id'] ?>">
  <div class="form-group">
    <label class="form-label">Payment Amount (UGX) *</label>
    <input type="number" name="amount" class="form-control" min="1" max="<?= $loan['loan_balance'] ?>" placeholder="e.g. <?= number_format($loan['loan_balance']) ?>" required>
    <div class="form-help">Maximum: UGX <?= number_format($loan['loan_balance']) ?></div>
  </div>
  <div class="grid-2">
    <div class="form-group">
      <label class="form-label">Method</label>
      <select name="payment_method" class="form-select">
        <option value="mobile_money">Mobile Money</option>
        <option value="bank_transfer">Bank deposit / transfer</option>
        <option value="cash">Cash at office</option>
        <option value="other">Other</option>
      </select>
    </div>
    <div class="form-group">
      <label class="form-label">Transaction ID (Optional)</label>
      <input type="text" name="transaction_reference" class="form-control" maxlength="100" placeholder="e.g. mobile money or bank reference">
    </div>
  </div>
  <?php $isStaffLoan = payment_loan_is_staff($conn, $loan); ?>
  <?= $isStaffLoan ? payment_date_field($conn, false, 'form-control', 'form-group') : '' ?>
  <div class="form-group">
    <label class="form-label">Payment Slip <?= $isStaffLoan ? '(Optional)' : '*' ?></label>
    <input type="file" name="slip" class="form-control" accept="image/jpeg,image/png,image/webp,application/pdf"<?= $isStaffLoan ? '' : ' required' ?>>
    <div class="form-help">Photo or PDF of the slip or receipt, up to 5 MB.</div>
  </div>
  <div class="form-group">
    <label class="form-label">Notes (Optional)</label>
    <textarea name="notes" class="form-control" rows="2" placeholder="Any notes about this payment..."></textarea>
  </div>
  <div class="d-flex gap-3 justify-end mt-4">
    <button type="button" class="btn btn-ghost" onclick="Modal.close('m-add-payment')">Cancel</button>
    <button type="submit" class="btn btn-secondary"><i class="fas fa-save"></i> Save Payment</button>
  </div>
</form>
