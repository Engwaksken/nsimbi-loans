<?php 
require "nav-head.php";
$current_user_role = isset($_SESSION['role']) ? $_SESSION['role'] : 0;

// Staff loans only (organisation loans are not staff); officers see their own loans.
// Staff borrowers only: loans whose client is in members (user ids are unique,
// so customers' loans never match).
$lget = mysqli_query($conn, 'SELECT loan.* FROM loan INNER JOIN members ON members.user_id = loan.client_id'
    . ' WHERE loan.status="PENDING" AND loan.organisation_id IS NULL' . officer_loan_sql('loan') . ' ORDER BY loan.id DESC');

$phead = "STAFF PENDING LOANS";              
?>

<div class="container-fluid py-4">
  <div class="row">
    <div class="col-12">
      <div class="card mb-4">
    
        <div class="card-header d-flex justify-content-between align-items-center pb-0">
          <h6 class="mb-0"><?php echo htmlspecialchars($phead); ?></h6>
          <button class="btn btn-sm bg-gradient-success" onclick="download_table_as_csv('report')">
            <i class="fas fa-file-csv me-1"></i> Export CSV
          </button>
        </div>

        <div class="card-body px-0 pt-0 pb-2">
          <div class="table-responsive p-0">
            <table class="table align-items-center mb-0" id="report">
              <thead>
                <tr>
                  <th class="text-uppercase text-secondary text-xxs font-weight-bolder opacity-7">#</th>
                  <th class="text-uppercase text-secondary text-xxs font-weight-bolder opacity-7">Staff</th>
                    <th class="text-uppercase text-secondary text-xxs font-weight-bolder opacity-7">Employer</th>
                  <th class="text-uppercase text-secondary text-xxs font-weight-bolder opacity-7 ps-2">Department</th>
                  <th class="text-uppercase text-secondary text-xxs font-weight-bolder opacity-7 ps-2">Amount</th>
                  <th class="text-uppercase text-secondary text-xxs font-weight-bolder opacity-7 ps-2">Loan Period (Months)</th>
                  <th class="text-center text-uppercase text-secondary text-xxs font-weight-bolder opacity-7">Request Date</th>
                  <th class="text-center text-uppercase text-secondary text-xxs font-weight-bolder opacity-7">Action</th>
                </tr>
              </thead>
              <tbody>
                <?php
                $counter =1;
                while ($lfect = mysqli_fetch_assoc($lget)) {
                    $client_id = mysqli_real_escape_string($conn, $lfect['client_id']);

                    $client_get = mysqli_query($conn, "
                        SELECT members.*, user.fname AS fname, user.lname AS lname FROM members 
                        JOIN user ON members.user_id = user.id WHERE members.user_id = '$client_id'");

                    $cfect = mysqli_fetch_assoc($client_get);
                    $full_name = isset($cfect['fname'], $cfect['lname']) 
                        ? $cfect['fname'] . ' ' . $cfect['lname'] 
                        : 'N/A';
                ?>
                <tr>
                  <td>
                    <div class="d-flex px-2 py-1">
                      <div class="d-flex flex-column justify-content-center">
                        <h6 class="mb-0 text-sm"><?php echo $counter++; ?></h6>
                      </div>
                    </div>
                  </td>
                  <td>
                    <div class="d-flex px-2 py-1">
                      <div class="d-flex flex-column justify-content-center">
                        <h6 class="mb-0 text-sm"><?php echo htmlspecialchars($full_name); ?></h6>
                      </div>
                    </div>
                  </td>
<td>
                    <p class="text-xs font-weight-bold mb-0"><?php echo htmlspecialchars($cfect['employer']); ?></p>
                  </td>
                  <td>
                    <p class="text-xs font-weight-bold mb-0"><?php echo htmlspecialchars($cfect['department']); ?></p>
                  </td>
                  <td>
                    <p class="text-xs font-weight-bold mb-0"><?php echo number_format($lfect['amount']); ?></p>
                  </td>

                  <td>
                    <p class="text-xs font-weight-bold mb-0"><?php echo htmlspecialchars($lfect['loan_period']); ?></p>
                  </td>

                  <td class="align-middle text-center">
                    <span class="text-secondary text-xs font-weight-bold"><?php echo htmlspecialchars($lfect['datetime']); ?></span>
                  </td>
 <?php if ($current_user_role == 1): ?>
                 <td class="align-middle text-center">
  <button class="badge badge-sm bg-info border-0" title="Approve" onclick="openApproveModal('<?php echo $lfect['id']; ?>')"><i class="fa fa-edit"></i></button>
  <button class="badge badge-sm bg-danger border-0" title="Reject" onclick="openRejectModal('<?php echo $lfect['id']; ?>')"> <i class="fa fa-times"></i>
  </button></td>
 <?php endif; ?>
                </tr>
                <?php } ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
<div class="modal-overlay psl-modal" id="approveModal" aria-hidden="true">
  <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="approveModalLabel">
    <form method="POST" action="loan_approved.php">
      <input type="hidden" name="loan_id" id="approveLoanId">
        <div class="modal-header">
          <div class="modal-title"><div class="modal-ico"><i class="fas fa-check"></i></div>
            <span class="modal-title-text" id="approveModalLabel">Confirm Approval</span></div>
          <button type="button" class="modal-close" data-psl-close aria-label="Close"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body text-success">
          Are you sure you want to approve this loan request?
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-ghost" data-psl-close>Cancel</button>
          <button type="submit" class="btn btn-info">Approve</button>
        </div>
    </form>
  </div>
</div>

<div class="modal-overlay psl-modal" id="rejectModal" aria-hidden="true">
  <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="rejectModalLabel">
    <form method="GET" action="loan_rejected.php">
      <input type="hidden" name="id" id="rejectLoanId">
        <div class="modal-header">
          <div class="modal-title"><div class="modal-ico"><i class="fas fa-times"></i></div>
            <span class="modal-title-text" id="rejectModalLabel">Confirm Rejection</span></div>
          <button type="button" class="modal-close" data-psl-close aria-label="Close"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body text-danger">
          Are you sure you want to reject this loan request?
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-ghost" data-psl-close>Cancel</button>
          <button type="submit" class="btn btn-danger">Reject</button>
        </div>
    </form>
  </div>
</div>

<script>
  function pslOpenModal(id) {
    var m = document.getElementById(id);
    if (!m) return;
    if (window.Modal) { Modal.open(id); } else { m.classList.add('open'); }
    m.setAttribute('aria-hidden', 'false');
  }

  function pslCloseModal(m) {
    if (window.Modal) { Modal.close(m.id); } else { m.classList.remove('open'); }
    m.setAttribute('aria-hidden', 'true');
  }

  function openApproveModal(loanId) {
    document.getElementById('approveLoanId').value = loanId;
    pslOpenModal('approveModal');
  }

  function openRejectModal(loanId) {
    document.getElementById('rejectLoanId').value = loanId;
    pslOpenModal('rejectModal');
  }

  document.addEventListener('click', function (e) {
    var modal = e.target.closest('.psl-modal');
    if (modal && (e.target === modal || e.target.closest('[data-psl-close]'))) pslCloseModal(modal);
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') document.querySelectorAll('.psl-modal.open').forEach(pslCloseModal);
  });
</script>

<?php require "footer.php"; ?>
