<?php
declare(strict_types=1);

/*
 * Startup portal: apply for financing. A standard loan, LPO financing (attach
 * the LPO) or asset financing (attach the supplier's invoice / pro-forma).
 * Creates a PENDING startup loan for review, like Issue New Loan in admin.
 */

require_once __DIR__ . '/portal.php';

if (empty($_SESSION['stp_csrf'])) {
    $_SESSION['stp_csrf'] = bin2hex(random_bytes(32));
}

$types = loan_financing_types();
$errors = [];
$form = [
    'amount' => '', 'loan_period' => '', 'loan_type' => (string)($_GET['type'] ?? 'standard'),
    'financing_party' => '', 'notes' => '', 'expected_impact' => '',
    'has_existing_loans' => '', 'existing_loans_details' => '',
];
if (!isset($types[$form['loan_type']])) {
    $form['loan_type'] = 'standard';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($form as $key => $default) {
        $form[$key] = trim((string)($_POST[$key] ?? ''));
    }
    if (!hash_equals($_SESSION['stp_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $errors[] = 'This page expired. Please submit the form again.';
    } elseif (!stp_can_apply($stpStartup)) {
        $errors[] = 'You can apply once your startup has been approved.';
    } elseif ($form['notes'] === '') {
        $errors[] = 'Please tell us the reason for the loan.';
    } elseif ($form['expected_impact'] === '') {
        $errors[] = 'Please tell us the growth or impact you expect from the financing.';
    } elseif (($existingLoansError = loan_existing_loans_error(loan_existing_loans_answer($form['has_existing_loans'], $form['existing_loans_details']))) !== '') {
        $errors[] = $existingLoansError;
    } elseif (empty($_POST['confirm'])) {
        $errors[] = 'Please confirm that the information is correct.';
    } else {
        try {
            $files = loan_attachments_from_request('attachments', $form['loan_type']);
            $loanId = startup_loan_request(
                $conn,
                (int)$stpStartup['id'],
                $stpUserId,
                (float)$form['amount'],
                (int)$form['loan_period'],
                $form['loan_type'],
                mb_substr($form['financing_party'], 0, 190, 'UTF-8'),
                mb_substr($form['notes'], 0, 1000, 'UTF-8'),
                $files,
                mb_substr($form['expected_impact'], 0, 1000, 'UTF-8'),
                loan_existing_loans_answer($form['has_existing_loans'], $form['existing_loans_details'])
            );
            $_SESSION['success'] = 'Your application #' . $loanId . ' was sent. We will review it and contact you.';
            header('Location: loans');
            exit;
        } catch (DomainException $e) {
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Startup loan request failed: ' . $e->getMessage());
            $errors[] = 'We could not send your application right now. Please try again later.';
        }
    }
}

stp_page_start('Apply for Financing');
?>
<h3 class="stp-page-title">Apply for financing</h3>
<p class="stp-sub">Tell us how much you need and for how long. We review every application and contact you with an offer.</p>
<?= stp_flash_html() ?>
<?php if ($errors): ?>
    <div class="alert alert-danger"><?php foreach ($errors as $error): ?><div><?= stp_e($error) ?></div><?php endforeach; ?></div>
<?php endif; ?>

<?php if (!stp_can_apply($stpStartup)): ?>
    <div class="stp-card"><p class="mb-0">You can apply once our team has approved your startup.</p></div>
<?php else: ?>
<div class="row g-3">
<div class="col-lg-8">
<form class="stp-card" method="post" enctype="multipart/form-data" id="stpLoanForm">
    <input type="hidden" name="csrf" value="<?= stp_e($_SESSION['stp_csrf']) ?>">

    <label class="form-label fw-semibold">Type of financing *</label>
    <div class="row g-2 mb-3">
        <?php foreach ($types as $key => $type): ?>
            <div class="col-md-4">
                <input type="radio" class="btn-check" name="loan_type" id="type_<?= stp_e($key) ?>" value="<?= stp_e($key) ?>"
                       data-document="<?= stp_e($type['document']) ?>" data-hint="<?= stp_e($type['hint']) ?>"
                       <?= $form['loan_type'] === $key ? 'checked' : '' ?> required>
                <label class="btn btn-outline-primary w-100 h-100 text-start" for="type_<?= stp_e($key) ?>">
                    <strong><?= stp_e($type['label']) ?></strong>
                </label>
            </div>
        <?php endforeach; ?>
    </div>
    <p class="text-muted small" id="typeHint"><?= stp_e($types[$form['loan_type']]['hint']) ?></p>

    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="amount">Amount (UGX) *</label>
            <input type="number" class="form-control" name="amount" placeholder="e.g. 5000000" id="amount" min="1000" step="1000" required value="<?= stp_e($form['amount']) ?>">
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="loan_period">Loan period *</label>
            <select class="form-select" name="loan_period" id="loan_period" required>
                <option value="">Choose...</option>
                <?php foreach (startup_loan_periods() as $months): ?>
                    <option value="<?= $months ?>" <?= (string)$months === $form['loan_period'] ? 'selected' : '' ?>><?= $months ?> month<?= $months === 1 ? '' : 's' ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-6" id="partyGroup">
            <label class="form-label fw-semibold" for="financing_party" id="partyLabel">Supplier</label>
            <input class="form-control" name="financing_party" id="financing_party" maxlength="190" value="<?= stp_e($form['financing_party']) ?>" placeholder="Company name">
        </div>
        <div class="col-12">
            <label class="form-label fw-semibold" for="attachments"><span id="attachLabel">Attachments (optional)</span></label>
            <input type="file" class="form-control" name="attachments[]" id="attachments" multiple accept="application/pdf,image/jpeg,image/png,image/webp">
            <div class="form-text">PDF, JPG, PNG or WebP, up to <?= LOAN_ATTACHMENT_MAX_FILES ?> files of 8 MB each.</div>
        </div>
        <div class="col-12">
            <label class="form-label fw-semibold" for="notes">Reason for the loan *</label>
            <textarea class="form-control" name="notes" placeholder="e.g. Buy raw coffee to fulfil the Shoprite LPO" id="notes" rows="3" maxlength="1000" required><?= stp_e($form['notes']) ?></textarea>
            <div class="form-text">What will the financing be used for?</div>
        </div>
        <div class="col-12">
            <label class="form-label fw-semibold" for="expected_impact">Expected growth or impact *</label>
            <textarea class="form-control" name="expected_impact" placeholder="e.g. Deliver the full order, earn UGX 4M profit and take on two more buyers" id="expected_impact" rows="3" maxlength="1000" required><?= stp_e($form['expected_impact']) ?></textarea>
            <div class="form-text">If the loan is approved, what do you expect to achieve with it?</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="has_existing_loans"><?= stp_e(LOAN_EXISTING_LOANS_QUESTION) ?> *</label>
            <select class="form-select" name="has_existing_loans" id="has_existing_loans" data-existing-loans-box="existing_loans_box" required>
                <option value="">Choose</option>
                <?php foreach (['no' => 'No', 'yes' => 'Yes'] as $v => $l): ?>
                    <option value="<?= $v ?>"<?= $form['has_existing_loans'] === $v ? ' selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
            </select>
            <div class="form-text"><?= stp_e(LOAN_EXISTING_LOANS_HINT) ?></div>
        </div>
        <div class="col-12" id="existing_loans_box"<?= $form['has_existing_loans'] === 'yes' ? '' : ' hidden' ?>>
            <label class="form-label fw-semibold" for="existing_loans_details">About your other loans *</label>
            <textarea class="form-control" name="existing_loans_details" id="existing_loans_details" rows="3" maxlength="1000"
                      placeholder="e.g. Stanbic Bank, UGX 8,000,000 left, paying UGX 900,000 a month"><?= stp_e($form['existing_loans_details']) ?></textarea>
            <div class="form-text"><?= stp_e(LOAN_EXISTING_LOANS_DETAILS_HINT) ?></div>
        </div>
    </div>

    <div class="form-check mt-3">
        <input class="form-check-input" type="checkbox" name="confirm" id="confirm" value="1" required>
        <label class="form-check-label" for="confirm">I confirm the information and documents are correct.</label>
    </div>

    <button type="submit" class="btn btn-primary mt-3"><i class="fas fa-paper-plane me-1"></i> Submit application</button>
</form>
</div>
<div class="col-lg-4">
    <div class="stp-card">
        <h6>Estimate</h6>
        <dl class="row small mb-0">
            <dt class="col-6">Interest</dt><dd class="col-6 text-end" id="estRate">-</dd>
            <dt class="col-6">Interest amount</dt><dd class="col-6 text-end" id="estInterest">-</dd>
            <dt class="col-6">Total to repay</dt><dd class="col-6 text-end fw-bold" id="estTotal">-</dd>
        </dl>
        <hr>
        <p class="small text-muted mb-0"><?= stp_e(startup_loan_rate_help()) ?> The final offer may differ after review.</p>
    </div>
</div>
</div>

<script>
(function () {
    var form = document.getElementById('stpLoanForm');
    var amount = document.getElementById('amount');
    var period = document.getElementById('loan_period');
    var attach = document.getElementById('attachments');

    /* Same tiers as startup_loan_rate() in includes/loan_financing.php. */
    function rate(months) {
        if (months <= 1) return 10;
        if (months <= 6) return 12;
        return Math.round(2.8 * months * 100) / 100;
    }
    function money(n) { return 'UGX ' + Math.round(n).toLocaleString(); }

    function estimate() {
        var a = parseFloat(amount.value) || 0, m = parseInt(period.value, 10) || 0;
        if (!a || !m) { ['estRate', 'estInterest', 'estTotal'].forEach(function (id) { document.getElementById(id).textContent = '-'; }); return; }
        var r = rate(m), i = a * r / 100;
        document.getElementById('estRate').textContent = r + '%' + (m > 6 ? ' (2.8% x ' + m + ')' : '');
        document.getElementById('estInterest').textContent = money(i);
        document.getElementById('estTotal').textContent = money(a + i);
    }

    function typeChanged() {
        var checked = form.querySelector('[name=loan_type]:checked');
        if (!checked) return;
        var needed = checked.getAttribute('data-document');
        document.getElementById('typeHint').textContent = checked.getAttribute('data-hint');
        document.getElementById('partyGroup').style.display = needed ? '' : 'none';
        document.getElementById('partyLabel').textContent = checked.value === 'lpo' ? 'Buyer who issued the LPO' : 'Supplier';
        document.getElementById('attachLabel').textContent = needed ? needed + ' *' : 'Attachments (optional)';
        attach.required = !!needed;
    }

    amount.addEventListener('input', estimate);
    period.addEventListener('change', estimate);
    form.querySelectorAll('[name=loan_type]').forEach(function (r) { r.addEventListener('change', typeChanged); });
    typeChanged();
    estimate();
})();
</script>
<?= loan_existing_loans_script() ?>
<?php endif; ?>
<?php stp_page_end(); ?>
