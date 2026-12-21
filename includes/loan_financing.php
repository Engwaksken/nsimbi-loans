<?php
declare(strict_types=1);

/*
 * Startup / organisation loan terms, loan types (standard, LPO, asset
 * financing) and the files attached to a loan.
 *
 * Interest for startups and organisations is a flat charge on the principal
 * that depends on the period:
 *   1 month            10%
 *   2 to 6 months      12%
 *   7 months and more  2.8% for every month (12 months = 33.6%)
 *
 * Attachments (the LPO, the supplier's invoice or pro-forma, ...) are kept in
 * /storage/loan_attachments/{loan id}/, which the web server never serves
 * directly; staff open them through admin/loan_attachment.php.
 */

require_once __DIR__ . '/upload_files.php';
require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/organisations.php';
require_once __DIR__ . '/loan_offers.php';

const STARTUP_LOAN_MIN_MONTHS = 1;
const STARTUP_LOAN_MAX_MONTHS = 36;
const LOAN_ATTACHMENT_MAX_BYTES = 8 * 1024 * 1024;
const LOAN_ATTACHMENT_MAX_FILES = 5;
const LOAN_ATTACHMENT_MIME = [
    'image/jpeg'      => 'jpg',
    'image/png'       => 'png',
    'image/webp'      => 'webp',
    'application/pdf' => 'pdf',
];

/** Interest (percent of the principal, for the whole loan) for a period in months. */
function startup_loan_rate(int $months): float
{
    if ($months <= 1) {
        return 10.0;
    }
    if ($months <= 6) {
        return 12.0;
    }
    return round(2.8 * $months, 2);
}

/** Months a startup or organisation loan may run for. */
function startup_loan_periods(): array
{
    return range(STARTUP_LOAN_MIN_MONTHS, STARTUP_LOAN_MAX_MONTHS);
}

function startup_loan_period_valid(int $months): bool
{
    return $months >= STARTUP_LOAN_MIN_MONTHS && $months <= STARTUP_LOAN_MAX_MONTHS;
}

/** One line describing the rate, e.g. "33.6% (2.8% x 12 months)". */
function startup_loan_rate_text(int $months): string
{
    $rate = startup_loan_rate($months);
    $text = rtrim(rtrim(number_format($rate, 2), '0'), '.') . '%';
    return $months > 6 ? $text . ' (2.8% x ' . $months . ' months)' : $text;
}

/** The tier table as shown next to the form. */
function startup_loan_rate_help(): string
{
    return '1 month: 10%. 2 to 6 months: 12%. 7 months or more: 2.8% per month.';
}

/**
 * Loan types. "document" is what the borrower must attach for that type.
 */
function loan_financing_types(): array
{
    return [
        'standard' => [
            'label'    => 'Standard loan',
            'document' => '',
            'hint'     => 'Working capital or another purpose. Attachments are optional.',
        ],
        'lpo' => [
            'label'    => 'LPO financing',
            'document' => 'Local Purchase Order (LPO)',
            'hint'     => 'Attach the LPO the business received from its buyer.',
        ],
        'asset' => [
            'label'    => 'Asset financing',
            'document' => 'Supplier invoice or pro-forma',
            'hint'     => 'We buy the machine or equipment for the business. Attach the invoice or pro-forma from the supplier.',
        ],
    ];
}

function loan_financing_type_label(?string $type): string
{
    $types = loan_financing_types();
    return $types[(string)$type]['label'] ?? $types['standard']['label'];
}

