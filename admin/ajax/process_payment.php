<?php
require_once __DIR__.'/../db.php';
if (session_status()===PHP_SESSION_NONE) session_start();
header('Content-Type: application/json');
require_once dirname(__DIR__, 2) . '/includes/staff_guard.php';
staff_area_require('json');
$lid    =(int)($_POST['loan_id']??0);
$amount =(float)($_POST['amount']??0);
$method =$_POST['payment_method']??'cash';
$notes  =$_POST['notes']??'';
if (!$lid||$amount<=0) { echo json_encode(['success'=>false,'message'=>'Invalid data.']); exit; }
$loan=$conn->query("SELECT * FROM loan WHERE id=$lid LIMIT 1")->fetch_assoc();
if (!$loan) { echo json_encode(['success'=>false,'message'=>'Loan not found.']); exit; }
// Loan officers record payments on their own loans; Esther Kayondo on every loan.
require_once __DIR__ . '/../../includes/officer_assignment.php';
if (!officer_may_record_payment($conn, (int)$lid)) {
    http_response_code(403);
    echo json_encode(['success'=>false,'message'=>'This loan is assigned to another loan officer.']); exit;
}
if (!loan_is_disbursed((string)$loan['status'])) { echo json_encode(['success'=>false,'message'=>'This loan has not been disbursed yet, so it cannot take repayments.']); exit; }
if ($amount>$loan['loan_balance']) { echo json_encode(['success'=>false,'message'=>'Amount exceeds balance.']); exit; }
require_once __DIR__ . '/../../includes/payment_date.php';
try { $date=payment_date_from_form($conn, $loan, $_POST['payment_date']??''); }
catch (DomainException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); exit; }
$conn->begin_transaction();
try {
    $s=$conn->prepare("INSERT INTO payments (loan_id,amount,datetime,status,payment_method,notes) VALUES (?,?,?,'SUCCESSFUL',?,?)");
    $s->bind_param("idsss",$lid,$amount,$date,$method,$notes); $s->execute();
    require_once __DIR__ . '/../../includes/loan_balances.php';
    $nb=loan_balances_after_payment($loan, $amount)['balance'];
    $ns=$nb<=0?'CLEARED':$loan['status'];
    if (payment_is_backdated($date)) payment_date_log($conn, $lid, (int)$s->insert_id, $amount, $date);
    loan_save_payment($conn, $loan, $amount, $ns);
    $conn->commit();
    echo json_encode(['success'=>true,'message'=>$nb<=0?'Payment recorded. Loan is now CLEARED!':'Payment of UGX '.number_format($amount).' recorded successfully.']);
} catch (Exception $e) { $conn->rollback(); echo json_encode(['success'=>false,'message'=>'DB error: '.$e->getMessage()]); }
