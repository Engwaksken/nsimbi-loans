<?php
declare(strict_types=1);

/*
 * Startups and ESOs applying through the website.
 *
 *   /apply-startup  a startup registers itself. Its account (user role 5) stays
 *                   inactive and startups.status = 'pending' until an admin
 *                   approves it on People > Startups. It can then sign in and
 *                   apply for loans from the startup portal (/startups/).
 *   /eso-apply      an Enterprise Support Organisation applies to partner.
 *                   esos.status = 'pending' and its account (user role 7) is
 *                   inactive until an admin approves it on People > ESOs. It
 *                   then signs in to the ESO portal (/esos/) and registers the
 *                   startups it supports; those startups arrive as 'pending'
 *                   applications for admin approval, linked to the ESO.
 *
 * startups.source records how a startup arrived: 'admin', 'self' or 'eso'.
 */

require_once __DIR__ . '/esos.php';
require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/loan_notifications.php';
require_once __DIR__ . '/client_documents.php';

const ROLE_STARTUP = 5;
const ROLE_ESO = 7;
const PASSWORD_MIN_LENGTH = 8;

/** Extra startup columns, pending/rejected statuses and the ESO account link. */
function startup_apps_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    esos_ensure_schema($conn);

    try {
        $startupColumns = [
            'eso_id'              => 'ADD COLUMN eso_id INT UNSIGNED NULL DEFAULT NULL, ADD INDEX idx_startups_eso (eso_id)',
            'source'              => "ADD COLUMN source VARCHAR(20) NOT NULL DEFAULT 'admin'",
            'district'            => "ADD COLUMN district VARCHAR(100) NULL DEFAULT NULL",
            'sector'              => "ADD COLUMN sector VARCHAR(150) NULL DEFAULT NULL",
            'registration_number' => "ADD COLUMN registration_number VARCHAR(100) NULL DEFAULT NULL",
            'year_started'        => "ADD COLUMN year_started SMALLINT UNSIGNED NULL DEFAULT NULL",
            'employees'           => "ADD COLUMN employees INT UNSIGNED NULL DEFAULT NULL",
            'description'         => "ADD COLUMN description TEXT NULL",
            'review_note'         => "ADD COLUMN review_note VARCHAR(500) NULL DEFAULT NULL",
            'reviewed_by'         => "ADD COLUMN reviewed_by INT NULL DEFAULT NULL",
            'reviewed_at'         => "ADD COLUMN reviewed_at DATETIME NULL DEFAULT NULL",
            'ceo_nin'             => "ADD COLUMN ceo_nin VARCHAR(20) NULL DEFAULT NULL",
            'tin'                 => "ADD COLUMN tin VARCHAR(30) NULL DEFAULT NULL",
        ];
        foreach ($startupColumns as $column => $ddl) {
            if (!loan_table_has_column($conn, 'startups', $column)) {
                $conn->query("ALTER TABLE startups {$ddl}");
            }
        }
        // 'pending' and 'rejected' must fit startups.status (an ENUM on some installs).
        $status = $conn->query("SHOW COLUMNS FROM startups LIKE 'status'")->fetch_assoc();
        if ($status && stripos((string)$status['Type'], 'enum(') === 0 && stripos((string)$status['Type'], "'pending'") === false) {
            $conn->query("ALTER TABLE startups MODIFY status VARCHAR(20) NOT NULL DEFAULT 'active'");
        }

        $esoColumns = [
            'user_id'              => 'ADD COLUMN user_id INT NULL DEFAULT NULL, ADD INDEX idx_esos_user (user_id)',
            'website'              => "ADD COLUMN website VARCHAR(255) NOT NULL DEFAULT ''",
            'registration_number'  => "ADD COLUMN registration_number VARCHAR(100) NOT NULL DEFAULT ''",
            'businesses_supported' => 'ADD COLUMN businesses_supported INT UNSIGNED NULL DEFAULT NULL',
            'review_note'          => 'ADD COLUMN review_note VARCHAR(500) NULL DEFAULT NULL',
            'reviewed_at'          => 'ADD COLUMN reviewed_at DATETIME NULL DEFAULT NULL',
        ];
        foreach ($esoColumns as $column => $ddl) {
            if (!loan_table_has_column($conn, 'esos', $column)) {
                $conn->query("ALTER TABLE esos {$ddl}");
            }
        }
        $esoStatus = $conn->query("SHOW COLUMNS FROM esos LIKE 'status'")->fetch_assoc();
        if ($esoStatus && stripos((string)$esoStatus['Type'], "'pending'") === false) {
            $conn->query("ALTER TABLE esos MODIFY status ENUM('active','inactive','pending','rejected') NOT NULL DEFAULT 'active'");
        }
    } catch (Throwable $e) {
        error_log('Startup application schema setup failed: ' . $e->getMessage());
    }
}

