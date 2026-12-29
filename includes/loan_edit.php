<?php
declare(strict_types=1);

/*
 * Admins (role 1) edit a loan that has not been paid out: amount, loan
 * product and reason. Everything is priced again from the new amount.
 * Used by admin/edit_loan_action.php and the app (backoffice_api.php).
 *
 *  - Pending / info requested / info provided: the request itself changes.
 *  - Offered, or approved for a client (customer): the client gets a fresh
 *    offer to accept or reject before the accountant can pay out.
 *  - Approved staff, startup or organisation loans stay approved.
 */

require_once dirname(__DIR__) . '/admin/loan_audit.php';
require_once __DIR__ . '/loan_offers.php';
require_once __DIR__ . '/loan_products.php';
require_once __DIR__ . '/loan_workflow.php';

const LOAN_EDITABLE_STATUSES = ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED', 'APPROVED'];

/** client, member, startup or organisation. */
function loan_edit_type(array $loan): string
{
    return (int)($loan['organisation_id'] ?? 0) > 0 ? 'organisation' : strtolower(trim((string)($loan['client_type'] ?? '')));
}

/** The product category the borrower may choose from, or null when the product cannot be changed. */
function loan_edit_category(mysqli $conn, array $loan): ?string
{
    $type = loan_edit_type($loan);
    if ($type === 'member') {
        return loan_is_staff_business($loan) ? 'business' : 'staff';
    }
    if ($type !== 'customer') {
        return null;
    }
    if (!loan_table_has_column($conn, 'customers', 'client_category')) {
        return 'business';
    }
    $clientId = (int)($loan['client_id'] ?? 0);
    $s = $conn->prepare('SELECT client_category FROM customers WHERE user_id = ? LIMIT 1');
    $s->bind_param('i', $clientId);
    $s->execute();
    $category = ($s->get_result()->fetch_assoc()['client_category'] ?? '') === 'new_onboarded' ? 'new_onboarded' : 'business';
    $s->close();
    return $category;
}

/** The loan products the loan may be moved to (empty when it cannot change). */
function loan_edit_products(mysqli $conn, array $loan): array
{
    $category = loan_edit_category($conn, $loan);
    return $category === null ? [] : loan_products_for_client($conn, $category);
}

/**
 * Saves the edit and tells the client when they get a new offer.
 *
 * @throws DomainException with a message for the admin
 * @return array{message: string, offered: bool, status: string}
 */
function loan_edit_apply(mysqli $conn, int $actorId, int $role, int $loanId, float $amount, int $productId, string $reason, string $note): array
{
    if ($role !== 1 || $actorId <= 0) {
        throw new DomainException('Only administrators can edit loans.');
    }
    if ($amount < 10000 || $amount > 1000000000) {
        throw new DomainException('Enter an amount of at least UGX 10,000.');
    }
    $reason = trim($reason);
    $note = mb_substr(trim($note), 0, 1000);
    loan_offers_ensure_schema($conn);

    $notifyOffer = null;
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT * FROM loan WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $loanId);
        $stmt->execute();
        $loan = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $status = strtoupper(trim((string)($loan['status'] ?? '')));
        if (!$loan || !in_array($status, LOAN_EDITABLE_STATUSES, true)) {
            throw new DomainException('Only loans that have not been paid out can be edited.');
        }

        $clientType = loan_edit_type($loan);
        $clientId = (int)($loan['client_id'] ?? 0);

        // Loan product: a new one from the list for this borrower, or the current one.
        $product = null;
        $currentProductId = (int)($loan['loan_product_id'] ?? 0);
        if ($productId > 0 && $productId !== $currentProductId) {
            $category = loan_edit_category($conn, $loan);
            if ($category === null) {
                throw new DomainException('The loan product can only be changed on client and staff loans.');
            }
            $product = loan_product_for_request($conn, $productId, $category);
            if (!$product) {
                throw new DomainException('That loan product is not available for this borrower.');
            }
        }
        $limitsProduct = $product ?? ($currentProductId > 0 ? loan_product_get($conn, $currentProductId) : null);
        if ($limitsProduct) {
            $limitError = loan_staff_amount_error($limitsProduct, $amount);
            if ($limitError !== '') {
                throw new DomainException($limitError);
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
        if ($e instanceof DomainException) {
            throw $e;
        }
        error_log("Loan #{$loanId} edit failed: " . $e->getMessage());
        throw new RuntimeException('Could not save the changes. Please try again.', 0, $e);
    }

    if ($notifyOffer === null) {
        return ['message' => 'Loan updated.', 'offered' => false, 'status' => $newStatus];
    }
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
    return ['message' => 'Loan updated. The client has been sent the new offer to accept or reject.', 'offered' => true, 'status' => $newStatus];
}
