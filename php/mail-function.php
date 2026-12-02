<?php
/*
 * Outgoing email (PHPMailer over SMTP) for the whole platform.
 *
 * SMTP settings come from the root .env when MAIL_HOST is set:
 *   MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_ENCRYPTION,
 *   MAIL_FROM_ADDRESS, MAIL_FROM_NAME
 * otherwise from the email_settings table (first row).
 *
 * Encryption follows the port: 465 uses SSL, 587 uses STARTTLS (TLS),
 * whatever the setting says, because the other combination cannot connect.
 * Admin > System > Email shows the settings in use and sends a test email.
 */
require_once __DIR__ . '/../mail/PHPMailerAutoload.php';
require_once __DIR__ . '/db.php';

/**
 * A working database connection for reading email_settings. Mail is often
 * sent after the page has finished (and some pages close $conn by then), so
 * open a separate connection when the page's one is gone.
 */
function mail_db(): ?mysqli
{
    global $conn;
    static $own = null;
    try {
        if ($conn instanceof mysqli && @$conn->query('SELECT 1')) {
            return $conn;
        }
    } catch (Throwable $ignored) {
        // Closed connection: fall through.
    }
    if ($own instanceof mysqli) {
        return $own;
    }
    try {
        $port = (int)(getenv('DB_PORT') ?: 3306);
        $pass = getenv('DB_PASS');
        $own = new mysqli((string)(getenv('DB_HOST') ?: 'localhost'), (string)getenv('DB_USER'),
            $pass !== false ? (string)$pass : (string)(getenv('DB_PASSWORD') ?: ''), (string)getenv('DB_NAME'), $port);
        $own->set_charset('utf8mb4');
        return $own;
    } catch (Throwable $e) {
        error_log('Mail: could not connect to the database for email settings: ' . $e->getMessage());
        return null;
    }
}

/** SSL for port 465, TLS (STARTTLS) for 587, otherwise the setting ('' = none). */
function mail_encryption(int $port, string $secure): string
{
    if ($port === 465) return 'ssl';
    if ($port === 587) return 'tls';
    $secure = strtolower(trim($secure));
    if (in_array($secure, ['ssl', 'smtps'], true)) return 'ssl';
    if (in_array($secure, ['none', 'off', 'false', '0'], true)) return '';
    return 'tls';
}

/**
 * SMTP settings in use: host, port, user, password, secure, from_email,
 * from_name, source ('env' or 'database').
 */
function mail_settings(): array
{
    $env = static fn(string $k): string => trim((string)(getenv($k) ?: ''));
    if ($env('MAIL_HOST') !== '') {
        $s = [
            'host' => $env('MAIL_HOST'), 'port' => $env('MAIL_PORT'), 'user' => $env('MAIL_USERNAME'),
            'password' => (string)(getenv('MAIL_PASSWORD') ?: ''), 'secure' => $env('MAIL_ENCRYPTION'),
            'from_email' => $env('MAIL_FROM_ADDRESS'), 'from_name' => $env('MAIL_FROM_NAME'), 'source' => 'env',
        ];
    } else {
        $db = mail_db();
        if (!$db) {
            throw new Exception('No MAIL_HOST in .env and the database is not available.');
        }
        $row = $db->query('SELECT smtp_host, smtp_port, smtp_user, smtp_password, smtp_secure, from_email, from_name FROM email_settings LIMIT 1')->fetch_assoc();
        if (!$row) {
            throw new Exception('No MAIL_HOST in .env and the email_settings table is empty.');
        }
        $s = [
            'host' => trim((string)$row['smtp_host']), 'port' => trim((string)$row['smtp_port']), 'user' => trim((string)$row['smtp_user']),
            'password' => (string)$row['smtp_password'], 'secure' => trim((string)$row['smtp_secure']),
            'from_email' => trim((string)$row['from_email']), 'from_name' => trim((string)$row['from_name']), 'source' => 'database',
        ];
    }
    $s['port'] = (int)$s['port'] ?: 587;
    // Google shows App Passwords in groups ("abcd efgh ijkl mnop"); the spaces are not part of it.
    if (preg_match('/(^|\.)(gmail|google(mail)?)\.com$/i', $s['host'])) {
        $s['password'] = (string)preg_replace('/\s+/', '', $s['password']);
    }
    $s['secure'] = mail_encryption($s['port'], (string)$s['secure']);
    if ($s['from_email'] === '') $s['from_email'] = $s['user'];
    if ($s['from_name'] === '') $s['from_name'] = 'Nsimbi Impact';
    return $s;
}

