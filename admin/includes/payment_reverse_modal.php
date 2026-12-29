<?php
declare(strict_types=1);

/*
 * The Reverse button and its form, for pages that list payments: require this
 * file, print payment_reverse_button() on each row and payment_reverse_modal()
 * once before the footer.
 */

require_once dirname(__DIR__, 2) . '/includes/payment_reversal.php';

/** The button, or '' when this person or payment cannot use it. */
function payment_reverse_button(int $paymentId, ?string $status, float $amount, int $loanId, string $borrower): string
{
    if (!payment_can_reverse((int)($_SESSION['role'] ?? 0), $status)) {
        return '';
    }
    return '<button type="button" class="btn btn-ghost btn-sm js-reverse-payment" data-payment="' . $paymentId . '" data-amount="UGX ' . number_format($amount)
        . '" data-for="' . htmlspecialchars("Loan #{$loanId} - {$borrower}", ENT_QUOTES, 'UTF-8') . '"><i class="fas fa-undo"></i> Reverse</button>';
}

function payment_reverse_modal(): void
{
    if (!in_array((int)($_SESSION['role'] ?? 0), PAYMENT_REVERSE_ROLES, true)) {
        return;
    }
    $csrf = $_SESSION['reverse_csrf'] ??= bin2hex(random_bytes(32)); ?>
<div class="modal-overlay" id="reversePaymentModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="reversePaymentTitle">
        <form method="post" class="ajax-form" action="includes/reverse-payment.php">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-undo"></i></div>
                    <span class="modal-title-text" id="reversePaymentTitle">Reverse payment</span></div>
                <button type="button" class="modal-close" data-reverse-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="payment_id" id="reversePaymentId">
                <div class="detail-grid mb-4">
                    <div class="detail-item"><div class="lbl">For</div><div class="val" id="reversePaymentFor"></div></div>
                    <div class="detail-item"><div class="lbl">Amount</div><div class="val" id="reversePaymentAmount"></div></div>
                </div>
                <div class="alert alert-warning"><i class="fas fa-exclamation-triangle"></i>
                    <span>The amount goes back on the loan balance. A cleared loan opens again, and late penalties apply if it is past its due date.</span></div>
                <div class="form-group">
                    <label class="form-label" for="reversePaymentReason">Why is it being reversed?</label>
                    <textarea class="form-control" id="reversePaymentReason" name="reason" rows="2" minlength="5" maxlength="500" required placeholder="e.g. Not found on the mobile money statement"></textarea>
                    <div class="form-help">Kept in the loan's history. The borrower does not see it.</div>
                </div>
                <label><input type="checkbox" name="notify" value="1" checked> Tell the borrower their balance changed</label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-reverse-close>Cancel</button>
                <button type="submit" class="btn btn-danger"><i class="fas fa-undo"></i> Reverse payment</button>
            </div>
        </form>
    </div>
</div>
<script>
(function () {
    var modal = document.getElementById('reversePaymentModal');
    function toggle(open) {
        modal.classList.toggle('open', open);
        modal.setAttribute('aria-hidden', open ? 'false' : 'true');
        document.body.style.overflow = open ? 'hidden' : '';
    }
    document.addEventListener('click', function (e) {
        var button = e.target.closest('.js-reverse-payment');
        if (button) {
            document.getElementById('reversePaymentId').value = button.dataset.payment;
            document.getElementById('reversePaymentFor').textContent = button.dataset.for;
            document.getElementById('reversePaymentAmount').textContent = button.dataset.amount;
            document.getElementById('reversePaymentReason').value = '';
            toggle(true);
            setTimeout(function () { document.getElementById('reversePaymentReason').focus(); }, 300); // once it has faded in
        } else if (e.target === modal || e.target.closest('[data-reverse-close]')) {
            toggle(false);
        }
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') toggle(false); });
})();
</script>
<?php }
