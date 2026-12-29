<?php
declare(strict_types=1);

require "nav-head.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['logged_in'])) {
    die("Access denied.");
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    die("Database connection not found.");
}

$conn->set_charset("utf8mb4");

$member_id = (int)$_SESSION['logged_in'];

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function money($value): string
{
    return "UGX " . number_format((float)$value, 2);
}

$stmt = $conn->prepare("
    SELECT 
        u.id,
        u.fname,
        u.lname,
        u.email,
        m.phone,
        m.nin,
        m.bank_name,
        m.bank_account,
        m.loan_limit,
        m.net_salary,
        m.gross_salary
    FROM user u
    LEFT JOIN members m ON m.user_id = u.id
    WHERE u.id = ?
    LIMIT 1
");
$stmt->bind_param("i", $member_id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    die("Client profile not found.");
}

$stmt = $conn->prepare("
    SELECT COUNT(*) AS loan_count
    FROM loan
    WHERE client_id = ?
");
$stmt->bind_param("i", $member_id);
$stmt->execute();
$loanStats = $stmt->get_result()->fetch_assoc();
$stmt->close();

// One open salary loan and one open business loan are allowed at a time.
require_once __DIR__ . '/../includes/staff_business_loans.php';
staff_business_ensure_schema($conn);
$open_purposes = [];
$active_balance = 0;
foreach (STAFF_LOAN_PURPOSES as $purpose => $purpose_label) {
    $activeLoan = staff_open_loan($conn, $member_id, $purpose);
    if (!$activeLoan) {
        $open_purposes[$purpose] = $purpose_label;
        continue;
    }
    $balance = (float)($activeLoan['outstanding_balance'] ?? 0);
    $active_balance += $balance > 0 ? $balance : (float)($activeLoan['loan_balance'] ?? 0);
}
$business = staff_business_details($conn, $member_id);
$business_limit = staff_business_error($business) === '' ? staff_business_limit($business, $member_id) : 0.0;

$loan_count = (int)($loanStats['loan_count'] ?? 0);
$loan_limit = (float)($user['loan_limit'] ?? 0);

$phone = $user['phone'] ?? '';
$bank_name = $user['bank_name'] ?? '';
$bank_account = $user['bank_account'] ?? '';

$message = $_SESSION['message'] ?? '';
$message_type = $_SESSION['message_type'] ?? 'info';
unset($_SESSION['message'], $_SESSION['message_type']);

$can_apply = (bool)$open_purposes;
// The kind chosen first: ?type= (after a refused request), else the first one available.
$first_purpose = staff_loan_purpose($_GET['type'] ?? '');
if (!isset($open_purposes[$first_purpose])) {
    $first_purpose = (string)array_key_first($open_purposes);
}

// Salary loans use the Staff products, business loans the business ones (Admin > Loan Products).
require_once __DIR__ . '/../includes/loan_products.php';
$purpose_products = [];
$staff_products = [];
foreach ($open_purposes as $purpose => $purpose_label) {
    $purpose_products[$purpose] = loan_products_for_client($conn, staff_loan_product_category($purpose));
    $staff_products = array_merge($staff_products, $purpose_products[$purpose]);
}
?>

<link rel="stylesheet" href="assets/css/loanpro.css">

<style>
.loan-request-header {
    background: linear-gradient(135deg, #ffffff, #f8fafc);
    border-radius: 20px;
    border: 1px solid #eef2f7;
    box-shadow: 0 8px 26px rgba(15, 23, 42, .06);
    padding: 24px;
}

.loan-request-card,
.loan-side-card {
    background: #fff;
    border: 1px solid #eef2f7;
    border-radius: 20px;
    box-shadow: 0 8px 26px rgba(15, 23, 42, .06);
    overflow: hidden;
}

.loan-side-card {
    border-left: 6px solid #344767;
}

.loan-side-card.primary { border-left-color: #0d6efd; }
.loan-side-card.warning { border-left-color: #f59e0b; }
.loan-side-card.success { border-left-color: #198754; }

.loan-card-title {
    font-weight: 800;
    color: #1e293b;
}

.loan-muted-label {
    font-size: 11px;
    color: #64748b;
    text-transform: uppercase;
    font-weight: 700;
    letter-spacing: .05em;
}

.loan-value {
    font-size: 19px;
    font-weight: 800;
    color: #1e293b;
}

.form-control,
.form-select {
    border-radius: 12px;
    min-height: 45px;
}

.loan-section-title {
    font-size: 13px;
    font-weight: 800;
    text-transform: uppercase;
    color: #475569;
    letter-spacing: .04em;
    margin-bottom: 14px;
}

.disbursement-box {
    border: 1px dashed #cbd5e1;
    background: #f8fafc;
    border-radius: 16px;
    padding: 16px;
    display: none;
}
.loan-tabs {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.loan-tab-btn {
    border: 0;
    background: #f1f5f9;
    color: #475569;
    padding: 10px 18px;
    border-radius: 50px;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
}

.loan-tab-btn.active {
    background: #0d6efd;
    color: #fff;
}

.loan-tab-btn.done:not(.active) {
    background: #dcfce7;
    color: #166534;
}

.loan-tabs[hidden],
.loan-step-actions [hidden] { display: none !important; }

.loan-step-actions {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
}
.form-select {
    padding-right: 2.5rem;
    text-overflow: ellipsis;
}

.loan-review-note {
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    border-radius: 12px;
    color: #1e3a8a;
    font-size: 14px;
    padding: 12px 16px;
}

/* Phones and small tablets, where the columns stack: the form comes first. */
@media (max-width: 991.98px) {
    .loan-summary-col { order: 2; }
}

@media (max-width: 575.98px) {
    .loan-tabs { gap: 6px; }
    .loan-tab-btn { flex: 1 1 auto; min-width: 0; padding: 11px 4px; font-size: 13px; }
    .loan-tab-no { display: none; }
    .loan-step-actions .btn { flex: 1 1 0; margin: 0; }
    /* Under 16px, iPhones zoom in when a box is tapped. */
    #loanRequestForm .form-control,
    #loanRequestForm .form-select { font-size: 16px !important; }
}
</style>

<div class="container-fluid py-4">

    <div class="loan-request-header mb-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h3 class="mb-1">
                    <i class="fas fa-hand-holding-usd me-2 text-primary"></i>
                    Apply for a Loan
                </h3>
                <p class="text-muted mb-0">
                    Submit a new loan request using your registered profile and payment details.
                </p>
            </div>

            <a href="loans.php" class="btn btn-light">
                <i class="fas fa-arrow-left me-1"></i>
                Back to Loans
            </a>
        </div>
    </div>

    <?php if ($message !== ''): ?>
        <div id="session-alert"
             class="alert <?= $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?> alert-dismissible fade show"
             role="alert">
            <?= e($message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">

        <div class="col-xl-4 col-lg-5 loan-summary-col">

            <div class="loan-side-card primary p-4 mb-3">
                <div class="loan-muted-label">Salary Loan Limit</div>
                <div class="loan-value"><?= money($loan_limit) ?></div>
                <div class="loan-muted-label mt-3">Business Loan Limit</div>
                <div class="loan-value"><?= $business_limit > 0 ? money($business_limit) : 'Set from your business sales' ?></div>
            </div>

            <div class="loan-side-card warning p-4 mb-3">
                <div class="loan-muted-label">Active / Pending Balance</div>
                <div class="loan-value"><?= money($active_balance) ?></div>
            </div>

            <div class="loan-side-card success p-4 mb-3">
                <div class="loan-muted-label">Total Loan Requests</div>
                <div class="loan-value"><?= (int)$loan_count ?></div>
            </div>

            <div class="loan-side-card p-4">
                <h6 class="loan-card-title mb-3">
                    <i class="fas fa-user-circle me-2"></i>
                    Applicant Summary
                </h6>

                <div class="mb-3">
                    <div class="loan-muted-label">Name</div>
                    <div class="fw-bold">
                        <?= e(trim(($user['fname'] ?? '') . ' ' . ($user['lname'] ?? '')) ?: 'N/A') ?>
                    </div>
                </div>

                <div class="mb-3">
                    <div class="loan-muted-label">Phone</div>
                    <div class="fw-bold"><?= e($phone ?: 'N/A') ?></div>
                </div>

                <div class="mb-0">
                    <div class="loan-muted-label">NIN</div>
                    <div class="fw-bold"><?= e($user['nin'] ?? 'N/A') ?></div>
                </div>
            </div>

        </div>

        <div class="col-xl-8 col-lg-7">

            <div class="loan-request-card">

                <div class="p-4 border-bottom">
                    <h5 class="loan-card-title mb-1">Loan Request Form</h5>
                    <small class="text-muted">
                        Fill in each section, then submit your request.
                    </small>
                </div>

                <div class="p-4">

                    <?php if (!$can_apply): ?>

                        <div class="alert alert-warning mb-0">
                            <i class="fas fa-exclamation-triangle me-2"></i>
                            You already have an open salary loan and an open business loan. Please clear one of them, or wait for its decision, before applying again.
                        </div>

                    <?php else: ?>

                        <form method="post" action="requested_loan.php" id="loanRequestForm">

                            <input type="hidden" name="client" value="<?= (int)$member_id ?>">

                            <!-- Each [data-step] below is one tab; without JavaScript they show as one long form. -->
                            <div class="loan-tabs mb-4" id="loan_steps" role="tablist" aria-label="Sections of the form" hidden></div>

                            <div class="mb-4" data-step="Loan">
                            <div class="loan-section-title">Loan Details</div>

                            <div class="row g-3">

                                <div class="col-12">
                                    <label for="loan_purpose" class="form-label">Kind of Loan</label>
                                    <select class="form-select" id="loan_purpose" name="loan_purpose" required>
                                        <?php foreach ($open_purposes as $purpose => $purpose_label): ?>
                                            <option value="<?= e($purpose) ?>"<?= $purpose === $first_purpose ? ' selected' : '' ?>><?= e($purpose_label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="text-muted">
                                        <?= count($open_purposes) === 1
                                            ? 'You already have an open ' . e(strtolower(current(array_diff_key(STAFF_LOAN_PURPOSES, $open_purposes)))) . ', so you can only apply for this one.'
                                            : 'You can have one of each at the same time.' ?>
                                    </small>
                                </div>

                                <div class="col-md-6">
                                    <label for="amount" class="form-label">Loan Amount</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="1"
                                        class="form-control"
                                        id="amount"
                                        name="amount"
                                        placeholder="Enter loan amount"
                                        required
                                    >
                                    <small class="text-muted" id="limit_note"></small>
                                </div>

                                <div class="col-md-6">
                                    <label for="product_id" class="form-label">Loan Product</label>
                                    <?php if ($staff_products): ?>
                                        <select class="form-select" id="product_id" name="product_id" required>
                                            <option value="" selected disabled>Select loan product</option>
                                            <?php foreach ($purpose_products as $purpose => $products): ?>
                                                <?php foreach ($products as $product): ?>
                                                    <option value="<?= (int)$product['id'] ?>" data-purpose="<?= e($purpose) ?>"><?= e(loan_product_label($product)) ?></option>
                                                <?php endforeach; ?>
                                            <?php endforeach; ?>
                                        </select>
                                        <small class="text-muted" id="product_quote"></small>
                                    <?php else: ?>
                                        <div class="alert alert-warning mb-0 py-2">
                                            No loan products are available yet. Please contact the administrator.
                                        </div>
                                    <?php endif; ?>
                                </div>

                            </div>
                            </div>

                            <?php if (isset($open_purposes['business'])): ?>
                                <div class="mb-4" id="business_section" data-step="Business" hidden>
                                    <div class="loan-section-title">About Your Business</div>
                                    <div class="row g-3">
                                        <?= staff_business_fields_html($business, 'col-md-6', true) ?>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <div class="mb-4" data-step="Payout">
                            <div class="loan-section-title">How You Receive the Money</div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label for="loan_method" class="form-label">Disbursement Method</label>
                                    <select class="form-select" id="loan_method" name="loan_method" required>
                                        <option value="" selected disabled>Select method</option>
                                        <option value="Mobile Money">Mobile Money</option>
                                        <option value="Bank Transfer">Bank Transfer</option>
                                    </select>
                                </div>
                            </div>

                            <div class="disbursement-box" id="mobile_money_section">
                                <div class="mb-0">
                                    <label for="phone" class="form-label">Mobile Money Number</label>
                                    <input
                                        type="text"
                                        class="form-control"
                                        id="phone"
                                        name="phone"
                                        value="<?= e($phone) ?>"
                                        placeholder="Enter mobile money number"
                                    >
                                </div>
                            </div>

                            <div class="disbursement-box" id="bank_section">
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="bank_name" class="form-label">Bank Name</label>
                                        <input
                                            type="text"
                                            class="form-control"
                                            id="bank_name"
                                            name="bank_name"
                                            value="<?= e($bank_name) ?>"
                                            placeholder="Enter bank name"
                                        >
                                    </div>

                                    <div class="col-md-6">
                                        <label for="bank_account" class="form-label">Bank Account Number</label>
                                        <input
                                            type="text"
                                            class="form-control"
                                            id="bank_account"
                                            name="bank_account"
                                            value="<?= e($bank_account) ?>"
                                            placeholder="Enter account number"
                                        >
                                    </div>
                                </div>
                            </div>

                            </div>

                            <div class="mb-4" data-step="Reason">
                            <div class="loan-section-title">Reason and Other Loans</div>

                            <div class="row g-3">
                                <div class="col-12">
                                    <label for="loan_reason" class="form-label">Reason for the Loan</label>
                                    <textarea class="form-control" id="loan_reason" name="loan_reason" rows="3" maxlength="1000" required
                                              placeholder="e.g. School fees for the coming term"></textarea>
                                </div>
                                <div class="col-12">
                                    <label for="expected_impact" class="form-label">Expected Growth or Impact</label>
                                    <textarea class="form-control" id="expected_impact" name="expected_impact" rows="3" maxlength="1000" required
                                              placeholder="If the loan is approved, what do you expect to achieve with it?"></textarea>
                                </div>
                                <div class="col-12">
                                    <label for="has_existing_loans" class="form-label"><?= htmlspecialchars(LOAN_EXISTING_LOANS_QUESTION) ?></label>
                                    <select class="form-select" id="has_existing_loans" name="has_existing_loans" data-existing-loans-box="existing_loans_box" required>
                                        <option value="">Choose</option>
                                        <option value="no">No</option>
                                        <option value="yes">Yes</option>
                                    </select>
                                    <div class="form-text"><?= htmlspecialchars(LOAN_EXISTING_LOANS_HINT) ?></div>
                                </div>
                                <div class="col-12" id="existing_loans_box" hidden>
                                    <label for="existing_loans_details" class="form-label">About Your Other Loans</label>
                                    <textarea class="form-control" id="existing_loans_details" name="existing_loans_details" rows="3" maxlength="1000"
                                              placeholder="e.g. Centenary Bank, UGX 2,000,000 left, paying UGX 250,000 a month"></textarea>
                                    <div class="form-text"><?= htmlspecialchars(LOAN_EXISTING_LOANS_DETAILS_HINT) ?></div>
                                </div>
                            </div>

                            <div class="loan-review-note mt-4">
                                <i class="fas fa-info-circle me-2"></i>
                                Your request will be submitted for review before approval and disbursement.
                            </div>

                            </div>

                            <div class="loan-step-actions">
                                <a href="loans.php" class="btn btn-light" id="loan_cancel">Cancel</a>
                                <button type="button" class="btn btn-light" id="loan_back" hidden>
                                    <i class="fas fa-arrow-left me-1"></i> Back
                                </button>
                                <button type="button" class="btn bg-gradient-primary" id="loan_next" hidden></button>
                                <button type="submit" name="add" id="loan_submit" class="btn bg-gradient-primary"<?= $staff_products ? '' : ' disabled' ?>>
                                    <i class="fas fa-paper-plane me-1"></i>
                                    Submit Loan Request
                                </button>
                            </div>

                        </form>

                    <?php endif; ?>

                </div>

            </div>

        </div>

    </div>

</div>

<script src="js/loanpro.js"></script>
<?= loan_products_script($staff_products) ?>

<script>
document.addEventListener("DOMContentLoaded", function () {
    const method = document.getElementById("loan_method");
    const mobileBox = document.getElementById("mobile_money_section");
    const bankBox = document.getElementById("bank_section");
    const phone = document.getElementById("phone");
    const bankName = document.getElementById("bank_name");
    const bankAccount = document.getElementById("bank_account");
    const form = document.getElementById("loanRequestForm");

    function toggleMethodFields() {
        if (!method) return;

        const value = method.value;

        mobileBox.style.display = value === "Mobile Money" ? "block" : "none";
        bankBox.style.display = value === "Bank Transfer" ? "block" : "none";

        if (phone) {
            phone.required = value === "Mobile Money";
        }

        if (bankName) {
            bankName.required = value === "Bank Transfer";
        }

        if (bankAccount) {
            bankAccount.required = value === "Bank Transfer";
        }
    }

    if (method) {
        method.addEventListener("change", toggleMethodFields);
        toggleMethodFields();
    }

    // Show what the chosen product costs for the amount entered.
    const productSelect = document.getElementById("product_id");
    const amountInput = document.getElementById("amount");
    const quoteBox = document.getElementById("product_quote");

    function showQuote() {
        if (!productSelect || !quoteBox) return;
        const product = window.LoanProducts.get(productSelect.value);
        if (!product) { quoteBox.textContent = ""; return; }
        const amount = parseFloat(amountInput.value || "0");
        const q = window.LoanProducts.quote(product, amount);
        let text = product.term_label + ", " + window.LoanProducts.rateLabel(product) + ", "
            + product.repayment_frequency + " repayments.";
        if (q) {
            const error = window.LoanProducts.amountError(product, amount);
            text += error ? " " + error
                : " You repay UGX " + Math.round(q.total).toLocaleString() + " in " + q.installments
                  + " installment" + (q.installments === 1 ? "" : "s") + " of about UGX " + q.installment.toLocaleString()
                  + (q.fee > 0 ? "; processing fee UGX " + q.fee.toLocaleString() + " is taken from the payout." : ".");
        }
        quoteBox.textContent = text;
    }

    if (productSelect) {
        productSelect.addEventListener("change", showQuote);
        amountInput.addEventListener("input", showQuote);
    }

    // Salary and business loans have their own products, limit and questions.
    const purposeInput = document.getElementById("loan_purpose");
    const businessBox = document.getElementById("business_section");
    const limitNote = document.getElementById("limit_note");

    function applyPurpose() {
        if (!purposeInput) return;
        const isBusiness = purposeInput.value === "business";
        if (businessBox) {
            businessBox.querySelectorAll("[data-business-field]").forEach(function (field) {
                field.disabled = !isBusiness;
            });
        }
        let available = 0;
        if (productSelect) {
            productSelect.querySelectorAll("option[data-purpose]").forEach(function (option) {
                const show = option.dataset.purpose === purposeInput.value;
                option.hidden = !show;
                option.disabled = !show;
                if (show) available++;
            });
            productSelect.value = "";
            showQuote();
            if (!available) {
                quoteBox.textContent = "No " + (isBusiness ? "business" : "salary") + " loan products are available yet. Please contact the administrator.";
            }
        }
        limitNote.textContent = isBusiness
            ? "Your business loan limit is worked out from the sales you enter."
            : "Maximum allowed: <?= money($loan_limit) ?>";
    }

    // Salary loans: say so while still on the Loan tab. The server checks both limits.
    function checkLimit() {
        const amount = parseFloat(amountInput.value || "0");
        const limit = <?= json_encode($loan_limit) ?>;
        const over = purposeInput.value !== "business" && limit > 0 && amount > limit;
        amountInput.setCustomValidity(over ? "Loan amount cannot exceed your loan limit of <?= money($loan_limit) ?>." : "");
    }

    // The sections of the form as tabs. The Business one is only there for business loans.
    function setUpSteps() {
        const bar = document.getElementById("loan_steps");
        const cancel = document.getElementById("loan_cancel");
        const back = document.getElementById("loan_back");
        const next = document.getElementById("loan_next");
        const submit = document.getElementById("loan_submit");
        const all = Array.from(form.querySelectorAll("[data-step]"));
        let current = all[0];

        const steps = function () {
            return all.filter(function (s) { return s !== businessBox || purposeInput.value === "business"; });
        };
        const firstBad = function (step) {
            return Array.from(step.querySelectorAll("input, select, textarea")).find(function (el) { return !el.checkValidity(); });
        };

        all.forEach(function (step) {
            const tab = document.createElement("button");
            tab.type = "button";
            tab.className = "loan-tab-btn";
            tab.setAttribute("role", "tab");
            tab.addEventListener("click", function () { show(step); });
            step.setAttribute("role", "tabpanel");
            step.tab = tab;
            bar.appendChild(tab);
        });

        function show(step) {
            const list = steps();
            current = step;
            const at = list.indexOf(step);
            all.forEach(function (s) {
                const n = list.indexOf(s);
                s.hidden = s !== step;
                s.tab.hidden = n < 0;
                s.tab.style.display = n < 0 ? "none" : "";
                s.tab.innerHTML = '<span class="loan-tab-no">' + (n + 1) + ". </span>" + s.dataset.step;
                s.tab.classList.toggle("active", s === step);
                s.tab.setAttribute("aria-selected", s === step ? "true" : "false");
                s.tab.classList.toggle("done", n >= 0 && !firstBad(s));
            });
            const last = at === list.length - 1;
            cancel.hidden = at > 0;
            back.hidden = at === 0;
            next.hidden = last;
            submit.hidden = !last;
            if (!last) {
                next.innerHTML = "Next: " + list[at + 1].dataset.step + ' <i class="fas fa-arrow-right ms-1"></i>';
            }
            if (bar.getBoundingClientRect().top < 0) {
                bar.scrollIntoView({ block: "start" });
            }
        }

        function goNext() {
            const bad = firstBad(current);
            if (bad) { bad.reportValidity(); return; }
            const list = steps();
            show(list[list.indexOf(current) + 1]);
        }

        next.addEventListener("click", goNext);
        back.addEventListener("click", function () {
            const list = steps();
            show(list[list.indexOf(current) - 1]);
        });

        // The browser cannot point at a field on a closed tab, so check here and open that tab.
        form.noValidate = true;
        form.addEventListener("submit", function (e) {
            const list = steps();
            if (current !== list[list.length - 1]) { // Enter pressed on an earlier tab
                e.preventDefault();
                goNext();
                return;
            }
            const step = list.find(firstBad);
            if (step) {
                e.preventDefault();
                show(step);
                firstBad(step).reportValidity();
            }
        });

        bar.hidden = false;
        show(current);
        return function () { show(current); };
    }

    if (form && purposeInput) {
        applyPurpose();
        checkLimit();
        const refreshSteps = setUpSteps();
        amountInput.addEventListener("input", checkLimit);
        purposeInput.addEventListener("change", function () {
            applyPurpose();
            checkLimit();
            refreshSteps();
        });
    }

    setTimeout(function () {
        const alertBox = document.getElementById("session-alert");
        if (alertBox) {
            alertBox.style.display = "none";
        }
    }, 4000);
});
</script>

<?= loan_existing_loans_script() ?>
<?php require "footer.php"; ?>