/** "smtp.gmail.com:587 (tls), user x, from .env": for logs, never the password. */
function mail_settings_summary(array $s): string
{
    return $s['host'] . ':' . $s['port'] . ' (' . ($s['secure'] ?: 'no encryption') . '), user ' . ($s['user'] ?: '-')
        . ', from ' . ($s['source'] === 'env' ? '.env' : 'email_settings table');
}

/** A PHPMailer ready to send with the current settings. */
function mail_mailer(array $s): PHPMailer
{
    if ($s['host'] === '' || $s['user'] === '' || $s['password'] === '') {
        throw new Exception('SMTP host, username or password is missing (' . mail_settings_summary($s) . ').');
    }
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $s['host'];
    $mail->Port = $s['port'];
    $mail->SMTPAuth = true;
    $mail->Username = $s['user'];
    $mail->Password = $s['password'];
    $mail->SMTPSecure = $s['secure'];
    $mail->SMTPAutoTLS = $s['secure'] !== '';
    $mail->Timeout = 20;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($s['from_email'], $s['from_name']);
    return $mail;
}

// Universal email sender. Returns true when the SMTP server accepted the message.
function sendEmail($to, $subject, $body, $altBody = '', $bccList = []) {
    $mail = null;
    $where = '';
    try {
        $settings = mail_settings();
        $where = mail_settings_summary($settings);
        $mail = mail_mailer($settings);

        foreach ((array)$to as $recipient) {
            $mail->addAddress(trim((string)$recipient));
        }
        foreach ((array)$bccList as $bcc) {
            if (trim((string)$bcc) !== '') $mail->addBCC(trim((string)$bcc));
        }

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->AltBody = $altBody ?: strip_tags($body);

        $mail->send();
        return true;
    } catch (Throwable $e) {
        $info = $mail instanceof PHPMailer && $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage();
        error_log('Email send failed to ' . implode(', ', (array)$to) . ': ' . $info . ($where !== '' ? ' | via ' . $where : ''));
        return false;
    }
}

/**
 * Send a test message and explain any failure (Admin > System > Email).
 * @return array{ok: bool, message: string, hint: string, log: string[], settings: string}
 */
function mail_send_test(string $to): array
{
    $log = [];
    $summary = '';
    $mail = null;
    try {
        $s = mail_settings();
        $summary = mail_settings_summary($s);
        $mail = mail_mailer($s);
        // Connection-level debug output. Lines we send (which include the
        // login) are left out so the password never appears on screen.
        $mail->SMTPDebug = 3;
        $mail->Debugoutput = static function ($line) use (&$log): void {
            $line = trim((string)$line);
            if ($line !== '' && stripos($line, 'CLIENT -> SERVER') === false) $log[] = $line;
        };
        $mail->addAddress($to);
        $mail->isHTML(true);
        $mail->Subject = 'Test email from ' . ($s['from_name'] ?: 'Nsimbi Impact');
        $mail->Body = '<p>This is a test email from the loan platform. If you can read it, outgoing email is working.</p>'
            . '<p>Sent ' . date('j M Y, g:i a') . ' via ' . htmlspecialchars($s['host'] . ':' . $s['port'], ENT_QUOTES) . '.</p>';
        $mail->AltBody = 'This is a test email from the loan platform. Outgoing email is working.';
        $mail->send();
        return ['ok' => true, 'message' => 'Test email sent to ' . $to . '. Check the inbox (and spam folder).', 'hint' => '', 'log' => $log, 'settings' => $summary];
    } catch (Throwable $e) {
        $error = $mail instanceof PHPMailer && $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage();
        $hint = '';
        if (stripos($error, 'connect') !== false && isset($s)) {
            $target = ($s['secure'] === 'ssl' ? 'ssl://' : '') . $s['host'];
            $sock = @fsockopen($target, $s['port'], $errno, $errstr, 10);
            if ($sock) {
                fclose($sock);
                $hint = 'The server can reach ' . $s['host'] . ':' . $s['port'] . ', but the SMTP conversation failed. Check the encryption and that the host name is correct.';
            } else {
                $hint = 'This server cannot open a connection to ' . $s['host'] . ':' . $s['port'] . ' (' . trim($errstr ?: 'no response') . '). '
                    . 'Most often the hosting provider blocks outgoing SMTP: ask them to allow it (in WHM: SMTP Restrictions), or try port '
                    . ($s['port'] === 587 ? '465' : '587') . '.';
            }
        } elseif (stripos($error, 'authenticate') !== false) {
            $hint = 'The mail server rejected the username or password. For Google Workspace / Gmail use a 16-letter App Password '
                . '(Google account > Security > 2-Step Verification > App passwords), not the normal password.';
        } elseif (stripos($error, 'from') !== false || stripos($error, 'sender') !== false) {
            $hint = 'The sender address was refused. The from address must be the SMTP account itself or an alias it is allowed to send as.';
        }
        error_log('Test email failed: ' . $error . ($summary !== '' ? ' | via ' . $summary : ''));
        return ['ok' => false, 'message' => $error, 'hint' => $hint, 'log' => $log, 'settings' => $summary];
    }
}


