<?php
declare(strict_types=1);

/*
 * Reviewing pending loans: approve (send an offer, or approve outright for
 * staff, startup and organisation loans), reject, ask for more information,
 * or delete. Used by admin/review_loan_action.php (website) and the app's
 * admin_review_loan action (backoffice_api.php), so both follow one rule.
 * Only admins (role 1) review loans; callers check that.
 */

require_once dirname(__DIR__) . '/admin/loan_audit.php';
require_once dirname(__DIR__) . '/php/mail-function.php';
require_once __DIR__ . '/loan_offers.php';
require_once __DIR__ . '/loan_products.php';
require_once __DIR__ . '/loan_notifications.php';
require_once __DIR__ . '/organisations.php';
require_once __DIR__ . '/loan_financing.php';
require_once __DIR__ . '/loan_info_requests.php';

const LOAN_REVIEW_ACTIONS = ['approve', 'reject', 'request_info', 'delete'];

function loan_review_mail(string $to, string $subject, string $body): void
{
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
    try { sendEmail($to, $subject, $body, strip_tags($body)); }
    catch (Throwable $e) { error_log('Loan notification email failed: ' . $e->getMessage()); }
}

function loan_review_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Run a side effect that must never undo a committed decision. */
function loan_review_after(string $what, int $loanId, callable $job): void
{
    try { $job(); }
    catch (Throwable $e) { error_log("Loan #{$loanId} {$what} failed: " . $e->getMessage()); }
}

/**
 * Apply one review action to up to 100 loans.
 *
 * $in keys (all optional strings unless noted): comments, reason (reject),
 * info_details and officer_id (int, request_info), delete_reason (delete),
 * offer_choice (requested|system|custom), custom_amount (float),
 * nin_verified (bool), nin_reference, bulk (bool: every loan gets the
 * amount it asked for).
 *
 * @return array{error: string, success: int, skipped: int, explained: int, failed: int, errors: string[]}
 *         error is a message when the input is refused before any loan is touched.
 */
