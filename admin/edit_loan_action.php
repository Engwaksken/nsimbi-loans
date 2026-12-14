<?php
declare(strict_types=1);

/*
 * Admins (role 1) edit a loan that has not been paid out: amount, loan
 * product and reason. Everything is priced again from the new amount.
 *
 *  - Pending / info requested / info provided: the request itself changes.
 *  - Offered, or approved for a client (customer): the client gets a fresh
 *    offer to accept or reject before the accountant can pay out.
 *  - Approved staff, startup or organisation loans stay approved.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/loan_audit.php';
require_once dirname(__DIR__) . '/includes/loan_offers.php';
require_once dirname(__DIR__) . '/includes/loan_products.php';
require_once dirname(__DIR__) . '/includes/loan_workflow.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

const EDITABLE_LOAN_STATUSES = ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED', 'APPROVED'];

$loanId = (int)($_POST['loan_id'] ?? 0);
$back = static function (string $message, string $type) use ($loanId): void {
    $_SESSION['view_loan_flash'] = [$message, $type];
    header('Location: view_loan.php?id=' . $loanId, true, 303);
    exit;
};

$role = (int)($_SESSION['role'] ?? 0);
$actorId = (int)($_SESSION['user_id'] ?? 0);
if (empty($_SESSION['logged_in']) || $role !== 1 || $actorId <= 0) {
    header('Location: dashboard.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $loanId <= 0) {
    header('Location: loans.php');
    exit;
}
if (!hash_equals((string)($_SESSION['edit_loan_csrf'] ?? ''), (string)($_POST['csrf_token'] ?? ''))) {
    $back('Your session expired. Please try again.', 'error');
}

loan_offers_ensure_schema($conn);

$amount = (float)preg_replace('/[^0-9.]/', '', (string)($_POST['amount'] ?? ''));
$productId = (int)($_POST['product_id'] ?? 0);
$reason = trim((string)($_POST['reason'] ?? ''));
$note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 1000);

if ($amount < 10000 || $amount > 1000000000) {
    $back('Enter an amount of at least UGX 10,000.', 'error');
}

$notifyOffer = null;
try {
    $conn->begin_transaction();
    $stmt = $conn->prepare('SELECT * FROM loan WHERE id = ? FOR UPDATE');
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $loan = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $status = strtoupper(trim((string)($loan['status'] ?? '')));
    if (!$loan || !in_array($status, EDITABLE_LOAN_STATUSES, true)) {
        $conn->rollback();
        $back('Only loans that have not been paid out can be edited.', 'error');
    }

    $clientType = (int)($loan['organisation_id'] ?? 0) > 0
        ? 'organisation'
        : strtolower(trim((string)($loan['client_type'] ?? '')));
    $clientId = (int)($loan['client_id'] ?? 0);

    // Loan product: a new one from the list for this borrower, or the current one.
    $product = null;
    $currentProductId = (int)($loan['loan_product_id'] ?? 0);
    if ($productId > 0 && $productId !== $currentProductId) {
        $category = 'staff';
        if ($clientType === 'customer') {
            $category = 'business';
            if (loan_table_has_column($conn, 'customers', 'client_category')) {
                $s = $conn->prepare('SELECT client_category FROM customers WHERE user_id = ? LIMIT 1');
                $s->bind_param('i', $clientId);
                $s->execute();
                $category = ($s->get_result()->fetch_assoc()['client_category'] ?? '') === 'new_onboarded' ? 'new_onboarded' : 'business';
                $s->close();
            }
        } elseif ($clientType !== 'member') {
            $conn->rollback();
            $back('The loan product can only be changed on client and staff loans.', 'error');
        }
        $product = loan_product_for_request($conn, $productId, $category);
        if (!$product) {
            $conn->rollback();
            $back('That loan product is not available for this borrower.', 'error');
        }
    }
    $limitsProduct = $product ?? ($currentProductId > 0 ? loan_product_get($conn, $currentProductId) : null);
    if ($limitsProduct) {
        $limitError = loan_product_amount_error($limitsProduct, $amount);
        if ($limitError !== '') {
            $conn->rollback();
            $back($limitError, 'error');
        }
    }

    [$columns, $quote] = loan_reprice_columns($conn, $loan, $amount, $product);
    if ($reason !== '') {
        $columns['notes'] = ['s', mb_substr($reason, 0, 5000)];
    }

    $oldAmount = (float)($loan['amount'] ?? 0);
    $termsChanged = abs($oldAmount - $amount) >= 1 || $product !== null;
    $newStatus = $status;

    if (in_array($status, ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED'], true)) {
        // The request itself is corrected.
        $columns['requested_amount'] = ['d', $amount];
    } elseif ($clientType === 'customer' && ($status === 'OFFERED' || $termsChanged)) {
        // The client accepts or rejects the changed loan before it is paid out.
        $newStatus = 'OFFERED';
        $columns['status'] = ['s', $newStatus];
        $columns['offer_amount'] = ['d', $amount];
        $columns['offer_choice'] = ['s', 'custom'];
        $columns['offered_by'] = ['i', $actorId];
        $columns['offered_at'] = ['s', date('Y-m-d H:i:s')];
        $columns['offer_response_at'] = ['s', null];
        $notifyOffer = $quote;
    }

    loan_update_while_status($conn, $loanId, $columns, [$status]);

    $changes = [];
    if (abs($oldAmount - $amount) >= 1) {
        $changes[] = 'amount ' . loan_money($oldAmount) . ' to ' . loan_money($amount);
    }
    if ($product) {
        $changes[] = 'product to ' . $product['name'];
    }
    if ($reason !== '' && $reason !== trim((string)($loan['notes'] ?? ''))) {
        $changes[] = 'reason';
    }
    $comment = 'Edited by admin: ' . ($changes ? implode(', ', $changes) : 'no changes') . ($note !== '' ? '. ' . $note : '');
    logLoanAudit($conn, $loanId, $actorId, $role, 'loan_edited', $comment, null, $status, $newStatus);

    $conn->commit();
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    error_log("Loan #{$loanId} edit failed: " . $e->getMessage());
    $back('Could not save the changes. Please try again.', 'error');
}

if ($notifyOffer !== null) {
    try {
        $borrower = loan_borrower($conn, $loan);
        loan_notify_client(
            $conn,
            $clientId,
            $loanId,
            'offer_updated',
            'Your loan offer has changed - Nsimbi Impact',
            'Dear ' . $borrower['name'] . ', your loan offer has been updated to ' . loan_money($amount)
            . ' for ' . $notifyOffer['term_label'] . '. You will repay ' . loan_money($notifyOffer['total_repayment'])
            . '. A processing fee of ' . loan_money(min($notifyOffer['processing_fee'], $amount)) . ' is taken from the payout, so you will receive '
            . loan_money(max(0.0, $amount - $notifyOffer['processing_fee'])) . '. Open the Nsimbi app or your portal to accept or reject it.'
            . ($note !== '' ? "\n\n" . $note : '')
        );
    } catch (Throwable $e) {
        error_log("Loan #{$loanId} edit notification failed: " . $e->getMessage());
    }
    $back('Loan updated. The client has been sent the new offer to accept or reject.', 'success');
}

$back('Loan updated.', 'success');