// Send Registration Confirmation

function sendRegistrationEmail($toEmail, $userName, $loginLink) {
    $subject = 'Registration Confirmation - Nsimbi Impact';
    $body = "
        <h3>Welcome to Nsimbi Impact, {$userName}!</h3>
        <p>Thank you for registering. You can now log in to apply for a loan using the link below:</p>
        <p><a href='{$loginLink}' style='padding:10px 20px; background-color:#28A745; color:white; text-decoration:none;'>Login</a></p>
        <p>Best regards,<br>Nsimbi Impact Team</p>
    ";

    return sendEmail($toEmail, $subject, $body, strip_tags($body));
}


// Send Password Reset Email

function sendPasswordResetEmail($toEmail, $resetLink) {
    $subject = 'Reset Your Password - Nsimbi Impact';
    $body = "
        <h3>Password Reset Request</h3>
        <p>We received a request to reset your password. Click below to set a new one:</p>
        <p><a href='{$resetLink}' style='padding:10px 20px; background-color:#28A745; color:white; text-decoration:none;'>Reset Password</a></p>
        <p>If you didn't request this, please ignore this email.</p>
    ";

    return sendEmail($toEmail, $subject, $body, strip_tags($body));
}


// Notify Admins of New Registration

function sendAdminNotification($newUserName, $newUserEmail, $conn) {
    try {
        $stmt = $conn->prepare("
            SELECT email FROM user 
            WHERE role IN (1, 2) AND status = 1 AND email LIKE '%@%'
        ");
        $stmt->execute();
        $result = $stmt->get_result();

        $adminEmails = [];
        while ($row = $result->fetch_assoc()) {
            $adminEmails[] = $row['email'];
        }
        $stmt->close();

        if (empty($adminEmails)) {
            error_log("No admins found for registration alert.");
            return false;
        }

        $subject = "New Client Registration - Nsimbi Impact";
        $dashboardLink = "https://nsimbiimpact.com/loans/index.php";
        $body = "
            <h3>New Client Registration</h3>
            <p>A new client has registered on <strong>Nsimbi Impact Loan System</strong>.</p>
            <p><strong>Name:</strong> {$newUserName}<br><strong>Email:</strong> {$newUserEmail}</p>
            <p><a href='{$dashboardLink}' style='padding:10px 20px; background-color:#007BFF; color:white; text-decoration:none;'>View Dashboard</a></p>
        ";

        foreach ($adminEmails as $email) {
            sendEmail($email, $subject, $body, strip_tags($body));
        }

        return true;
    } catch (Exception $e) {
        error_log("Admin registration notification error: " . $e->getMessage());
        return false;
    }
}


// Notify Admins of New Loan Request

function sendAdminLoanRequest($userName, $userEmail, $conn) {
    try {
        $stmt = $conn->prepare("
            SELECT email FROM user 
            WHERE role IN (1, 2) AND status = 1 AND email LIKE '%@%'
        ");
        $stmt->execute();
        $result = $stmt->get_result();

        $adminEmails = [];
        while ($row = $result->fetch_assoc()) {
            $adminEmails[] = $row['email'];
        }
        $stmt->close();

        if (empty($adminEmails)) {
            error_log("No admins found for loan request alert.");
            return false;
        }

        $subject = "New Loan Request - Nsimbi Impact";
        $dashboardLink = "https://nsimbiimpact.com/loans/index.php";
        $body = "
            <p>A client has submitted a new loan request on <strong>Nsimbi Impact Loan System</strong>.</p>
            <p><strong>Name:</strong> {$userName}<br></p>
            <p><a href='{$dashboardLink}' style='padding:10px 20px; background-color:#007BFF; color:white; text-decoration:none;'>Go to Dashboard</a></p>
        ";

        foreach ($adminEmails as $email) {
            sendEmail($email, $subject, $body, strip_tags($body));
        }

        return true;
    } catch (Exception $e) {
        error_log("Loan request notification error: " . $e->getMessage());
        return false;
    }
}


// Notify Client (Role=3) & Staff (Role=4): Loan Approved or Rejected

function notifyLoanStatusChange($loan_id, $status, $conn) {
    try {
        // Fetch loan and client details
        $loanStmt = $conn->prepare("
            SELECT l.id, l.client_id, l.amount, l.status, c.email AS client_email, c.phone AS phone,
                   CONCAT(u.fname, ' ', u.lname) AS client_name
            FROM loan l 
            JOIN customers c ON l.client_id = c.user_id
            JOIN user u ON c.user_id = u.id
            WHERE l.id = ?
        ");
        $loanStmt->bind_param("i", $loan_id);
        $loanStmt->execute();
        $loan = $loanStmt->get_result()->fetch_assoc();
        $loanStmt->close();

        if (!$loan) {
            throw new Exception("Loan not found for ID {$loan_id}");
        }

        $loanAmount = number_format($loan['amount'], 2);
        $statusText = strtoupper($status);
        $clientPhone = "{$loan['phone']}";
        $clientName = $loan['client_name']; // now defined

        // === Notify Client ===
        $clientSubject = ($statusText === 'APPROVED')
            ? "Loan Approved - Nsimbi Impact"
            : "Loan Request Rejected - Nsimbi Impact";

        $clientBody = ($statusText === 'APPROVED')
            ? "<h3>Congratulations, {$clientName}!</h3>
               <p>Your loan request of <strong>UGX {$loanAmount}</strong> has been <strong>APPROVED</strong>.</p>
               <p>Our team will contact you shortly for disbursement details.</p>
               <p>Best regards,<br>Nsimbi Impact Loan Department</p>"
            : "<h3>Hello, {$clientName}</h3>
               <p>We regret to inform you that your loan request of <strong>UGX {$loanAmount}</strong> has been <strong>REJECTED</strong>.</p>
               <p>For more details, please contact support or visit your dashboard.</p>
               <p>Best regards,<br>Nsimbi Impact Loan Department</p>";

        sendEmail($loan['client_email'], $clientSubject, $clientBody, strip_tags($clientBody));

        // === Notify Staff (Role=4) ===
        $staffStmt = $conn->prepare("
            SELECT fname, lname, email 
            FROM user 
            WHERE role = 4 AND status = 1 AND email LIKE '%@%'
        ");
        $staffStmt->execute();
        $staffResult = $staffStmt->get_result();

        while ($staff = $staffResult->fetch_assoc()) {
            $staffName = "{$staff['fname']} {$staff['lname']}";
            $staffSubject = "Loan {$statusText} Notification - Nsimbi Impact";
            $staffBody = "
                <h3>Dear {$staffName},</h3>
                <p>A loan request from <strong>{$clientName}</strong> (Amount: <strong>UGX {$loanAmount}</strong>) has been <strong>{$statusText}</strong>.</p>
                <p>Please log in to review the details.</p>
                <p>Best regards,<br>Nsimbi Impact Loan Department</p>
            ";

            sendEmail($staff['email'], $staffSubject, $staffBody, strip_tags($staffBody));
        }

        $staffStmt->close();
        return true;
    } catch (Exception $e) {
        error_log("Loan status notification error: " . $e->getMessage());
        return false;
    }
}

?>
