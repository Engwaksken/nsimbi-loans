<?php
declare(strict_types=1);

/*
 * Edit and Delete for the pages that list loans (admins only): print
 * loan_manage_buttons() on each row and loan_manage_modals() once before the
 * footer. A loan not paid out yet is edited on its own page, where the amount
 * and product are priced again.
 */

require_once dirname(__DIR__, 2) . '/includes/loan_manage.php';

/** $loan is the full loan row. $labels adds words beside the icons. */
function loan_manage_buttons(array $loan, string $borrower, bool $labels = false): string
{
    $status = strtoupper(trim((string)($loan['status'] ?? '')));
    if ((int)($_SESSION['role'] ?? 0) !== 1 || !in_array($status, LOAN_MANAGE_DELETABLE, true)) {
        return '';
    }
    $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $id = (int)$loan['id'];
    $for = $h("Loan #{$id} - {$borrower}");
    $word = static fn(string $w): string => $labels ? " {$w}" : '';
    if (in_array($status, LOAN_MANAGE_RUNNING, true)) {
        $edit = '<button type="button" class="btn btn-sm btn-ghost js-edit-loan" title="Edit loan" aria-label="Edit loan" data-loan="' . $id . '" data-for="' . $for
            . '" data-amount="' . (float)$loan['amount'] . '" data-interest="' . (float)($loan['interest'] ?? 0) . '" data-penalties="' . loan_manage_penalties($loan)
            . '" data-balance="' . (float)($loan['loan_balance'] ?? 0) . '" data-due="' . $h(substr((string)($loan['due_date'] ?? ''), 0, 10))
            . '" data-was="' . $h(loan_manage_was($loan)) . '"><i class="fas fa-edit"></i>' . $word('Edit') . '</button>';
    } else {
        $edit = '<a class="btn btn-sm btn-ghost" title="Edit loan" aria-label="Edit loan" href="view_loan.php?id=' . $id . '&amp;edit=1"><i class="fas fa-edit"></i>' . $word('Edit') . '</a>';
    }
    return $edit . ' <button type="button" class="btn btn-sm btn-danger js-delete-loan" title="Delete loan" aria-label="Delete loan" data-loan="' . $id . '" data-for="' . $for
        . '" data-running="' . (in_array($status, LOAN_MANAGE_RUNNING, true) ? '1' : '') . '"><i class="fas fa-trash"></i>' . $word('Delete') . '</button>';
}

