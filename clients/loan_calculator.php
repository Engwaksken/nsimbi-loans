<?php
declare(strict_types=1);

/*
 * Client loan calculator. Every figure comes from the loan products this
 * client may request (Admin > Loan Products), priced the same way as a real
 * request (window.LoanProducts.quote(), see includes/loan_products.php).
 */

require "nav-head.php";
require_once dirname(__DIR__) . '/includes/loan_products.php';

$phead = 'Loan Calculator';

$category = 'business';
if (loan_table_has_column($conn, 'customers', 'client_category')) {
    $stmt = $conn->prepare('SELECT client_category FROM customers WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $category = (string)($stmt->get_result()->fetch_assoc()['client_category'] ?? 'business');
    $stmt->close();
}
$products = loan_products_for_client($conn, $category === 'new_onboarded' ? 'new_onboarded' : 'business');

function calc_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
?>

<style>
.calc-grid { display: grid; grid-template-columns: minmax(260px, 360px) 1fr; gap: 1rem; }
@media (max-width: 900px) { .calc-grid { grid-template-columns: 1fr; } }
.calc-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: .75rem; margin-bottom: 1rem; }
.calc-stat { border: 1px solid rgba(0,0,0,.08); border-radius: 12px; padding: .85rem 1rem; }
.calc-stat-title { font-size: .7rem; text-transform: uppercase; letter-spacing: .05em; opacity: .7; font-weight: 700; }
.calc-stat-value { font-size: 1.1rem; font-weight: 800; margin-top: .25rem; }
.calc-field { margin-bottom: 1rem; }
.calc-field label { display: block; font-weight: 600; margin-bottom: .35rem; }
.calc-help { font-size: .8rem; opacity: .75; margin-top: .3rem; display: block; }
</style>

<div class="container-fluid my-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h4 class="mb-0 fw-bold"><i class="fas fa-calculator me-2"></i><?= calc_e($phead) ?></h4>
            <div class="text-muted small">Estimate what a loan will cost on each of our loan products.</div>
        </div>
        <a href="my_loans?request=1" class="btn btn-primary"><i class="fas fa-paper-plane me-1"></i> Request a Loan</a>
    </div>

    <div id="calcAlert" class="alert alert-danger d-none"></div>

    <?php if (!$products): ?>
        <div class="alert alert-warning">No loan products are available right now. Please check again later.</div>
    <?php else: ?>
    <div class="calc-grid">
        <div class="card p-3">
            <div class="calc-field">
                <label for="calc_product">Loan Product</label>
                <select id="calc_product" class="form-select form-control">
                    <option value="">Select loan product</option>
                    <?php foreach ($products as $product): ?>
                        <option value="<?= (int)$product['id'] ?>"><?= calc_e(loan_product_label($product)) ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="calc-help" id="calc_product_help">The product sets the period, interest, fee and repayments.</small>
            </div>

            <div class="calc-field">
                <label for="calc_amount">Loan Amount (UGX)</label>
                <input type="number" id="calc_amount" class="form-control" min="10000" step="1000" placeholder="For example: 500000">
            </div>

            <button type="button" class="btn btn-primary w-100" onclick="calcRun()">
                <i class="fas fa-calculator me-1"></i> Calculate
            </button>
            <button type="button" class="btn btn-ghost w-100 mt-2" onclick="calcReset()">Reset</button>
        </div>

        <div>
            <div id="calcEmpty" class="card p-5 text-center text-muted">
                <i class="fas fa-calculator mb-3" style="font-size:2.5rem"></i>
                <h5>Calculate your loan repayment</h5>
                <p class="mb-0">Choose a loan product and enter an amount to see the repayments.</p>
            </div>

            <div id="calcResult" class="d-none">
                <div class="calc-stats">
                    <div class="calc-stat"><div class="calc-stat-title">Installment</div><div class="calc-stat-value" id="calc_installment"></div></div>
                    <div class="calc-stat"><div class="calc-stat-title">Total Interest</div><div class="calc-stat-value" id="calc_interest"></div></div>
                    <div class="calc-stat"><div class="calc-stat-title">Total Repayment</div><div class="calc-stat-value" id="calc_total"></div></div>
                    <div class="calc-stat"><div class="calc-stat-title">You Receive</div><div class="calc-stat-value" id="calc_net"></div></div>
                </div>

                <div class="card">
                    <div class="card-header pb-0">
                        <h6 class="mb-0">Repayment Breakdown</h6>
                        <small class="text-muted" id="calc_summary"></small>
                    </div>
                    <div class="table-responsive p-3">
                        <table class="table align-items-center mb-0">
                            <thead><tr><th>Installment</th><th>Payment</th><th>Remaining Balance</th></tr></thead>
                            <tbody id="calc_rows"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?= loan_products_script($products) ?>