/** Adds loan.loan_type / loan.financing_party and the loan_attachments table. */
function loan_financing_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        organisations_ensure_table($conn);
        if (!loan_table_has_column($conn, 'loan', 'loan_type')) {
            $conn->query("ALTER TABLE loan ADD COLUMN loan_type VARCHAR(20) NULL DEFAULT NULL");
        }
        if (!loan_table_has_column($conn, 'loan', 'financing_party')) {
            $conn->query("ALTER TABLE loan ADD COLUMN financing_party VARCHAR(190) NULL DEFAULT NULL");
        }
        if (!loan_table_has_column($conn, 'loan', 'expected_impact')) {
            $conn->query("ALTER TABLE loan ADD COLUMN expected_impact TEXT NULL");
        }
        $conn->query("
            CREATE TABLE IF NOT EXISTS loan_attachments (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                loan_id INT NOT NULL,
                file_path VARCHAR(255) NOT NULL,
                original_name VARCHAR(255) NOT NULL DEFAULT '',
                mime_type VARCHAR(100) NOT NULL DEFAULT '',
                file_size INT UNSIGNED NOT NULL DEFAULT 0,
                uploaded_by INT NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_loan_attachments_loan (loan_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Throwable $e) {
        error_log('Loan financing schema setup failed: ' . $e->getMessage());
    }
}

/**
 * The files posted in $_FILES[$field] (a multiple file input), checked.
 * Throws DomainException with a message for the user when a file is not
 * acceptable, or when the loan type needs a document and none was sent.
 *
 * @return array<int, array{tmp: string, name: string, mime: string, ext: string, size: int}>
 */
function loan_attachments_from_request(string $field, string $loanType): array
{
    $posted = $_FILES[$field] ?? null;
    $files = [];

    if (is_array($posted) && isset($posted['name'])) {
        $names = (array)$posted['name'];
        foreach ($names as $i => $name) {
            $error = (int)((array)$posted['error'])[$i];
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
                || (int)((array)$posted['size'])[$i] > LOAN_ATTACHMENT_MAX_BYTES) {
                throw new DomainException('"' . $name . '" is too large. Each file can be up to 8 MB.');
            }
            $tmp = (string)((array)$posted['tmp_name'])[$i];
            if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                throw new DomainException('"' . $name . '" did not upload completely. Please try again.');
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
            if (!isset(LOAN_ATTACHMENT_MIME[$mime])) {
                throw new DomainException('"' . $name . '" is not a PDF, JPG, PNG or WebP file.');
            }
            $files[] = [
                'tmp'  => $tmp,
                'name' => mb_substr(basename((string)$name), 0, 255, 'UTF-8'),
                'mime' => $mime,
                'ext'  => LOAN_ATTACHMENT_MIME[$mime],
                'size' => (int)((array)$posted['size'])[$i],
            ];
        }
    }

    if (count($files) > LOAN_ATTACHMENT_MAX_FILES) {
        throw new DomainException('Attach up to ' . LOAN_ATTACHMENT_MAX_FILES . ' files.');
    }

    $types = loan_financing_types();
    $needed = $types[$loanType]['document'] ?? '';
    if ($needed !== '' && !$files) {
        throw new DomainException($types[$loanType]['label'] . ' needs the ' . $needed . ' attached.');
    }

    return $files;
}

function loan_attachments_root(): string
{
    return dirname(__DIR__) . '/storage/loan_attachments';
}

/**
 * Save checked files (from loan_attachments_from_request) against a loan.
 * Returns the absolute paths written, so a caller whose transaction fails
 * can remove them with loan_attachments_discard().
 */
function loan_attachments_save(mysqli $conn, int $loanId, array $files, int $uploadedBy): array
{
    if (!$files) {
        return [];
    }
    $root = loan_attachments_root();
    $dir = $root . '/' . $loanId;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the loan attachment folder.');
    }
    $storage = dirname($root);
    foreach ([$storage . '/.htaccess' => "Require all denied\nDeny from all\n", $root . '/index.html' => '', $dir . '/index.html' => ''] as $path => $content) {
        if (!is_file($path)) {
            @file_put_contents($path, $content);
        }
    }

    $written = [];
    $stmt = $conn->prepare('
        INSERT INTO loan_attachments (loan_id, file_path, original_name, mime_type, file_size, uploaded_by)
        VALUES (?, ?, ?, ?, ?, ?)
    ');
    try {
        foreach ($files as $file) {
            $filename = 'att_' . bin2hex(random_bytes(12)) . '.' . $file['ext'];
            if (!upload_move((string)$file['tmp'], $dir . '/' . $filename, !empty($file['api_tmp']))) {
                throw new RuntimeException('Could not store ' . $file['name']);
            }
            $written[] = $dir . '/' . $filename;
            $relative = $loanId . '/' . $filename;
            $by = $uploadedBy > 0 ? $uploadedBy : null;
            $stmt->bind_param('isssii', $loanId, $relative, $file['name'], $file['mime'], $file['size'], $by);
            $stmt->execute();
        }
    } catch (Throwable $e) {
        loan_attachments_discard($written);
        throw $e;
    } finally {
        $stmt->close();
    }

    return $written;
}

function loan_attachments_discard(array $paths): void
{
    foreach ($paths as $path) {
        @unlink($path);
    }
}