function loan_review_apply(mysqli $conn, int $actorId, int $role, string $action, array $ids, array $in): array
{
    $result = ['error' => '', 'success' => 0, 'skipped' => 0, 'explained' => 0, 'failed' => 0, 'errors' => []];
    $refuse = static function (string $message) use ($result): array {
        $result['error'] = $message;
        return $result;
    };

    if ($role !== 1 || $actorId <= 0) return $refuse('Not authorized to review loans.');
    if (!in_array($action, LOAN_REVIEW_ACTIONS, true)) return $refuse('Invalid action.');
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if (!$ids || count($ids) > 100) return $refuse('Select 1 to 100 valid loans.');

    $text = static fn(string $key, int $max = 4000): string => mb_substr(trim((string)($in[$key] ?? '')), 0, $max, 'UTF-8');
    $comments = $text('comments');
    $reason = $text('reason');
    $infoDetails = $text('info_details');
    $deleteReason = $text('delete_reason');
    $officerId = (int)($in['officer_id'] ?? 0);

    // Approve = send the client an offer. The reviewer picks the applicant's
    // requested amount, the system-calculated amount or a custom amount. Bulk
    // approval offers each applicant the amount they asked for.
    // Only customer loans show the offer choice; staff, startup and organisation
    // approvals send none and approve the requested amount.
    $offerChoice = !empty($in['bulk']) ? 'requested' : ($text('offer_choice', 20) ?: 'requested');
    $customAmount = (float)preg_replace('/[^0-9.]/', '', $text('custom_amount', 30));
    $ninVerified = !empty($in['nin_verified']);
    $ninRef = $text('nin_reference', 100);
    if ($action === 'approve') {
        if (!in_array($offerChoice, ['requested', 'system', 'custom'], true)) return $refuse('Choose the amount to offer.');
        if ($offerChoice === 'custom' && $customAmount < 10000) return $refuse('Enter the amount to offer (at least UGX 10,000).');
        loan_offers_ensure_schema($conn);
        loan_products_ensure_schema($conn);
    }
    if ($action === 'reject' && $reason === '') return $refuse('A rejection reason is required.');
    if ($action === 'delete' && $deleteReason === '') return $refuse('A deletion reason is required.');
    if ($action === 'request_info' && ($infoDetails === '' || $officerId <= 0)) {
        return $refuse('Specify the information needed and select a loan officer.');
    }
    $officer = null;
    if ($action === 'request_info') {
        $s = $conn->prepare('SELECT id, fname, lname, email FROM user WHERE id = ? AND role = 2 LIMIT 1');
        $s->bind_param('i', $officerId);
        $s->execute(); $officer = $s->get_result()->fetch_assoc(); $s->close();
        if (!$officer) return $refuse('The selected officer is not valid.');
    }

    // loan.organisation_id must exist before the per-loan transactions below.
    organisations_ensure_table($conn);

    // Schema the status change needs, fixed up before any transaction (DDL
    // commits implicitly). Some databases rejected loans with a database error
    // and rolled the loan back to Pending: loan.status as an old ENUM, or
    // loan.rejection_reason missing or too short for the reason typed.
    loan_offers_ensure_schema($conn); // also widens an ENUM loan.status
    loan_info_ensure_schema($conn);  // info_request_status, info_requested_at, ...
    $hasRejectionReason = false;
    try {
        $res = $conn->query("SHOW COLUMNS FROM loan LIKE 'rejection_reason'");
        $col = $res ? $res->fetch_assoc() : null;
        if (!$col) {
            $conn->query('ALTER TABLE loan ADD COLUMN rejection_reason TEXT NULL');
        } elseif (!preg_match('/text/i', (string)$col['Type'])) {
            $conn->query('ALTER TABLE loan MODIFY rejection_reason TEXT NULL');
        }
        $hasRejectionReason = true;
    } catch (Throwable $e) {
        error_log('loan.rejection_reason check failed: ' . $e->getMessage());
        $res = $conn->query("SHOW COLUMNS FROM loan LIKE 'rejection_reason'");
        $hasRejectionReason = $res && $res->num_rows > 0;
    }

    $success = 0;
    $skipped = 0;
    $explainedSkips = 0;
    $failed = 0;
    $errors = [];
    foreach ($ids as $id) {
        try {
            $conn->begin_transaction();
            $s = $conn->prepare('SELECT * FROM loan WHERE id = ? FOR UPDATE');
            $s->bind_param('i', $id);
            $s->execute(); $loan = $s->get_result()->fetch_assoc(); $s->close();
            if (!$loan || !in_array(strtoupper(trim((string)$loan['status'])), ['PENDING','INFO_PROVIDED'], true)) {
                $conn->rollback(); $skipped++; continue;
            }
            $oldStatus = (string)$loan['status'];
            $clientId = (int)($loan['client_id'] ?? 0);
            $amount = number_format((float)($loan['amount'] ?? 0), 2);
            $clientType = !empty($loan['organisation_id'])
                ? 'organisation'
                : strtolower(trim((string)($loan['client_type'] ?? '')));
            // Only match user IDs to a client in tables known to use user IDs.
            // Startup IDs belong to the startups table, and must never be treated as user IDs.
            $client = null;
            $noticeUserId = $clientId; // sign-in account for dashboard notices
            if ($clientType === 'customer' || $clientType === 'member') {
                $s = $conn->prepare('SELECT fname, lname, email FROM user WHERE id = ? LIMIT 1');
                $s->bind_param('i', $clientId); $s->execute();
                $client = $s->get_result()->fetch_assoc(); $s->close();
            } elseif ($clientType === 'organisation') {
                // Organisation loans: loan.client_id is organisations.id.
                $org = organisation_find($conn, (int)($loan['organisation_id'] ?? 0) ?: $clientId);
                if ($org) {
                    $client = ['fname' => (string)$org['company_name'], 'lname' => '', 'email' => (string)$org['email']];
                }
            } elseif ($clientType === 'startup') {
                $borrower = loan_borrower($conn, $loan);
                $client = ['fname' => $borrower['name'], 'lname' => '', 'email' => $borrower['email']];
                $noticeUserId = $borrower['user_id'];
            }
            // Missing client_type: never guess across overlapping identifiers.
            $clientName = trim((string)($client['fname'] ?? '') . ' ' . (string)($client['lname'] ?? '')) ?: 'Applicant';
            $clientEmail = (string)($client['email'] ?? '');
            $notification = null;
            $infoRequestEmail = null;
            $officerNotification = null;
            $offerEvent = null;
            $clientNotice = null; // dashboard notice; the email goes out separately
            $staffAmount = (float)($loan['amount'] ?? 0);
            if ($action === 'approve' && $clientType === 'customer') {
                // Mobile/web customers: send an offer the client accepts or rejects.
                $requested = (float)($loan['requested_amount'] ?? 0) ?: (float)($loan['amount'] ?? 0);
                $system = (float)($loan['system_amount'] ?? 0);
                if ($system <= 0) {
                    $s = $conn->prepare('SELECT loan_limit FROM customers WHERE user_id = ? LIMIT 1');
                    $s->bind_param('i', $clientId); $s->execute();
                    $system = (float)($s->get_result()->fetch_assoc()['loan_limit'] ?? 0); $s->close();
                }
                $offer = match ($offerChoice) {
                    'system' => $system,
                    'custom' => $customAmount,
                    default  => $requested,
                };
                if ($offer < 10000) {
                    throw new RuntimeException("offer amount {$offer} too small ({$offerChoice})");
                }

                // Staff may offer less than the product minimum, never more than its maximum.
                $product = loan_product_get($conn, (int)($loan['loan_product_id'] ?? 0));
                if ($product) {
                    $limitError = loan_staff_amount_error($product, $offer);
                    if ($limitError !== '') {
                        $conn->rollback(); $skipped++; $explainedSkips++;
                        if (count($errors) < 5) $errors[] = '#'.$id.' ('.$limitError.')';
                        continue;
                    }
                }

                // NIN must be checked (Laboremus STREAMLINE Flex) once per client.
                $s = $conn->prepare('SELECT nin, nin_verified_at FROM customers WHERE user_id = ? LIMIT 1');
                $s->bind_param('i', $clientId); $s->execute();
                $cust = $s->get_result()->fetch_assoc() ?: []; $s->close();
                if (empty($cust['nin_verified_at'])) {
                    if (!$ninVerified) {
                        $conn->rollback(); $skipped++; $explainedSkips++;
                        if (count($errors) < 5) $errors[] = '#'.$id.' (NIN not verified)';
                        continue;
                    }
                    $s = $conn->prepare('UPDATE customers SET nin_verified_at = NOW(), nin_verified_by = ?, nin_verification_ref = ? WHERE user_id = ?');
                    $s->bind_param('isi', $actorId, $ninRef, $clientId); $s->execute(); $s->close();
                }

                $period = max(1, (int)($loan['loan_period'] ?? 1));
                $unit = loan_term_unit((string)($loan['loan_period_unit'] ?? 'month'));
                // The product's current processing fee applies when the offer is sent,
                // so fee changes on Loan Products reach requests still pending.
                if ($product) {
                    $loan['processing_fee'] = $product['processing_fee'];
                }
                $quote = loan_quote_for_loan($conn, $loan, $offer);
                $rate = $quote['interest_rate'];
                $rateText = rtrim(rtrim(number_format($rate, 2), '0'), '.') . '%'
                    . (($quote['interest_rate_basis'] ?? '') === 'per_month' ? ' per month' : '') . ' interest';
                $installments = (int)$quote['installments'];
                $installmentAmount = (float)$quote['installment_amount'];
                $interest = $quote['interest'];
                $total = $quote['total_repayment'];
                $fee = min($quote['processing_fee'], $offer);
                $dueDate = loan_term_due_date($period, $unit);
                $newStatus = 'OFFERED';
                $staffAmount = $offer;
                $s = $conn->prepare("
                    UPDATE loan
                    SET status = ?, amount = ?, offer_amount = ?, offer_choice = ?, offered_by = ?, offered_at = NOW(),
                        requested_amount = COALESCE(requested_amount, ?), system_amount = COALESCE(system_amount, ?),
                        principal_balance = ?, interest = ?, interest_balance = ?, interest_rate = ?,
                        outstanding_balance = ?, loan_balance = ?, processing_fee = ?, due_date = ?,
                        installment_count = ?, installment_amount = ?, updated_at = NOW()
                    WHERE id = ? AND UPPER(TRIM(status)) IN ('PENDING','INFO_PROVIDED')
                ");
                $s->bind_param('sddsidddddddddsidi',
                    $newStatus, $offer, $offer, $offerChoice, $actorId,
                    $requested, $system,
                    $offer, $interest, $interest, $rate,
                    $total, $total, $fee, $dueDate, $installments, $installmentAmount, $id);
                $auditAction = 'approved';
                $auditReason = 'Offer ' . loan_money($offer) . ' (' . $offerChoice . '; requested ' . loan_money($requested)
                    . ', system ' . loan_money($system) . ')' . ($ninRef !== '' ? '; NIN ref ' . $ninRef : '');
                $offerEvent = [
                    'title' => 'Your loan offer is ready - Nsimbi Impact',
                    'body'  => "Dear {$clientName}, we can offer you a loan of " . loan_money($offer)
                        . ' for ' . $quote['term_label'] . '. You will repay ' . loan_money($total)
                        . ' (including ' . $rateText . ')'
                        . ($installments > 1 ? ', in ' . $installments . ' ' . ($quote['repayment_frequency'] ?? 'monthly') . ' installments of about ' . loan_money($installmentAmount) : '') . '.'
                        . (($quote['penalty_rate'] ?? 0) > 0 ? ' Late payment: ' . rtrim(rtrim(number_format((float)$quote['penalty_rate'], 2), '0'), '.') . '% of the unpaid balance for every 30 days overdue.' : '')
                        . ' A processing fee of ' . loan_money($fee) . ' is taken from the payout, so you will receive '
                        . loan_money($offer - $fee) . '. Open the Nsimbi app to accept or reject this offer.'
                        . ($comments !== '' ? "\n\n" . $comments : ''),
                ];
            } elseif ($action === 'approve') {
                // Staff, startup and organisation loans have no offer step: approved
                // loans wait on the Disbursement page. Recording the payout there
                // makes them OUTSTANDING and starts the repayment period.
                $period = max(1, min(120, (int)($loan['loan_period'] ?? 1)));
                $isStartupOrOrganisation = (int)($loan['organisation_id'] ?? 0) > 0
                    || in_array(strtolower(trim((string)($loan['client_type'] ?? ''))), ['startup', 'organisation'], true);
                // Startup / organisation loans keep the tiered rate they were created with;
                // staff loans keep the rate of the loan product they were requested on.
                $rate = $isStartupOrOrganisation ? startup_loan_rate($period) : (float)($loan['interest_rate'] ?? 0);
                $rateNote = (int)($loan['loan_product_id'] ?? 0) > 0 ? '% per month' : '%';
                $dueDate = loan_term_due_date($period, (string)($loan['loan_period_unit'] ?? 'month'));
                $newStatus = 'APPROVED';
                $s = $conn->prepare("UPDATE loan SET status = ?, interest_rate = ?, due_date = ? WHERE id = ? AND UPPER(TRIM(status)) IN ('PENDING','INFO_PROVIDED')");
                $s->bind_param('sdsi', $newStatus, $rate, $dueDate, $id);
                $auditAction = 'approved'; $auditReason = null;
                $fee = min((float)($loan['processing_fee'] ?? 0), (float)($loan['amount'] ?? 0));
                $payoutText = ($fee > 0
                    ? 'After the processing fee of ' . loan_money($fee) . ', ' . loan_money((float)$loan['amount'] - $fee) . ' will be sent to you.'
                    : 'The money will be sent to you.')
                    . ' Your repayment period starts on the day it is sent.';
                $clientNotice = ['loan_approved', 'Your loan has been approved',
                    "Dear {$clientName}, your loan #{$id} of UGX {$amount} has been approved. Interest rate: {$rate}{$rateNote}. {$payoutText}"
                    . ($comments !== '' ? "\n\n" . $comments : '')];
                $notification = ['Your Loan Has Been Approved - Nsimbi Impact',
                    '<h3>Dear '.loan_review_html($clientName).',</h3><p>Your loan of UGX '.loan_review_html($amount).' has been approved.</p><p>Interest rate: '.loan_review_html((string)$rate).$rateNote.'</p><p>'.loan_review_html($payoutText).'</p><p>'.nl2br(loan_review_html($comments)).'</p>'.loan_notify_track_html($clientType)];
            } elseif ($action === 'reject') {
                $newStatus = 'REJECTED';
                if ($hasRejectionReason) {
                    $s = $conn->prepare("UPDATE loan SET status = ?, rejection_reason = ? WHERE id = ? AND UPPER(TRIM(status)) IN ('PENDING','INFO_PROVIDED')");
                    $s->bind_param('ssi', $newStatus, $reason, $id);
                } else {
                    // The reason is still kept in the audit trail.
                    $s = $conn->prepare("UPDATE loan SET status = ? WHERE id = ? AND UPPER(TRIM(status)) IN ('PENDING','INFO_PROVIDED')");
                    $s->bind_param('si', $newStatus, $id);
                }
                $auditAction = 'rejected'; $auditReason = $reason;
                $clientNotice = ['loan_rejected', 'Your loan request was rejected',
                    "Dear {$clientName}, your loan request #{$id} of UGX {$amount} was rejected.\n\nReason: {$reason}"];
                $notification = ['Your Loan Request Was Rejected - Nsimbi Impact',
                    '<h3>Dear '.loan_review_html($clientName).',</h3><p>Your request of UGX '.loan_review_html($amount).' was rejected.</p><p>Reason: '.nl2br(loan_review_html($reason)).'</p>'.loan_notify_track_html($clientType)];
                $assigned = (int)($loan['assigned_officer_id'] ?? 0);
                if ($assigned > 0) $officerNotification = [$assigned, 'loan_rejected', "Loan #{$id} rejected. Reason: {$reason}"];
            } elseif ($action === 'request_info') {
                // The loan keeps its status: the client edits the application and
                // attaches the files (includes/loan_info_requests.php).
                $newStatus = $oldStatus;
                $s = $conn->prepare("
                    UPDATE loan
                    SET assigned_officer_id = ?, info_request_details = ?, officer_response = NULL,
                        info_request_status = 'requested', info_requested_at = NOW(),
                        info_provided_at = NULL, info_client_response = NULL
                    WHERE id = ? AND UPPER(TRIM(status)) IN ('PENDING','INFO_PROVIDED')
                ");
                $s->bind_param('isi', $officerId, $infoDetails, $id);
                $auditAction = 'info_requested'; $auditReason = $infoDetails;
                $officerNotification = [$officerId, 'loan_info_requested', "More information was requested from the client for loan #{$id} ({$clientName}): {$infoDetails}"];
                $infoRequestEmail = [$id, $infoDetails, $officer];
                $clientNotice = ['loan_info_requested', 'More information needed for your loan',
                    "Dear {$clientName}, before we can decide on your loan request #{$id} of UGX {$amount}, please send us:\n\n{$infoDetails}\n\n"
                    . 'Open the loan in your account to add the information or documents.'];
            } else {
                // Soft delete, preserving the loan and audit trail for accountability.
                // The loan.status column must accept the value DELETED (VARCHAR or suitable ENUM).
                $newStatus = 'DELETED';
                $s = $conn->prepare("UPDATE loan SET status = ? WHERE id = ? AND UPPER(TRIM(status)) IN ('PENDING','INFO_PROVIDED')");
                $s->bind_param('si', $newStatus, $id);
                $auditAction = 'deleted'; $auditReason = $deleteReason;
            }
            $s->execute(); $changed = $s->affected_rows; $s->close();
            if ($changed !== 1) { $conn->rollback(); $skipped++; continue; }
            // Commit the decision on its own. The audit entry, officer message
            // and emails below used to run inside this transaction, so any error
            // in them rolled the loan back to Pending (the audit trail, on a
            // non-transactional table, still said "rejected").
            $conn->commit();
            $success++;
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('Loan action '.$action.' on #'.$id.': '.$e->getMessage());
            $failed++;
            if (count($errors) < 5) $errors[] = '#'.$id.' ('.mb_substr($e->getMessage(), 0, 160).')';
            continue;
        }

        loan_review_after('audit entry', $id, static fn() => logLoanAudit($conn, $id, $actorId, $role, $auditAction,
            $comments !== '' ? $comments : null, $auditReason, $oldStatus, $newStatus));
        if ($action === 'approve' && in_array($clientType, ['customer','member'], true)) {
            loan_review_after('request message update', $id, static function () use ($conn, $clientId): void {
                $s = $conn->prepare("UPDATE loan_messages SET message_type = 'loan_approved', is_read = 1 WHERE user_id = ? AND message_type = 'loan_request'");
                if ($s) { $s->bind_param('i', $clientId); $s->execute(); $s->close(); }
            });
        }
        if ($officerNotification) {
            loan_review_after('officer message', $id, static fn() => notifyUser($conn, $officerNotification[0], $id, $officerNotification[1], $officerNotification[2]));
        }
        // Dashboard notice for the borrower's sign-in account (organisations have no portal).
        if ($clientNotice && $noticeUserId > 0 && in_array($clientType, ['customer', 'member', 'startup'], true)) {
            loan_review_after('client notice', $id, static fn() => loan_client_notice_record($conn, $noticeUserId, $id, ...$clientNotice));
        }
        if ($offerEvent) {
            loan_review_after('offer notification', $id, static fn() => loan_notify_client($conn, $clientId, $id, 'loan_offer', $offerEvent['title'], $offerEvent['body']));
        }
        if ($infoRequestEmail) {
            loan_info_notify_requested($conn, $infoRequestEmail[0], $infoRequestEmail[1], $infoRequestEmail[2]);
        }
        if ($notification) {
            // Client email after the response, so slow mail can't stop a bulk
            // action part-way through the selection.
            loan_notify_defer(static fn() => loan_review_mail($clientEmail, $notification[0], $notification[1]));
        }
        // Staff emails: officer (+ accountants on approval). Sent after the response.
        if ($action !== 'delete') {
            loan_review_after('staff notification', $id, static fn() => loan_notify_decision($conn, $id, $action, [
                'comments'     => $comments,
                'reason'       => $reason,
                'info_details' => $infoDetails,
                'offer_amount' => $staffAmount,
                'new_status'   => $newStatus,
            ]));
        }
    }

    return ['error' => '', 'success' => $success, 'skipped' => $skipped, 'explained' => $explainedSkips, 'failed' => $failed, 'errors' => $errors];
}

/** The website's one-line summary of a loan_review_apply() result. */
function loan_review_summary(array $r): string
{
    if ($r['error'] !== '') {
        return $r['error'];
    }
    return "{$r['success']} loan(s) processed. {$r['skipped']} skipped. {$r['failed']} failed."
        . ($r['errors'] ? ' Not processed: ' . implode(', ', $r['errors']) . '.' : '')
        . ($r['failed'] ? ' Check server logs.' : '')
        . ($r['skipped'] > $r['explained'] ? ' Loans that are no longer pending are skipped.' : '');
}