<script>
function calcMoney(value) {
    return "UGX " + Math.round(Number(value || 0)).toLocaleString();
}

function calcAlert(message) {
    const box = document.getElementById("calcAlert");
    box.textContent = message;
    box.classList.toggle("d-none", !message);
}

function calcRun() {
    const product = window.LoanProducts.get(document.getElementById("calc_product").value);
    const amount = parseFloat(document.getElementById("calc_amount").value || "0");

    if (!product) { calcAlert("Please choose a loan product."); return; }
    if (!(amount > 0)) { calcAlert("Please enter a valid loan amount."); return; }
    const error = window.LoanProducts.amountError(product, amount);
    if (error) { calcAlert(error); return; }
    calcAlert("");

    const q = window.LoanProducts.quote(product, amount);
    let remaining = q.total;
    let rows = "";
    for (let k = 1; k <= q.installments; k++) {
        const payment = k === q.installments ? remaining : Math.min(q.installment, remaining);
        remaining = Math.max(0, remaining - payment);
        rows += "<tr><td>" + k + "</td><td class=\"fw-bold\">" + calcMoney(payment) + "</td><td>" + calcMoney(remaining) + "</td></tr>";
    }

    document.getElementById("calc_rows").innerHTML = rows;
    document.getElementById("calc_installment").textContent = calcMoney(q.installment);
    document.getElementById("calc_interest").textContent = calcMoney(q.interest);
    document.getElementById("calc_total").textContent = calcMoney(q.total);
    document.getElementById("calc_net").textContent = calcMoney(q.net);
    document.getElementById("calc_summary").textContent = product.term_label + ", "
        + window.LoanProducts.rateLabel(product) + ", " + product.repayment_frequency + " repayments. "
        + (q.fee > 0 ? "Processing fee " + calcMoney(q.fee) + " is taken from the payout. " : "")
        + product.penalty_note + ".";

    document.getElementById("calcResult").classList.remove("d-none");
    document.getElementById("calcEmpty").classList.add("d-none");
}

function calcReset() {
    document.getElementById("calc_product").value = "";
    document.getElementById("calc_amount").value = "";
    calcAlert("");
    document.getElementById("calcResult").classList.add("d-none");
    document.getElementById("calcEmpty").classList.remove("d-none");
}

(function () {
    const select = document.getElementById("calc_product");
    if (!select) return;
    select.addEventListener("change", function () {
        const product = window.LoanProducts.get(this.value);
        const amount = document.getElementById("calc_amount");
        const help = document.getElementById("calc_product_help");
        if (!product) { help.textContent = "The product sets the period, interest, fee and repayments."; return; }
        amount.min = product.minimum_amount;
        if (product.maximum_amount > 0) { amount.max = product.maximum_amount; } else { amount.removeAttribute("max"); }
        help.textContent = "Amount: " + calcMoney(product.minimum_amount)
            + (product.maximum_amount > 0 ? " to " + calcMoney(product.maximum_amount) : " or more") + ".";
    });
})();
</script>

<?php require "footer.php"; ?>