function startup_apps_e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function startup_apps_text(array $source, string $key, int $max): string
{
    $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)($source[$key] ?? '')) ?? '');
    return mb_substr($value, 0, $max, 'UTF-8');
}

/**
 * Check a startup application (public form or ESO portal).
 * @return array{0: array<string, mixed>, 1: string[]} [clean data, error messages]
 */
function startup_application_read(array $post): array
{
    $d = [
        'company_name'        => startup_apps_text($post, 'company_name', 190),
        'ceo_name'            => startup_apps_text($post, 'ceo_name', 190),
        'ceo_nin'             => strtoupper((string)preg_replace('/\s+/', '', startup_apps_text($post, 'ceo_nin', 40))),
        'tin'                 => (string)preg_replace('/\s+/', '', startup_apps_text($post, 'tin', 40)),
        'phone'               => startup_apps_text($post, 'phone', 40),
        'email'               => strtolower(startup_apps_text($post, 'email', 190)),
        'company_location'    => startup_apps_text($post, 'company_location', 190),
        'district'            => startup_apps_text($post, 'district', 100),
        'sector'              => startup_apps_text($post, 'sector', 150),
        'registration_number' => startup_apps_text($post, 'registration_number', 100),
        'year_started'        => (int)($post['year_started'] ?? 0),
        'employees'           => (int)($post['employees'] ?? 0),
        'description'         => startup_apps_text($post, 'description', 3000),
        'bank_name'           => startup_apps_text($post, 'bank_name', 190),
        'account_name'        => startup_apps_text($post, 'account_name', 190),
        'account_number'      => startup_apps_text($post, 'account_number', 100),
        'bank_branch'         => startup_apps_text($post, 'bank_branch', 190),
        'username'            => startup_apps_text($post, 'username', 60),
        'password'            => (string)($post['password'] ?? ''),
    ];

    $errors = [];
    foreach (['company_name' => 'the company name', 'ceo_name' => "the founder or CEO's name", 'phone' => 'a phone number',
              'company_location' => 'where the business is located', 'description' => 'what the business does'] as $key => $label) {
        if ($d[$key] === '') {
            $errors[] = 'Enter ' . $label . '.';
        }
    }
    if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }
    if (!preg_match('/^C[MF][A-Z0-9]{12}$/', $d['ceo_nin'])) {
        $errors[] = "Enter the founder or CEO's National Identification Number (NIN): 14 characters starting with CM or CF.";
    }
    if ($d['tin'] !== '' && !preg_match('/^\d{10}$/', $d['tin'])) {
        $errors[] = 'The URA TIN should be 10 digits, or leave it empty.';
    }
    $thisYear = (int)date('Y');
    if ($d['year_started'] !== 0 && ($d['year_started'] < 1950 || $d['year_started'] > $thisYear)) {
        $errors[] = 'The year the business started must be between 1950 and ' . $thisYear . '.';
    }
    if ($d['employees'] < 0) {
        $d['employees'] = 0;
    }
    $errors = array_merge($errors, startup_apps_login_errors($d['username'], $d['password'], (string)($post['password_confirm'] ?? '')));

    return [$d, $errors];
}

/** Username / password rules shared by startup and ESO applications. */
function startup_apps_login_errors(string $username, string $password, string $confirm): array
{
    $errors = [];
    if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
        $errors[] = 'Choose a username of 3 to 60 letters, numbers, dots, dashes or underscores.';
    }
    if (strlen($password) < PASSWORD_MIN_LENGTH) {
        $errors[] = 'The password must be at least ' . PASSWORD_MIN_LENGTH . ' characters.';
    } elseif (!hash_equals($password, $confirm)) {
        $errors[] = 'The two passwords do not match.';
    }
    return $errors;
}

/** An error message if the username or email already belongs to an account. */
function startup_apps_login_taken(mysqli $conn, string $username, string $email): string
{
    $stmt = $conn->prepare('SELECT username, email FROM user WHERE username = ? OR (email <> \'\' AND email = ?) LIMIT 1');
    $stmt->bind_param('ss', $username, $email);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return '';
    }
    return strcasecmp((string)$row['username'], $username) === 0
        ? 'That username is already taken. Please choose another.'
        : 'An account with that email address already exists. Sign in instead, or use another email.';
}

/** Split "Jane Doe Nakato" into ["Jane", "Doe Nakato"]. */
function startup_apps_split_name(string $name): array
{
    $parts = preg_split('/\s+/', trim($name), 2) ?: [''];
    return [$parts[0], $parts[1] ?? ''];
}

/**
 * Create a startup login (role 5) and its startups row, both waiting for
 * approval. Returns startups.id. Throws DomainException for user messages.
 */