function loan_manage_modals(): void
{
    if ((int)($_SESSION['role'] ?? 0) !== 1) {
        return;
    }
    $csrf = htmlspecialchars($_SESSION['manage_loan_csrf'] ??= bin2hex(random_bytes(32)), ENT_QUOTES, 'UTF-8'); ?>
<div class="modal-overlay" id="manageEditModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="manageEditTitle">
        <form method="post" class="ajax-form" action="includes/manage-loan.php">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-edit"></i></div><span class="modal-title-text" id="manageEditTitle">Edit loan</span></div>
                <button type="button" class="modal-close" data-manage-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="task" value="edit">
                <input type="hidden" name="loan_id">
                <input type="hidden" name="was">
                <p class="fw-600" data-manage-for></p>
                <div class="grid-2">
                    <div class="form-group"><label class="form-label" for="meAmount">Loan amount (UGX)</label>
                        <input class="form-control" id="meAmount" type="number" name="amount" min="1000" step="0.01" required></div>
                    <div class="form-group"><label class="form-label" for="meInterest">Total interest (UGX)</label>
                        <input class="form-control" id="meInterest" type="number" name="interest" min="0" step="0.01" required></div>
                </div>
                <div class="grid-2">
                    <div class="form-group"><label class="form-label" for="meDue">Due date</label>
                        <input class="form-control" id="meDue" type="date" name="due_date" required></div>
                    <div class="form-group" id="mePenaltyBox"><label class="form-label" for="mePenalties">Late penalties (UGX)</label>
                        <input class="form-control" id="mePenalties" type="number" name="penalties" min="0" step="0.01" required></div>
                </div>
                <div class="detail-grid mb-4">
                    <div class="detail-item"><div class="lbl">Balance now</div><div class="val" id="meNow"></div></div>
                    <div class="detail-item"><div class="lbl">New balance</div><div class="val" id="meNew" role="status"></div></div>
                </div>
                <div class="form-group"><label class="form-label" for="meReason">Reason</label>
                    <textarea class="form-control" id="meReason" name="reason" rows="2" minlength="5" maxlength="500" required></textarea>
                    <div class="form-help">Kept in the loan's history. The borrower does not see it. Payments already made still count.</div></div>
                <label><input type="checkbox" name="notify" value="1" checked> Tell the borrower what changed</label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-manage-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save changes</button>
            </div>
        </form>
    </div>
</div>
<div class="modal-overlay" id="manageDeleteModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="manageDeleteTitle">
        <form method="post" class="ajax-form" action="includes/manage-loan.php">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-trash"></i></div><span class="modal-title-text" id="manageDeleteTitle">Delete loan</span></div>
                <button type="button" class="modal-close" data-manage-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="task" value="delete">
                <input type="hidden" name="loan_id">
                <p class="fw-600" data-manage-for></p>
                <div class="alert alert-warning"><i class="fas fa-exclamation-triangle"></i><span>The loan leaves every list and total. A record of it is kept.<span id="mdRunning">
                    The borrower no longer owes the balance. Payments already recorded still count as money received, so reverse any that never arrived first.</span></span></div>
                <div class="form-group"><label class="form-label" for="mdReason">Reason</label>
                    <textarea class="form-control" id="mdReason" name="reason" rows="2" minlength="5" maxlength="500" required placeholder="e.g. Entered twice"></textarea>
                    <div class="form-help">Kept in the loan's history. The borrower does not see it.</div></div>
                <label><input type="checkbox" name="notify" value="1"> Tell the borrower the loan was removed</label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-manage-close>Cancel</button>
                <button type="submit" class="btn btn-danger"><i class="fas fa-trash"></i> Delete loan</button>
            </div>
        </form>
    </div>
</div>
<script>
(function () {
    var edit = document.getElementById('manageEditModal'), del = document.getElementById('manageDeleteModal'), f = edit.querySelector('form'), start = null;
    var ugx = function (n) { return 'UGX ' + Math.round(n).toLocaleString(); };
    function toggle(modal, open) {
        modal.classList.toggle('open', open);
        modal.setAttribute('aria-hidden', open ? 'false' : 'true');
        document.body.style.overflow = open ? 'hidden' : '';
    }
    function total() { return (+f.amount.value || 0) + (+f.interest.value || 0) + (+f.penalties.value || 0); }
    function preview() {
        var left = start.balance + total() - start.total;
        document.getElementById('meNew').textContent = left < 1 ? 'Less than already paid' : ugx(left);
    }
    f.addEventListener('input', function (e) {
        // A new amount keeps the same rate until the interest is typed by hand.
        if (e.target === f.interest) start.typed = true;
        if (e.target === f.amount && !start.typed && start.amount > 0) f.interest.value = Math.round((+f.amount.value || 0) * start.interest / start.amount);
        preview();
    });
    document.addEventListener('click', function (e) {
        var b = e.target.closest('.js-edit-loan, .js-delete-loan');
        if (!b) {
            [edit, del].forEach(function (m) { if (e.target === m || (m.contains(e.target) && e.target.closest('[data-manage-close]'))) toggle(m, false); });
            return;
        }
        var d = b.dataset, modal = b.classList.contains('js-edit-loan') ? edit : del, form = modal.querySelector('form');
        form.reset();
        form.loan_id.value = d.loan;
        modal.querySelector('[data-manage-for]').textContent = d.for;
        if (modal === edit) {
            f.amount.value = d.amount; f.interest.value = d.interest; f.due_date.value = d.due; f.was.value = d.was;
            f.penalties.value = f.penalties.max = d.penalties;
            document.getElementById('mePenaltyBox').hidden = !(+d.penalties > 0);
            start = { amount: +d.amount, interest: +d.interest, balance: +d.balance, total: total(), typed: false };
            document.getElementById('meNow').textContent = ugx(start.balance);
            preview();
        } else {
            document.getElementById('mdRunning').hidden = !d.running;
        }
        toggle(modal, true);
        setTimeout(function () { (modal === edit ? f.amount : form.reason).focus(); }, 300);
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { toggle(edit, false); toggle(del, false); } });
})();
</script>
<?php }
