<?php
require "db.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Only a signed-in admin (role 1) may delete staff borrowers.
if (!isset($_SESSION['logged_in']) || (int)($_SESSION['role'] ?? 0) !== 1) {
    header("Location: ../login.php");
    exit;
}

if (isset($_GET['staff']) && is_numeric($_GET['staff'])) {
    $staff_id = (int) $_GET['staff'];

    mysqli_begin_transaction($conn);

    try {

        $stmt1 = mysqli_prepare($conn, "DELETE m FROM members m JOIN user u ON u.id = m.user_id WHERE m.user_id = ? AND u.role = 4");
        mysqli_stmt_bind_param($stmt1, "i", $staff_id);
        mysqli_stmt_execute($stmt1);

        // Staff borrowers only (role 4): this must never remove an admin or officer account.
        $stmt2 = mysqli_prepare($conn, "DELETE FROM user WHERE id = ? AND role = 4");
        mysqli_stmt_bind_param($stmt2, "i", $staff_id);
        mysqli_stmt_execute($stmt2);

        mysqli_commit($conn);

        header("Location: staff.php?msg=staff+deleted+successfully");
        exit();
    } catch (Exception $e) {
        mysqli_rollback($conn);
        echo "<div class='alert alert-danger'>Error deleting staff: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
} else {
    echo "<div class='alert alert-warning'>Invalid staff ID.</div>";
}

require "footer.php";
?>