function startup_application_create(mysqli $conn, array $d, string $source, ?int $esoId, array $files = []): int
{
    startup_apps_ensure_schema($conn);
    client_docs_ensure_schema($conn);

    $stored = [];
    $conn->begin_transaction();
    try {
        $taken = startup_apps_login_taken($conn, $d['username'], $d['email']);
        if ($taken !== '') {
            throw new DomainException($taken);
        }

        $hash = password_hash($d['password'], PASSWORD_DEFAULT);
        $role = ROLE_STARTUP;
        $inactive = 0;
        $lname = 'Startup';
        $u = $conn->prepare('INSERT INTO user (fname, lname, username, role, password, email, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $u->bind_param('sssissi', $d['company_name'], $lname, $d['username'], $role, $hash, $d['email'], $inactive);
        $u->execute();
        $userId = (int)$u->insert_id;
        $u->close();

        $status = 'pending';
        $year = $d['year_started'] ?: null;
        $employees = $d['employees'] ?: null;
        $s = $conn->prepare('
            INSERT INTO startups (
                startup_id, company_name, ceo_name, phone, email, bank_name, account_name, account_number,
                bank_branch, company_location, status, eso_id, source, district, sector, registration_number,
                year_started, employees, description, ceo_nin, tin
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $tin = $d['tin'] !== '' ? $d['tin'] : null;
        $s->bind_param(
            'issssssssssissssiisss',
            $userId, $d['company_name'], $d['ceo_name'], $d['phone'], $d['email'], $d['bank_name'], $d['account_name'],
            $d['account_number'], $d['bank_branch'], $d['company_location'], $status, $esoId, $source, $d['district'],
            $d['sector'], $d['registration_number'], $year, $employees, $d['description'], $d['ceo_nin'], $tin
        );
        $s->execute();
        $startupId = (int)$s->insert_id;
        $s->close();

        foreach ($files as $type => $file) {
            $stored[] = startup_doc_store($conn, $userId, $type, $file);
        }

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        foreach ($stored as $path) {
            @unlink($path);
        }
        throw $e;
    }

    $esoName = '';
    if ($esoId) {
        $eso = eso_find($conn, $esoId);
        $esoName = (string)($eso['name'] ?? '');
    }
    startup_apps_notify_admins(
        $conn,
        'New startup application - ' . $d['company_name'],
        'New startup application',
        '<p>A startup applied to join the platform and is waiting for approval.</p>',
        [
            'Company'  => $d['company_name'],
            'Founder'  => $d['ceo_name'],
            'Founder NIN' => $d['ceo_nin'],
            'URA TIN'  => $d['tin'] !== '' ? $d['tin'] : '-',
            'Documents' => $files ? implode(', ', array_map(static fn($t) => startup_doc_types()[$t]['label'], array_keys($files))) : '-',
            'Phone'    => $d['phone'],
            'Email'    => $d['email'],
            'Location' => trim($d['company_location'] . ($d['district'] !== '' ? ', ' . $d['district'] : '')),
            'Sector'   => $d['sector'] !== '' ? $d['sector'] : '-',
            'Brought by' => $esoName !== '' ? $esoName . ' (ESO)' : 'Applied on the website',
        ],
        'Review startups',
        'startups.php?status=pending'
    );

    return $startupId;
}

/**
 * Documents a startup uploads when it registers. They are kept with the
 * startup login's other files in client_documents (user_id = startups.startup_id).
 */
function startup_doc_types(): array
{
    return [
        'startup_national_id' => [
            'label' => 'National ID of the founder / CEO', 'required' => true,
            'hint'  => 'A clear photo or scan of the front and back (one file, image or PDF).',
        ],
        'startup_authority' => [
            'label' => 'Proof you may borrow for this business', 'required' => true,
            'hint'  => 'For example a board resolution or letter of authority signed by the directors, or the company form / business registration showing you as director, partner or owner.',
        ],
        'startup_tin' => [
            'label' => 'URA TIN certificate', 'required' => false, 'hint' => 'Optional.',
        ],
        'startup_ursb' => [
            'label' => 'URSB registration certificate', 'required' => false,
            'hint'  => 'Optional: certificate of incorporation or business name registration.',
        ],
    ];
}

/**
 * Check the uploaded registration documents.
 * @return array{0: array<string, array>, 1: string[]} [files keyed by type, error messages]
 */
function startup_docs_from_request(array $files): array
{
    // A request bigger than post_max_size arrives with no fields and no files.
    if (!$files && !$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        return [[], ['The files were too large to send together. Please attach smaller files (5 MB each at most).']];
    }
    $found = [];
    $errors = [];
    foreach (startup_doc_types() as $type => $info) {
        $file = $files[$type] ?? null;
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            if ($info['required']) {
                $errors[] = 'Attach this document: ' . $info['label'] . '.';
            }
            continue;
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || (int)$file['size'] > CLIENT_DOC_MAX_BYTES) {
            $errors[] = 'The ' . $info['label'] . ' file is too large. The maximum is 5 MB per file.';
            continue;
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $errors[] = 'The ' . $info['label'] . ' did not upload completely. Please attach it again.';
            continue;
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
        if (!isset(CLIENT_DOC_MIME[$mime])) {
            $errors[] = 'The ' . $info['label'] . ' must be a JPG, PNG or WebP image or a PDF.';
            continue;
        }
        $found[$type] = $file + ['mime' => $mime];
    }
    return [$found, $errors];
}

/** Save one checked document for the startup login; returns the absolute file path. */
function startup_doc_store(mysqli $conn, int $userId, string $type, array $file): string
{
    $dir = client_docs_ensure_storage($userId);
    $filename = $type . '_' . bin2hex(random_bytes(12)) . '.' . CLIENT_DOC_MIME[$file['mime']];
    $path = $dir . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $path)) {
        throw new RuntimeException('move_uploaded_file failed for ' . $filename);
    }
    $relative = $userId . '/' . $filename;
    $title = startup_doc_types()[$type]['label'];
    $original = mb_substr(basename((string)($file['name'] ?? $filename)), 0, 255, 'UTF-8');
    $mime = $file['mime'];
    $size = (int)$file['size'];
    try {
        $stmt = $conn->prepare("INSERT INTO client_documents (user_id, doc_type, title, file_path, original_name, mime_type, file_size, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')");
        $stmt->bind_param('isssssi', $userId, $type, $title, $relative, $original, $mime, $size);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        @unlink($path);
        throw $e;
    }
    return $path;
}

/** Registration documents per startup login id: [user_id => [doc rows]]. */
function startup_docs_for_users(mysqli $conn, array $userIds): array
{
    $ids = array_values(array_filter(array_map('intval', $userIds)));
    if (!$ids) {
        return [];
    }
    client_docs_ensure_schema($conn);
    $types = "'" . implode("','", array_keys(startup_doc_types())) . "'";
    $out = [];
    $res = $conn->query('SELECT id, user_id, doc_type, title, original_name FROM client_documents WHERE doc_type IN (' . $types . ') AND user_id IN (' . implode(',', $ids) . ') ORDER BY id');
    while ($res && ($row = $res->fetch_assoc())) {
        $out[(int)$row['user_id']][] = $row;
    }
    return $out;
}

/** File inputs for the registration documents (the form needs enctype="multipart/form-data"). */
function startup_docs_fields_html(): string
{
    $html = '<h2>Documents</h2><p class="hint" style="margin:0 0 10px">JPG, PNG or PDF, up to 5 MB each. '
        . 'We ask for proof of authority so that only someone entitled to act for the business can request a loan in its name.</p>';
    foreach (startup_doc_types() as $type => $info) {
        $html .= '<label>' . startup_apps_e($info['label']) . ($info['required'] ? ' *' : '')
            . ' <span class="hint">' . startup_apps_e($info['hint']) . '</span>'
            . '<input type="file" name="' . $type . '" accept="image/jpeg,image/png,image/webp,application/pdf"' . ($info['required'] ? ' required' : '') . '></label>';
    }
    return $html;
}

function startup_find(mysqli $conn, int $startupId): ?array
{
    startup_apps_ensure_schema($conn);
    $stmt = $conn->prepare('
        SELECT s.*, u.id AS user_id, u.username, u.status AS user_status
        FROM startups s LEFT JOIN user u ON u.id = s.startup_id
        WHERE s.id = ? LIMIT 1
    ');
    $stmt->bind_param('i', $startupId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/**
 * Approve or reject a pending startup. Approval activates its login.
 * Throws DomainException when the startup isn't pending.
 */
function startup_application_review(mysqli $conn, int $startupId, bool $approve, int $actorId, string $note): array
{
    $startup = startup_find($conn, $startupId);
    if (!$startup) {
        throw new DomainException('Startup not found.');
    }
    if (!in_array(strtolower((string)$startup['status']), ['pending', 'rejected'], true)) {
        throw new DomainException('This startup is not waiting for approval.');
    }

    $status = $approve ? 'active' : 'rejected';
    $userStatus = $approve ? 1 : 0;
    $note = mb_substr(trim($note), 0, 500, 'UTF-8');
    $conn->begin_transaction();
    try {
        $s = $conn->prepare('UPDATE startups SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?');
        $s->bind_param('ssii', $status, $note, $actorId, $startupId);
        $s->execute();
        $s->close();
        $userId = (int)$startup['startup_id'];
        $u = $conn->prepare('UPDATE user SET status = ? WHERE id = ? AND role = ' . ROLE_STARTUP);
        $u->bind_param('ii', $userStatus, $userId);
        $u->execute();
        $u->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    $name = (string)$startup['company_name'];
    $loginUrl = startup_apps_site_url('/login');
    $html = $approve
        ? loan_notify_layout(
            'Your startup application was approved',
            '<p>Dear ' . loan_notify_e((string)$startup['ceo_name']) . ',</p><p>' . loan_notify_e($name)
            . ' is now registered with Nsimbi Impact. Sign in with your username <strong>' . loan_notify_e((string)$startup['username'])
            . '</strong> to apply for financing, including LPO and asset financing.</p>' . loan_notify_note('Note from our team', $note),
            'Sign in',
            $loginUrl
        )
        : loan_notify_layout(
            'About your startup application',
            '<p>Dear ' . loan_notify_e((string)$startup['ceo_name']) . ',</p><p>Thank you for applying. We are not able to register '
            . loan_notify_e($name) . ' at this time.</p>' . loan_notify_note('Reason', $note),
            'Contact us',
            startup_apps_site_url('/contact-us')
        );
    $recipients = [(string)$startup['email']];
    if (!empty($startup['eso_id']) && ($eso = eso_find($conn, (int)$startup['eso_id']))) {
        $recipients[] = (string)$eso['email'];
    }
    $subject = $approve ? 'Startup approved - ' . $name : 'Startup application - ' . $name;
    loan_notify_defer(static function () use ($recipients, $subject, $html): void {
        foreach (array_unique(array_filter($recipients)) as $to) {
            loan_notify_send($to, $subject, $html);
        }
    });

    $startup['status'] = $status;
    return $startup;
}

/**
 * Check an ESO application.
 * @return array{0: array<string, mixed>, 1: string[]}
 */
/** Choices on the ESO partner application. */
function eso_application_options(): array
{
    return [
        'women_group' => [
            'Members of savings groups (VSLAs) or SACCOs', 'Market vendors and traders', 'Farmers and agribusiness owners',
            'Graduates of our training, incubation or accelerator programmes', 'Artisans and small manufacturers',
            'Service businesses (salons, tailoring, food and similar)', 'Other',
        ],
        'women_count' => ['1 to 10', '11 to 25', '26 to 50', '51 to 100', 'More than 100'],
        'financing_needs' => [
            'Buying stock or inventory', 'Day-to-day working capital', 'Equipment or other assets',
            'Fulfilling an order or contract (LPO)', 'Expanding to a new location or product', 'Other',
        ],
    ];
}

function eso_application_read(array $post): array
{
    $options = eso_application_options();
    $pick = static fn(string $key): array => array_values(array_intersect($options[$key], (array)($post[$key] ?? [])));
    $d = [
        'name'                 => startup_apps_text($post, 'name', 190),
        'contact_person'       => startup_apps_text($post, 'contact_person', 190),
        'contact_role'         => startup_apps_text($post, 'contact_role', 120),
        'phone'                => startup_apps_text($post, 'phone', 40),
        'email'                => strtolower(startup_apps_text($post, 'email', 190)),
        'location'             => startup_apps_text($post, 'location', 190),
        'website'              => startup_apps_text($post, 'website', 255),
        'registration_number'  => startup_apps_text($post, 'registration_number', 100),
        'businesses_supported' => 0,
        'women_group'          => $pick('women_group'),
        'women_group_details'  => startup_apps_text($post, 'women_group_details', 1000),
        'women_count'          => in_array((string)($post['women_count'] ?? ''), $options['women_count'], true) ? (string)$post['women_count'] : '',
        'financing_needs'      => $pick('financing_needs'),
        'financing_details'    => startup_apps_text($post, 'financing_details', 1000),
        'username'             => startup_apps_text($post, 'username', 60),
        'password'             => (string)($post['password'] ?? ''),
    ];
    $errors = [];
    foreach (['name' => 'the name of your organization', 'contact_person' => 'a contact person', 'phone' => 'a phone number',
              'location' => 'the districts you serve'] as $key => $label) {
        if ($d[$key] === '') {
            $errors[] = 'Enter ' . $label . '.';
        }
    }
    if (!$d['women_group']) {
        $errors[] = 'Choose the group of women you would like to recommend.';
    }
    if (in_array('Other', $d['women_group'], true) && $d['women_group_details'] === '') {
        $errors[] = 'Describe the group of women you would like to recommend.';
    }
    if ($d['women_count'] === '') {
        $errors[] = 'Choose how many women may be interested in financing.';
    }
    if (!$d['financing_needs']) {
        $errors[] = 'Choose what the women need financing for.';
    }
    if (in_array('Other', $d['financing_needs'], true) && $d['financing_details'] === '') {
        $errors[] = 'Tell us what else the women need financing for.';
    }
    // Shown on People > ESOs (services column).
    $d['services'] = implode("\n", array_filter([
        'Women we would recommend: ' . implode('; ', $d['women_group']) . ($d['women_group_details'] !== '' ? ' - ' . $d['women_group_details'] : ''),
        'How many may be interested: ' . $d['women_count'],
        'Financing needed for: ' . implode('; ', $d['financing_needs']) . ($d['financing_details'] !== '' ? ' - ' . $d['financing_details'] : ''),
        $d['contact_role'] !== '' ? 'Contact role: ' . $d['contact_role'] : '',
    ]));
    if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }
    if ($d['website'] !== '' && !preg_match('#^https?://#i', $d['website'])) {
        $d['website'] = 'https://' . $d['website'];
    }
    if ($d['website'] !== '' && !filter_var($d['website'], FILTER_VALIDATE_URL)) {
        $errors[] = 'Enter a valid website address, or leave it empty.';
    }
    $errors = array_merge($errors, startup_apps_login_errors($d['username'], $d['password'], (string)($post['password_confirm'] ?? '')));
    return [$d, $errors];
}

/** Create a pending ESO and its inactive login (role 7). Returns esos.id. */
function eso_application_create(mysqli $conn, array $d): int
{
    startup_apps_ensure_schema($conn);

    $conn->begin_transaction();
    try {
        $taken = startup_apps_login_taken($conn, $d['username'], $d['email']);
        if ($taken !== '') {
            throw new DomainException($taken);
        }
        $dup = $conn->prepare("SELECT id FROM esos WHERE name = ? AND status IN ('active','pending') LIMIT 1");
        $dup->bind_param('s', $d['name']);
        $dup->execute();
        $exists = $dup->get_result()->fetch_assoc();
        $dup->close();
        if ($exists) {
            throw new DomainException('An ESO with this name is already registered or waiting for approval. Contact us if you need access.');
        }

        [$fname, $lname] = startup_apps_split_name($d['contact_person']);
        $hash = password_hash($d['password'], PASSWORD_DEFAULT);
        $role = ROLE_ESO;
        $inactive = 0;
        $u = $conn->prepare('INSERT INTO user (fname, lname, username, role, password, email, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $u->bind_param('sssissi', $fname, $lname, $d['username'], $role, $hash, $d['email'], $inactive);
        $u->execute();
        $userId = (int)$u->insert_id;
        $u->close();

        $status = 'pending';
        $supported = $d['businesses_supported'] ?: null;
        $e = $conn->prepare('
            INSERT INTO esos (name, contact_person, phone, email, location, services, status, user_id, website, registration_number, businesses_supported)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $e->bind_param('sssssssissi', $d['name'], $d['contact_person'], $d['phone'], $d['email'], $d['location'], $d['services'],
            $status, $userId, $d['website'], $d['registration_number'], $supported);
        $e->execute();
        $esoId = (int)$e->insert_id;
        $e->close();

        $conn->commit();
    } catch (Throwable $ex) {
        $conn->rollback();
        throw $ex;
    }

    startup_apps_notify_admins(
        $conn,
        'New partner application - Enterprise Support Organizations (ESOs): ' . $d['name'],
        'New ESO partner application',
        '<p>An Enterprise Support Organization applied to partner with us and recommend women entrepreneurs for financing.</p>',
        [
            'Partner type' => 'Enterprise Support Organizations (ESOs)',
            'Organization' => $d['name'],
            'Contact'      => $d['contact_person'] . (($d['contact_role'] ?? '') !== '' ? ' (' . $d['contact_role'] . ')' : ''),
            'Phone'        => $d['phone'],
            'Email'        => $d['email'],
            'Districts served' => $d['location'],
            'Women they would recommend' => implode('; ', $d['women_group'] ?? []) . (($d['women_group_details'] ?? '') !== '' ? ' - ' . $d['women_group_details'] : ''),
            'How many may be interested' => $d['women_count'] ?? '-',
            'Financing needed for' => implode('; ', $d['financing_needs'] ?? []) . (($d['financing_details'] ?? '') !== '' ? ' - ' . $d['financing_details'] : ''),
        ],
        'Review ESOs',
        'esos.php'
    );

    return $esoId;
}

/** Approve or reject a pending ESO; approval activates its login. */
function eso_application_review(mysqli $conn, int $esoId, bool $approve, string $note): array
{
    startup_apps_ensure_schema($conn);
    $eso = eso_find($conn, $esoId);
    if (!$eso) {
        throw new DomainException('ESO not found.');
    }
    if (!in_array($eso['status'], ['pending', 'rejected'], true)) {
        throw new DomainException('This ESO is not waiting for approval.');
    }

    $status = $approve ? 'active' : 'rejected';
    $userStatus = $approve ? 1 : 0;
    $note = mb_substr(trim($note), 0, 500, 'UTF-8');
    $conn->begin_transaction();
    try {
        $s = $conn->prepare('UPDATE esos SET status = ?, review_note = ?, reviewed_at = NOW() WHERE id = ?');
        $s->bind_param('ssi', $status, $note, $esoId);
        $s->execute();
        $s->close();
        $userId = (int)($eso['user_id'] ?? 0);
        if ($userId > 0) {
            $u = $conn->prepare('UPDATE user SET status = ? WHERE id = ? AND role = ' . ROLE_ESO);
            $u->bind_param('ii', $userStatus, $userId);
            $u->execute();
            $u->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    $html = $approve
        ? loan_notify_layout(
            'Welcome to Nsimbi Impact',
            '<p>Dear ' . loan_notify_e((string)$eso['contact_person']) . ',</p><p>' . loan_notify_e((string)$eso['name'])
            . ' is now an approved partner. Sign in to the ESO portal to register the businesses you support; we will review each one and they can then apply for financing.</p>'
            . loan_notify_note('Note from our team', $note),
            'Sign in',
            startup_apps_site_url('/login')
        )
        : loan_notify_layout(
            'About your ESO application',
            '<p>Dear ' . loan_notify_e((string)$eso['contact_person']) . ',</p><p>Thank you for applying. We are not able to approve '
            . loan_notify_e((string)$eso['name']) . ' as a partner at this time.</p>' . loan_notify_note('Reason', $note),
            'Contact us',
            startup_apps_site_url('/contact-us')
        );
    $to = (string)$eso['email'];
    $subject = $approve ? 'ESO application approved - ' . $eso['name'] : 'ESO application - ' . $eso['name'];
    loan_notify_defer(static function () use ($to, $subject, $html): void {
        loan_notify_send($to, $subject, $html);
    });

    $eso['status'] = $status;
    return $eso;
}

/** The ESO whose login this is, or null. */
function eso_for_user(mysqli $conn, int $userId): ?array
{
    startup_apps_ensure_schema($conn);
    $stmt = $conn->prepare('SELECT * FROM esos WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/** Startups an ESO brought, newest first, with their latest loan. */
function eso_startups(mysqli $conn, int $esoId): array
{
    startup_apps_ensure_schema($conn);
    $stmt = $conn->prepare("
        SELECT s.id, s.company_name, s.ceo_name, s.phone, s.email, s.company_location, s.district, s.sector,
               s.status, s.review_note, s.created_at,
               (SELECT CONCAT(l.id, '|', l.status, '|', l.amount) FROM loan l
                 WHERE l.client_id = s.id AND l.client_type = 'startup' AND l.organisation_id IS NULL
                 ORDER BY l.id DESC LIMIT 1) AS latest_loan
        FROM startups s
        WHERE s.eso_id = ?
        ORDER BY s.id DESC
    ");
    $stmt->bind_param('i', $esoId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Startups waiting for approval (People > Startups badge). */
function startup_pending_count(mysqli $conn): int
{
    startup_apps_ensure_schema($conn);
    try {
        return (int)$conn->query("SELECT COUNT(*) AS n FROM startups WHERE status = 'pending'")->fetch_assoc()['n'];
    } catch (Throwable $e) {
        return 0;
    }
}

function startup_apps_site_url(string $path): string
{
    $base = getenv('SITE_URL') ?: (defined('SITE_URL') ? (string)constant('SITE_URL') : 'https://fin.nsimbiimpact.com');
    return rtrim($base, '/') . $path;
}

/** Email every active administrator once the page has been sent. */
function startup_apps_notify_admins(mysqli $conn, string $subject, string $heading, string $intro, array $rows, string $button, string $adminPath): void
{
    loan_notify_defer(static function () use ($conn, $subject, $heading, $intro, $rows, $button, $adminPath): void {
        $html = loan_notify_layout($heading, $intro . loan_notify_table($rows), $button, loan_notify_admin_url($adminPath));
        foreach (loan_notify_staff_by_role($conn, LOAN_NOTIFY_ROLE_ADMIN) as $admin) {
            loan_notify_send($admin['email'], $subject, $html);
        }
    });
}

/** Very small per-session rate limit for the public forms. */
function startup_apps_rate_limited(string $key, int $max = 5): bool
{
    $now = time();
    $hits = array_filter((array)($_SESSION['apply_hits'][$key] ?? []), static fn($t) => $t > $now - 3600);
    if (count($hits) >= $max) {
        return true;
    }
    $hits[] = $now;
    $_SESSION['apply_hits'][$key] = array_values($hits);
    return false;
}

function startup_apps_csrf(): string
{
    if (empty($_SESSION['apply_csrf'])) {
        $_SESSION['apply_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['apply_csrf'];
}

function startup_apps_csrf_ok(): bool
{
    return hash_equals(startup_apps_csrf(), (string)($_POST['csrf'] ?? ''));
}

/**
 * The startup application fields (company, founder, bank, login), shared by
 * the public /apply-startup form and the ESO portal. Labels wrap inputs, as
 * on the website's Contact form.
 */
function startup_application_fields_html(array $v, string $loginIntro): string
{
    require_once __DIR__ . '/districts.php';
    $val = static fn(string $k): string => startup_apps_e($v[$k] ?? '');
    $districts = '<option value="">Choose a district...</option>';
    foreach (UGANDA_DISTRICTS as $district) {
        $districts .= '<option' . (($v['district'] ?? '') === $district ? ' selected' : '') . '>' . startup_apps_e($district) . '</option>';
    }
    $year = (int)($v['year_started'] ?? 0);

    return '<h2>The business</h2>'
        . '<div class="ef-grid"><label>Company / business name *<input name="company_name" placeholder="e.g. Kawa Agro Ltd" required maxlength="190" value="' . $val('company_name') . '" autocomplete="organization"></label>'
        . '<label>Sector / what you sell<input name="sector" maxlength="150" value="' . $val('sector') . '" placeholder="e.g. Agro-processing"></label></div>'
        . '<div class="ef-grid"><label>Where the business is located *<input name="company_location" required maxlength="190" value="' . $val('company_location') . '" placeholder="Town, street or market"></label>'
        . '<label>District<select name="district">' . $districts . '</select></label></div>'
        . '<div class="ef-grid"><label>Year started<input type="number" name="year_started" placeholder="e.g. 2021" min="1950" max="' . date('Y') . '" value="' . ($year ?: '') . '"></label>'
        . '<label>Number of employees<input type="number" name="employees" placeholder="e.g. 5" min="0" value="' . ((int)($v['employees'] ?? 0) ?: '') . '"></label></div>'
        . '<div class="ef-grid"><label>Registration number <span class="hint">(URSB or other, if registered)</span><input name="registration_number" placeholder="e.g. 80020001234567" maxlength="100" value="' . $val('registration_number') . '"></label>'
        . '<label>URA TIN <span class="hint">(optional)</span><input name="tin" inputmode="numeric" placeholder="e.g. 1000123456" maxlength="10" pattern="[0-9]{10}" value="' . $val('tin') . '"></label></div>'
        . '<label>What does the business do, and what would financing help it achieve? *<textarea name="description" placeholder="What you make or sell, who buys from you, and what the financing will help you do" rows="4" required maxlength="3000">' . $val('description') . '</textarea></label>'
        . '<h2>Founder / CEO</h2>'
        . '<div class="ef-grid"><label>Full name *<input name="ceo_name" placeholder="e.g. Grace Namuli" required maxlength="190" value="' . $val('ceo_name') . '" autocomplete="name"></label>'
        . '<label>Phone *<input type="tel" name="phone" required maxlength="40" value="' . $val('phone') . '" placeholder="2567..." autocomplete="tel"></label></div>'
        . '<div class="ef-grid"><label>Email *<input type="email" name="email" placeholder="e.g. name@company.com" required maxlength="190" value="' . $val('email') . '" autocomplete="email"></label>'
        . '<label>Founder / CEO NIN *<input name="ceo_nin" placeholder="e.g. CF90012345678A" required minlength="14" maxlength="14" pattern="[CcMmFf]{2}[A-Za-z0-9]{12}" value="' . $val('ceo_nin') . '" style="text-transform:uppercase"></label></div>'
        . startup_docs_fields_html()
        . '<h2>Bank account <span class="hint">(optional, needed before a loan is paid out)</span></h2>'
        . '<div class="ef-grid"><label>Bank<input name="bank_name" placeholder="e.g. Stanbic Bank" maxlength="190" value="' . $val('bank_name') . '"></label>'
        . '<label>Branch<input name="bank_branch" placeholder="e.g. Kampala Road" maxlength="190" value="' . $val('bank_branch') . '"></label></div>'
        . '<div class="ef-grid"><label>Account name<input name="account_name" placeholder="Name on the account" maxlength="190" value="' . $val('account_name') . '"></label>'
        . '<label>Account number<input name="account_number" placeholder="e.g. 9030012345678" maxlength="100" value="' . $val('account_number') . '"></label></div>'
        . '<h2>Sign-in details</h2><p class="hint" style="margin:0">' . startup_apps_e($loginIntro) . '</p>'
        . '<label>Username *<input name="username" placeholder="e.g. kawaagro" required minlength="3" maxlength="60" pattern="[A-Za-z0-9._\-]{3,60}" value="' . $val('username') . '" autocomplete="username"></label>'
        . '<div class="ef-grid"><label>Password * <span class="hint">(at least ' . PASSWORD_MIN_LENGTH . ' characters)</span><input type="password" name="password" placeholder="At least 8 characters" required minlength="' . PASSWORD_MIN_LENGTH . '" autocomplete="new-password"></label>'
        . '<label>Confirm password *<input type="password" name="password_confirm" placeholder="Type the password again" required minlength="' . PASSWORD_MIN_LENGTH . '" autocomplete="new-password"></label></div>';
}

/** Startups each ESO brought, keyed by ESO id. */
function eso_startup_counts(mysqli $conn): array
{
    startup_apps_ensure_schema($conn);
    $counts = [];
    try {
        $res = $conn->query('SELECT eso_id AS id, COUNT(*) AS n FROM startups WHERE eso_id IS NOT NULL GROUP BY eso_id');
        while ($res && ($row = $res->fetch_assoc())) {
            $counts[(int)$row['id']] = (int)$row['n'];
        }
    } catch (Throwable $e) {
        error_log('eso_startup_counts: ' . $e->getMessage());
    }
    return $counts;
}