function loan_attachments_for(mysqli $conn, int $loanId): array
{
    loan_financing_ensure_schema($conn);
    try {
        $stmt = $conn->prepare('SELECT * FROM loan_attachments WHERE loan_id = ? ORDER BY id');
        $stmt->bind_param('i', $loanId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('loan_attachments_for: ' . $e->getMessage());
        return [];
    }
}

function loan_attachment_find(mysqli $conn, int $id): ?array
{
    loan_financing_ensure_schema($conn);
    $stmt = $conn->prepare('SELECT * FROM loan_attachments WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/** Send an attachment to the browser and stop. */
function loan_attachment_stream(array $attachment, bool $download = false): void
{
    $relative = (string)$attachment['file_path'];
    $path = loan_attachments_root() . '/' . $relative;
    if (!preg_match('#^\d+/att_[a-f0-9]{24}\.(jpg|png|webp|pdf)$#', $relative) || !is_file($path)) {
        http_response_code(404);
        exit('File not found.');
    }

    $mime = isset(LOAN_ATTACHMENT_MIME[$attachment['mime_type']]) ? $attachment['mime_type'] : 'application/octet-stream';
    $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string)($attachment['original_name'] ?: basename($path)));

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; plugin-types application/pdf");
    header('Cache-Control: private, max-age=300');
    readfile($path);
    exit;
}

/**
 * Create a PENDING startup loan request from the startup portal.
 * Returns the new loan id. Throws DomainException for messages to show.
 */
function startup_loan_request(
    mysqli $conn,
    int $startupId,
    int $userId,
    float $amount,
    int $months,
    string $loanType,
    string $financingParty,
    string $notes,
    array $files,
    string $expectedImpact = '',
    ?array $existingLoans = null
): int {
    if ($amount < 1000) {
        throw new DomainException('The loan amount must be at least UGX 1,000.');
    }
    if (!startup_loan_period_valid($months)) {
        throw new DomainException('Choose a loan period between 1 and 36 months.');
    }
    if (!isset(loan_financing_types()[$loanType])) {
        throw new DomainException('Choose the type of loan.');
    }

    loan_financing_ensure_schema($conn);
    if ($existingLoans !== null) {
        loan_offers_ensure_schema($conn); // adds has_existing_loans / existing_loans_details
    }

    $rate = startup_loan_rate($months);
    $interest = round($amount * $rate / 100, 2);
    $balance = round($amount + $interest, 2);
    $now = new DateTimeImmutable('now', new DateTimeZone('Africa/Kampala'));
    $createdAt = $now->format('Y-m-d H:i:s');
    $dueDate = $now->modify('+' . $months . ' months')->format('Y-m-d H:i:s');
    $party = $financingParty !== '' ? $financingParty : null;

    $written = [];
    $conn->begin_transaction();
    try {
        $open = $conn->prepare("
            SELECT id, status FROM loan
            WHERE client_id = ? AND client_type = 'startup' AND organisation_id IS NULL
              AND UPPER(TRIM(status)) IN ('PENDING','INFO_REQUESTED','INFO_PROVIDED','OFFERED','APPROVED','OUTSTANDING','OVERDUE','ACTIVE')
            LIMIT 1 FOR UPDATE
        ");
        $open->bind_param('i', $startupId);
        $open->execute();
        $existing = $open->get_result()->fetch_assoc();
        $open->close();
        if ($existing) {
            throw new DomainException('You already have loan #' . (int)$existing['id'] . ' (' . strtolower((string)$existing['status']) . '). You can apply again once it is cleared.');
        }

        $status = 'PENDING';
        $clientType = 'startup';
        $stmt = $conn->prepare('
            INSERT INTO loan (amount, interest_rate, client_id, client_type, status, interest, due_date, loan_balance, loan_period, datetime, notes, expected_impact, loan_type, financing_party)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->bind_param('ddissdsdisssss', $amount, $rate, $startupId, $clientType, $status, $interest, $dueDate, $balance, $months, $createdAt, $notes, $expectedImpact, $loanType, $party);
        $stmt->execute();
        $loanId = (int)$stmt->insert_id;
        $stmt->close();

        if ($existingLoans !== null) {
            $answer = [];
            foreach (loan_existing_loans_columns($existingLoans) as $col => [$type, $value]) {
                if (loan_table_has_column($conn, 'loan', $col)) {
                    $answer[$col] = $value;
                }
            }
            if ($answer) {
                $stmt = $conn->prepare('UPDATE loan SET ' . implode(' = ?, ', array_keys($answer)) . ' = ? WHERE id = ?');
                $values = array_values($answer);
                $values[] = $loanId;
                $stmt->bind_param(str_repeat('s', count($answer)) . 'i', ...$values);
                $stmt->execute();
                $stmt->close();
            }
        }

        $written = loan_attachments_save($conn, $loanId, $files, $userId);
        loan_finalize_new_request($conn, $loanId, 'startup');
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        loan_attachments_discard($written);
        throw $e;
    }

    return $loanId;
}
