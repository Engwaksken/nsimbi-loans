<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Session and database
|--------------------------------------------------------------------------
*/
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../../includes/loan_products.php';
require_once __DIR__ . '/../../includes/loan_financing.php';
require_once __DIR__ . '/../../includes/staff_business_loans.php';

if (empty($_SESSION['logged_in'])) {
    http_response_code(403);

    exit(
        '<div class="alert alert-danger">
            <i class="fas fa-lock"></i>
            Your session has expired. Please sign in again.
        </div>'
    );
}

// Signed in is not enough: clients, startups and ESOs have sessions too.
require_once __DIR__ . '/../../includes/staff_guard.php';
staff_area_require('html');

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);

    exit(
        '<div class="alert alert-danger">
            <i class="fas fa-database"></i>
            Database connection was not established.
        </div>'
    );
}

$conn->set_charset('utf8mb4');

date_default_timezone_set('Africa/Kampala');

/*
|--------------------------------------------------------------------------
| Helper functions
|--------------------------------------------------------------------------
*/
function addLoanEscape(mixed $value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function addLoanTableHasColumn(
    mysqli $conn,
    string $table,
    string $column
): bool {
    $sql = "
        SELECT COUNT(*) AS total
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param(
        'ss',
        $table,
        $column
    );

    $stmt->execute();

    $result = $stmt->get_result();
    $exists = false;

    if ($result && ($row = $result->fetch_assoc())) {
        $exists = (int)($row['total'] ?? 0) > 0;
    }

    $stmt->close();

    return $exists;
}

/*
|--------------------------------------------------------------------------
| Determine whether loan.client_type exists
|--------------------------------------------------------------------------
| When this column exists, duplicate-loan checks can distinguish customers,
| members and startups that happen to share the same numerical ID.
|--------------------------------------------------------------------------
*/
$loanHasClientType = addLoanTableHasColumn(
    $conn,
    'loan',
    'client_type'
);

/*
|--------------------------------------------------------------------------
| Determine startup primary key
|--------------------------------------------------------------------------
| Supports databases using either startups.id or startups.startup_id.
|--------------------------------------------------------------------------
*/
$startupIdColumn = addLoanTableHasColumn(
    $conn,
    'startups',
    'id'
) ? 'id' : 'startup_id';

/*
|--------------------------------------------------------------------------
| Eligible client collections
|--------------------------------------------------------------------------
*/
staff_business_ensure_schema($conn);
$customers = [];
$members   = [];
$startups  = [];
$organisations = [];

// Loan officers only pick their own clients (officer_client_sql() is '' for
// everyone else). Organisation loans are told apart by loan.organisation_id.
require_once __DIR__ . '/../../includes/officer_assignment.php';
organisations_ensure_table($conn);

/*
|--------------------------------------------------------------------------
| Customer query
|--------------------------------------------------------------------------
*/
if ($loanHasClientType) {
    $customerDuplicateCondition = "
        AND NOT EXISTS (
            SELECT 1
            FROM loan l
            WHERE l.client_id = c.user_id
              AND l.client_type = 'customer'
              AND UPPER(TRIM(l.status)) IN (
                  'PENDING',
                  'OUTSTANDING',
                  'OVERDUE',
                  'ACTIVE',
                  'APPROVED'
              )
        )
    ";
} else {
    $customerDuplicateCondition = "
        AND NOT EXISTS (
            SELECT 1
            FROM loan l
            WHERE l.client_id = c.user_id
              AND l.organisation_id IS NULL
              AND UPPER(TRIM(l.status)) IN (
                  'PENDING',
                  'OUTSTANDING',
                  'OVERDUE',
                  'ACTIVE',
                  'APPROVED'
              )
        )
    ";
}

$customerCategorySql = addLoanTableHasColumn($conn, 'customers', 'client_category')
    ? "COALESCE(c.client_category, 'business')"
    : "'business'";

$customerSql = "
    SELECT
        {$customerCategorySql} AS client_category,
        c.user_id AS client_id,
        TRIM(
            CONCAT(
                COALESCE(u.fname, ''),
                ' ',
                COALESCE(u.lname, '')
            )
        ) AS client_name,
        COALESCE(c.phone, '') AS phone,
        COALESCE(c.nin, '') AS nin,
        COALESCE(c.loan_limit, 0) AS loan_limit,
        COALESCE(c.business_name, '') AS organisation
    FROM customers c
    INNER JOIN user u
        ON u.id = c.user_id
    WHERE u.status = 1
      AND c.active = 1
      {$customerDuplicateCondition}" . officer_client_sql('c', 'customer') . "
    ORDER BY
        u.fname ASC,
        u.lname ASC
";

$customerResult = $conn->query($customerSql);

if ($customerResult) {
    foreach ($customerResult->fetch_all(MYSQLI_ASSOC) as $row) {
        $clientId = (int)($row['client_id'] ?? 0);
        $name     = trim((string)($row['client_name'] ?? ''));
        $phone    = trim((string)($row['phone'] ?? ''));
        $business = trim((string)($row['organisation'] ?? ''));

        if ($clientId <= 0) {
            continue;
        }

        if ($name === '') {
            $name = 'Customer #' . $clientId;
        }

        $label = $name;

        if ($phone !== '') {
            $label .= ' - ' . $phone;
        }

        if ($business !== '') {
            $label .= ' (' . $business . ')';
        }

        $customers[] = [
            'id'       => $clientId,
            'label'    => $label,
            'limit'    => (float)($row['loan_limit'] ?? 0),
            'category' => ($row['client_category'] ?? '') === 'new_onboarded' ? 'new_onboarded' : 'business',
            'other_loans' => person_other_loans_text($conn, $clientId, $row['nin'], $phone),
        ];
    }

    $customerResult->free();
} else {
    error_log(
        '[Add Loan Form] Customer query failed: ' .
        $conn->error
    );
}

/*
|--------------------------------------------------------------------------
| Member/staff query
|--------------------------------------------------------------------------
*/
/* A salary loan and a business loan can be open at the same time, so staff are
   listed once for each kind they do not have open. */
$memberBusinessColumns = implode(', ', array_map(static fn(string $c): string => 'm.' . $c, array_keys(STAFF_BUSINESS_FIELDS)));

foreach (array_keys(STAFF_LOAN_PURPOSES) as $memberPurpose) {
$memberDuplicateCondition = '
        AND NOT EXISTS (
            SELECT 1 FROM loan l
            WHERE l.client_id = m.user_id AND ' . staff_open_loan_sql('l', $memberPurpose) . '
        )
';

$memberSql = "
    SELECT
        m.user_id AS client_id,
        TRIM(
            CONCAT(
                COALESCE(u.fname, ''),
                ' ',
                COALESCE(u.lname, '')
            )
        ) AS client_name,
        COALESCE(m.phone, '') AS phone,
        COALESCE(m.nin, '') AS nin,
        {$memberBusinessColumns},
        COALESCE(m.loan_limit, 0) AS loan_limit,
        COALESCE(m.employer, '') AS organisation
    FROM members m
    INNER JOIN user u
        ON u.id = m.user_id
    WHERE u.status = 1
      {$memberDuplicateCondition}" . officer_client_sql('m', 'member') . "
    ORDER BY
        u.fname ASC,
        u.lname ASC
";

$memberResult = $conn->query($memberSql);

if ($memberResult) {
    foreach ($memberResult->fetch_all(MYSQLI_ASSOC) as $row) {
        $clientId = (int)($row['client_id'] ?? 0);
        $name     = trim((string)($row['client_name'] ?? ''));
        $phone    = trim((string)($row['phone'] ?? ''));
        $employer = trim((string)($row['organisation'] ?? ''));

        if ($clientId <= 0) {
            continue;
        }

        if ($name === '') {
            $name = 'Member #' . $clientId;
        }

        $label = $name;

        if ($phone !== '') {
            $label .= ' - ' . $phone;
        }

        if ($employer !== '') {
            $label .= ' (' . $employer . ')';
        }

        $memberBusiness = staff_business_from_input($row);
        $members[] = [
            'id'    => $clientId,
            'label' => $label,
            'purpose'     => $memberPurpose,
            'business'    => $memberBusiness,
            'other_loans' => person_other_loans_text($conn, $clientId, $row['nin'], $phone),
            // Business limits need the sales of the business; none until they are given.
            'limit' => $memberPurpose === 'salary'
                ? (float)($row['loan_limit'] ?? 0)
                : (staff_business_error($memberBusiness) === '' ? staff_business_limit($memberBusiness, $clientId) : 0.0),
        ];
    }

    $memberResult->free();
} else {
    error_log(
        '[Add Loan Form] Member query failed: ' .
        $conn->error
    );
}
}

/*
|--------------------------------------------------------------------------
| Startup query
|--------------------------------------------------------------------------
*/
if ($loanHasClientType) {
    $startupDuplicateCondition = "
        AND NOT EXISTS (
            SELECT 1
            FROM loan l
            WHERE l.client_id = s.{$startupIdColumn}
              AND l.client_type = 'startup'
              AND UPPER(TRIM(l.status)) IN (
                  'PENDING',
                  'OUTSTANDING',
                  'OVERDUE',
                  'ACTIVE',
                  'APPROVED'
              )
        )
    ";
} else {
    $startupDuplicateCondition = "
        AND NOT EXISTS (
            SELECT 1
            FROM loan l
            WHERE l.client_id = s.{$startupIdColumn}
              AND l.organisation_id IS NULL
              AND UPPER(TRIM(l.status)) IN (
                  'PENDING',
                  'OUTSTANDING',
                  'OVERDUE',
                  'ACTIVE',
                  'APPROVED'
              )
        )
    ";
}

$startupStatusCondition = '';

if (addLoanTableHasColumn($conn, 'startups', 'status')) {
    $startupStatusCondition = "
        AND (
            s.status IS NULL
            OR TRIM(s.status) = ''
            OR LOWER(TRIM(s.status)) = 'active'
        )
    ";
}

$startupSql = "
    SELECT
        s.{$startupIdColumn} AS client_id,
        COALESCE(
            NULLIF(TRIM(s.company_name), ''),
            NULLIF(TRIM(s.ceo_name), ''),
            CONCAT('Startup #', s.{$startupIdColumn})
        ) AS client_name,
        COALESCE(s.company_name, '') AS company_name,
        COALESCE(s.ceo_name, '') AS ceo_name,
        COALESCE(s.phone, '') AS phone
    FROM startups s
    WHERE 1 = 1
      {$startupStatusCondition}
      {$startupDuplicateCondition}" . officer_client_sql('s', 'startup') . "
    ORDER BY
        s.company_name ASC,
        s.ceo_name ASC
";

$startupResult = $conn->query($startupSql);

if ($startupResult) {
    while ($row = $startupResult->fetch_assoc()) {
        $clientId   = (int)($row['client_id'] ?? 0);
        $company    = trim((string)($row['company_name'] ?? ''));
        $clientName = trim((string)($row['client_name'] ?? ''));
        $ceoName    = trim((string)($row['ceo_name'] ?? ''));
        $phone      = trim((string)($row['phone'] ?? ''));

        if ($clientId <= 0) {
            continue;
        }

        $label = $company !== ''
            ? $company
            : $clientName;

        if ($label === '') {
            $label = 'Startup #' . $clientId;
        }

        if (
            $ceoName !== '' &&
            strcasecmp($ceoName, $label) !== 0
        ) {
            $label .= ' - ' . $ceoName;
        }

        if ($phone !== '') {
            $label .= ' - ' . $phone;
        }

        $startups[] = [
            'id'    => $clientId,
            'label' => $label,
            'limit' => null,
        ];
    }

    $startupResult->free();
} else {
    error_log(
        '[Add Loan Form] Startup query failed: ' .
        $conn->error
    );
}

$totalEligible = count($customers)
    + count($members)
    + count($startups);

// Keep organisation clients distinct from startup applicants.
if (addLoanTableHasColumn($conn, 'organisations', 'id')) {
    $organisationResult = $conn->query("SELECT o.id, o.company_name, o.ceo_name, o.phone FROM organisations o WHERE o.status = 'active'" . officer_client_sql('o', 'organisation') . " ORDER BY o.company_name");
    if ($organisationResult) {
        while ($row = $organisationResult->fetch_assoc()) {
            $organisations[] = [
                'id' => (int)$row['id'],
                'label' => trim((string)$row['company_name']) . ' - ' . trim((string)$row['ceo_name']) . ' - ' . trim((string)$row['phone']),
            ];
        }
        $organisationResult->free();
    }
}
$totalEligible += count($organisations);

/*
|--------------------------------------------------------------------------
| ?type= from the dashboard cards: list only that kind of borrower
|--------------------------------------------------------------------------
*/
$typeLabels = [
    'customer' => ['Customer', 'customers'],
    'member' => ['Staff / Member', 'staff or members'],
    'startup' => ['Startup', 'startups'],
    'organisation' => ['Organisation', 'organisations'],
];
$onlyType = (string)($_GET['type'] ?? '');
if (isset($typeLabels[$onlyType])) {
    if ($onlyType !== 'customer') $customers = [];
    if ($onlyType !== 'member') $members = [];
    if ($onlyType !== 'startup') $startups = [];
    if ($onlyType !== 'organisation') $organisations = [];
    $totalEligible = count($customers) + count($members) + count($startups) + count($organisations);
} else {
    $onlyType = '';
}

/*
|--------------------------------------------------------------------------
| Loan products for customer and staff (member) loans
|--------------------------------------------------------------------------
*/
$loanProducts = [];

foreach (['business', 'new_onboarded', 'staff'] as $productCategory) {
    foreach (loan_products_for_client($conn, $productCategory) as $productRow) {
        $loanProducts[$productRow['id']] = $productRow;
    }
}
?>

<form
    id="form-add-loan"
    method="post"
    action="includes/process-new-loan.php"
    autocomplete="off"
    onsubmit="
        event.preventDefault();

        var form = this;
        var clientRef = form.querySelector('[name=client_ref]');
        var clientType = form.querySelector('[name=client_type]');
        var clientId = form.querySelector('[name=client_id]');
        var loanPeriod = form.querySelector('[name=loan_period]');
        var amount = form.querySelector('[name=amount]');
        var submitButton = form.querySelector('[type=submit]');
        var messageBox = form.querySelector('[data-loan-message]');

        var selectedParts = clientRef && clientRef.value
            ? clientRef.value.split(':')
            : [];

        clientType.value = selectedParts[0] || '';
        clientId.value = selectedParts[1] || '';
        form.querySelector('[name=loan_purpose]').value = selectedParts[2] || '';

        messageBox.style.display = 'none';
        messageBox.textContent = '';

        if (!clientType.value || !clientId.value) {
            messageBox.className = 'alert alert-danger';
            messageBox.textContent =
                'Please select a valid client.';
            messageBox.style.display = 'block';

            return false;
        }

        var selectedPeriod = parseInt(
            loanPeriod.value,
            10
        );

        /*
         * Validate the loan period according to the selected client type.
         *
         * Customer and member / staff: set by the loan product
         * Startup / organisation: 1-36 months
         */
        var productSelect = form.querySelector('[name=product_id]');
        var productOption = productSelect && productSelect.selectedOptions
            ? productSelect.selectedOptions[0]
            : null;
        var usesProduct = clientType.value === 'customer' || clientType.value === 'member';

        if (
            usesProduct &&
            (!productOption || !productOption.value)
        ) {
            messageBox.className = 'alert alert-danger';
            messageBox.textContent =
                'Please choose a loan product for this client.';
            messageBox.style.display = 'block';

            if (productSelect && productSelect.focus) productSelect.focus();

            return false;
        }

        if (usesProduct) {
            var chosenProduct = JSON.parse(productOption.getAttribute('data-product'));
            var chosenAmount = parseFloat(amount.value) || 0;
            // Admins may give any amount from 10,000, outside the product's limits too.
            if (chosenAmount < 10000) {
                messageBox.className = 'alert alert-danger';
                messageBox.textContent = 'The amount must be at least UGX '
                    + Number(10000).toLocaleString() + '.';
                messageBox.style.display = 'block';

                amount.focus();

                return false;
            }
        }

        if (
            (clientType.value === 'startup' || clientType.value === 'organisation') &&
            (
                !selectedPeriod ||
                selectedPeriod < 1 ||
                selectedPeriod > 36
            )
        ) {
            messageBox.className = 'alert alert-danger';
            messageBox.textContent =
                (clientType.value === 'organisation' ? 'Organisation' : 'Startup') + ' loans must use a period between 1 and 36 months.';
            messageBox.style.display = 'block';

            loanPeriod.focus();

            return false;
        }

        var loanTypeSelect = form.querySelector('[name=loan_type]');
        var typeOption = loanTypeSelect.selectedOptions[0];
        var neededDocument = typeOption ? typeOption.getAttribute('data-document') : '';
        var attachmentInput = form.querySelector('#loan_attachments');

        if (neededDocument && attachmentInput.files.length === 0) {
            messageBox.className = 'alert alert-danger';
            messageBox.textContent =
                typeOption.textContent.trim() + ' needs the ' + neededDocument + ' attached.';
            messageBox.style.display = 'block';

            attachmentInput.focus();

            return false;
        }

        var loanAmount = parseFloat(
            amount.value
        );

        if (
            !loanAmount ||
            loanAmount < 1000
        ) {
            messageBox.className = 'alert alert-danger';
            messageBox.textContent =
                'Loan amount must be at least UGX 1,000.';
            messageBox.style.display = 'block';

            amount.focus();

            return false;
        }

        var originalButtonHtml = submitButton.innerHTML;

        submitButton.disabled = true;
        submitButton.innerHTML =
            '<i class=\'fas fa-spinner fa-spin\'></i> Creating loan...';

        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
        .then(function (response) {
            return response.text().then(function (responseText) {
                var result;

                try {
                    result = JSON.parse(responseText);
                } catch (error) {
                    console.error(
                        'Invalid server response (HTTP ' + response.status + ' from ' + response.url + '):',
                        responseText
                    );

                    throw new Error(
                        response.status === 404
                            ? 'The loan service could not be found (HTTP 404). Please refresh the page and try again.'
                            : 'The server returned an unexpected response (HTTP ' + response.status + '). Check the PHP error log.'
                    );
                }

                if (!response.ok || !result.success) {
                    throw new Error(
                        result.message ||
                        'The loan could not be created.'
                    );
                }

                return result;
            });
        })
        .then(function (result) {
            messageBox.className = 'alert alert-success';
            messageBox.textContent = result.message;
            messageBox.style.display = 'block';

            submitButton.innerHTML =
                '<i class=\'fas fa-check\'></i> Loan created';

            setTimeout(function () {
                if (
                    window.Modal &&
                    typeof window.Modal.close === 'function'
                ) {
                    window.Modal.close('m-add-loan');
                }

                window.location.href =
                    result.redirect ||
                    'pending_loans.php';
            }, 800);
        })
        .catch(function (error) {
            console.error(error);

            messageBox.className = 'alert alert-danger';
            messageBox.textContent =
                error && error.message
                    ? error.message
                    : 'The loan could not be created.';

            messageBox.style.display = 'block';

            submitButton.disabled = false;
            submitButton.innerHTML = originalButtonHtml;
        });

        return false;
    "
>
    <div
        class="alert"
        data-loan-message
        role="alert"
        aria-live="polite"
        style="display:none;margin-bottom:1rem"
    ></div>

    <?php if ($totalEligible === 0): ?>
        <div class="alert alert-warning">
            <i class="fas fa-exclamation-triangle"></i>

            No eligible <?= $onlyType !== '' ? $typeLabels[$onlyType][1] : 'clients' ?> are currently available.
            <?= $onlyType !== '' ? 'Those' : 'Clients' ?> with pending or open loans are not shown.
        </div>
    <?php endif; ?>

    <div class="grid-2">

        <!-- Client -->
        <div
            class="form-group"
            style="grid-column:1/-1"
        >
            <label
                class="form-label"
                for="client_ref"
            >
                Select <?= $onlyType !== '' ? $typeLabels[$onlyType][0] : 'Client' ?>
                <span class="text-danger">*</span>
            </label>

            <select
                name="client_ref"
                id="client_ref"
                class="form-select"
                data-search-select="Search by name, phone, business or employer"
                required
                onchange="
                    var form = this.form;
                    var parts = (this.value || '').split(':');
                    var clientType = parts[0] || '';
                    var clientId = parts[1] || '';
                    var loanPeriod = form.querySelector('[name=loan_period]');
                    var rateDisplay = form.querySelector('[data-interest-rate]');
                    var periodHelp = form.querySelector('[data-period-help]');
                    var productGroup = form.querySelector('[data-product-group]');
                    var productSelect = form.querySelector('[name=product_id]');
                    var periodGroup = form.querySelector('[data-period-group]');
                    /* Customers and staff (members) borrow on a loan product. */
                    var isCustomer = clientType === 'customer' || clientType === 'member';
                    var chosen = this.selectedOptions[0];
                    var isBusiness = parts[2] === 'business';
                    form.querySelector('[name=loan_purpose]').value = parts[2] || '';

                    /* Staff business loans also need the details of the business. */
                    var businessGroup = form.querySelector('[data-business-group]');
                    var business = isBusiness ? JSON.parse(chosen.getAttribute('data-business')) : {};
                    businessGroup.style.display = isBusiness ? '' : 'none';
                    Array.prototype.forEach.call(businessGroup.querySelectorAll('[data-business-field]'), function (field) {
                        field.disabled = !isBusiness;
                        field.value = business[field.name] || '';
                    });

                    var otherLoans = chosen ? (chosen.getAttribute('data-other-loans') || '') : '';
                    var otherBox = form.querySelector('[data-other-loans-box]');
                    otherBox.textContent = otherLoans ? 'This person already has other open loans: ' + otherLoans + '.' : '';
                    otherBox.style.display = otherLoans ? '' : 'none';

                    var category = clientType === 'member'
                        ? (isBusiness ? 'business' : 'staff')
                        : (clientType === 'customer' && this.selectedOptions[0]
                            ? (this.selectedOptions[0].getAttribute('data-category') || 'business')
                            : '');

                    productGroup.style.display = isCustomer ? '' : 'none';
                    periodGroup.style.display = isCustomer ? 'none' : '';
                    productSelect.required = isCustomer;
                    loanPeriod.required = !isCustomer;
                    productSelect.value = '';
                    form.querySelector('[data-product-help]').textContent = isCustomer
                        ? 'The product sets the period, interest, processing fee and late penalty.'
                        : '';
                    Array.prototype.forEach.call(productSelect.options, function (option) {
                        var cat = option.getAttribute('data-category');
                        if (!cat) return;
                        /* Staff see only staff products; clients never see them. */
                        var show = category === 'staff'
                            ? cat === 'staff'
                            : cat !== 'staff' && (cat === 'all' || cat === category);
                        option.hidden = !show;
                        option.disabled = !show;
                    });

                    form.querySelector('[name=client_type]').value =
                        clientType;

                    form.querySelector('[name=client_id]').value =
                        clientId;

                    loanPeriod.innerHTML = '';

                    var placeholder = document.createElement('option');
                    placeholder.value = '';
                    placeholder.textContent =
                        ' Select loan period ';

                    loanPeriod.appendChild(placeholder);

                    var addMonth = function (month) {
                        var option = document.createElement('option');

                        option.value = String(month);
                        option.textContent =
                            month + (month === 1 ? ' month' : ' months');

                        loanPeriod.appendChild(option);
                    };

                    if (isCustomer) {
                        rateDisplay.value = 'Select a loan product';
                        periodHelp.textContent = '';
                    } else if (clientType === 'startup' || clientType === 'organisation') {
                        /*
                         * Startup and organisation loans run 1 to 36 months.
                         * The rate depends on the period (see loan_period).
                         */
                        for (
                            var startupMonth = <?= STARTUP_LOAN_MIN_MONTHS ?>;
                            startupMonth <= <?= STARTUP_LOAN_MAX_MONTHS ?>;
                            startupMonth++
                        ) {
                            addMonth(startupMonth);
                        }

                        rateDisplay.value = 'Select loan period';

                        periodHelp.textContent = '<?= addLoanEscape(startup_loan_rate_help()) ?>';
                    } else {
                        rateDisplay.value = '';

                        periodHelp.textContent =
                            'Select a client to view available periods.';
                    }
                "
            >
                <option value="">
                     Choose an eligible <?= $onlyType !== '' ? strtolower($typeLabels[$onlyType][0]) : 'client' ?> 
                </option>

                <?php if ($customers): ?>
                    <optgroup label="Customers">
                        <?php foreach ($customers as $customer): ?>
                            <option
                                value="customer:<?= (int)$customer['id'] ?>"
                                data-category="<?= addLoanEscape($customer['category']) ?>"
                                data-other-loans="<?= addLoanEscape($customer['other_loans']) ?>"
                            >
                                <?= addLoanEscape($customer['label']) ?>

                                <?php if ((float)$customer['limit'] > 0): ?>
                                     Limit: UGX
                                    <?= number_format((float)$customer['limit']) ?>
                                <?php endif; ?>
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endif; ?>

                <?php foreach (STAFF_LOAN_PURPOSES as $purpose => $purposeLabel): ?>
                    <?php $purposeMembers = array_filter($members, static fn(array $m): bool => $m['purpose'] === $purpose); ?>
                    <?php if (!$purposeMembers) continue; ?>
                    <optgroup label="Members / Staff - <?= addLoanEscape($purposeLabel) ?>">
                        <?php foreach ($purposeMembers as $member): ?>
                            <option
                                value="member:<?= (int)$member['id'] ?>:<?= addLoanEscape($purpose) ?>"
                                data-other-loans="<?= addLoanEscape($member['other_loans']) ?>"
                                <?php if ($purpose === 'business'): ?>data-business="<?= addLoanEscape(json_encode($member['business'])) ?>"<?php endif; ?>
                            >
                                <?= addLoanEscape($member['label']) ?>

                                <?php if ((float)$member['limit'] > 0): ?>
                                     Limit: UGX
                                    <?= number_format((float)$member['limit']) ?>
                                <?php endif; ?>
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>

                <?php if ($startups): ?>
                    <optgroup label="Startups">
                        <?php foreach ($startups as $startup): ?>
                            <option
                                value="startup:<?= (int)$startup['id'] ?>"
                            >
                                <?= addLoanEscape($startup['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endif; ?>
                <?php if ($organisations): ?>
                    <optgroup label="Organisations">
                        <?php foreach ($organisations as $organisation): ?>
                            <option value="organisation:<?= (int)$organisation['id'] ?>"><?= addLoanEscape($organisation['label']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endif; ?>
            </select>

            <small class="form-help">
                Only <?= $onlyType !== '' ? $typeLabels[$onlyType][1] : 'clients' ?> without pending or open loans are listed. Staff can have a salary loan and a business loan at the same time.<?php if ($onlyType !== ''): ?> <a href="#" onclick="addLoanModal(); return false;">Show all clients</a><?php endif; ?>
            </small>

            <div class="alert alert-warning mt-2" data-other-loans-box style="display:none"></div>

            <input type="hidden" name="loan_purpose" value="">

            <input
                type="hidden"
                name="client_type"
                id="client_type"
                value=""
            >

            <input
                type="hidden"
                name="client_id"
                id="client_id"
                value=""
            >
        </div>

        <!-- The business, for staff business loans -->
        <div style="grid-column:1/-1;display:none" data-business-group>
            <div class="grid-2">
                <?= staff_business_fields_html([], 'form-group', true) ?>
            </div>
        </div>

        <!-- Loan product (customers and staff) -->
        <div
            class="form-group"
            style="grid-column:1/-1;display:none"
            data-product-group
        >
            <label
                class="form-label"
                for="loan_product_id"
            >
                Loan Product
                <span class="text-danger">*</span>
            </label>

            <?php if ($loanProducts): ?>
                <select
                    name="product_id"
                    id="loan_product_id"
                    class="form-select"
                    onchange="
                        var option = this.selectedOptions[0];
                        var form = this.form;
                        var help = form.querySelector('[data-product-help]');
                        var rateDisplay = form.querySelector('[data-interest-rate]');
                        if (!option || !option.value) {
                            rateDisplay.value = 'Select a loan product';
                            help.textContent = 'The product sets the period, interest, processing fee and late penalty.';
                            return;
                        }
                        var p = JSON.parse(option.getAttribute('data-product'));
                        rateDisplay.value = (+p.interest_rate.toFixed(2)) + '% per month (' + p.interest_type + ')';
                        help.textContent = p.term_label + ', ' + p.repayment_frequency + ' repayments, processing fee UGX '
                            + Number(p.processing_fee).toLocaleString() + ', ' + p.penalty_note + '. Amount: UGX '
                            + Number(10000).toLocaleString() + ' or more.';
                        var amount = form.querySelector('[name=amount]');
                        amount.min = 10000; // admins may go outside the product's limits
                        amount.removeAttribute('max');
                    "
                >
                    <option value="">Select a loan product</option>
                    <?php foreach ($loanProducts as $loanProduct): ?>
                        <option
                            value="<?= (int)$loanProduct['id'] ?>"
                            data-category="<?= addLoanEscape($loanProduct['client_category']) ?>"
                            data-product="<?= addLoanEscape(json_encode(loan_product_public($loanProduct))) ?>"
                        >
                            <?= addLoanEscape(loan_product_label($loanProduct)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php else: ?>
                <div class="alert alert-warning mb-0">
                    No active loan products. Add one under Loans &gt; Loan Products before issuing customer or staff loans.
                </div>
                <input type="hidden" name="product_id" value="">
            <?php endif; ?>

            <small class="form-help" data-product-help></small>
        </div>

        <!-- Amount -->
        <div class="form-group">
            <label
                class="form-label"
                for="loan_amount"
            >
                Amount (UGX)
                <span class="text-danger">*</span>
            </label>

            <input
                type="number"
                name="amount"
                id="loan_amount"
                class="form-control"
                placeholder="For example: 500000"
                min="1000"
                step="1000"
                required
            >
        </div>

        <!-- Loan period (startups, organisations) -->
        <div class="form-group" data-period-group>
            <label
                class="form-label"
                for="loan_period"
            >
                Loan Period
                <span class="text-danger">*</span>
            </label>

            <select
                name="loan_period"
                id="loan_period"
                class="form-select"
                required
                onchange="
                    var form = this.form;
                    var clientType =
                        form.querySelector('[name=client_type]').value;

                    var rateDisplay =
                        form.querySelector('[data-interest-rate]');

                    if (clientType === 'startup' || clientType === 'organisation') {
                        /* Same tiers as startup_loan_rate() in includes/loan_financing.php. */
                        var months = parseInt(this.value, 10);
                        if (!months) {
                            rateDisplay.value = 'Select loan period';
                        } else if (months <= 1) {
                            rateDisplay.value = '10%';
                        } else if (months <= 6) {
                            rateDisplay.value = '12%';
                        } else {
                            rateDisplay.value = (+(2.8 * months).toFixed(2)) + '% (2.8% x ' + months + ' months)';
                        }
                    }
                "
            >
                <option value="">
                    Select a client first
                </option>
            </select>

            <small
                class="form-help"
                data-period-help
            >
                Select a client to view the permitted loan period.
            </small>
        </div>

        <!-- Interest display -->
        <div class="form-group">
            <label
                class="form-label"
                for="interest_rate_display"
            >
                Interest Rate
            </label>

            <input
                type="text"
                id="interest_rate_display"
                class="form-control"
                data-interest-rate
                value=""
                placeholder="Calculated automatically"
                readonly
            >

            <small class="form-help">
                Interest is calculated securely by the server.
            </small>
        </div>

        <!-- Status -->
        <div class="form-group">
            <label class="form-label">
                Application Status
            </label>

            <input
                type="text"
                class="form-control"
                value="Pending approval"
                readonly
            >
        </div>

        <!-- Type of loan -->
        <div class="form-group">
            <label class="form-label" for="loan_type">
                Type of Loan
                <span class="text-danger">*</span>
            </label>

            <select
                name="loan_type"
                id="loan_type"
                class="form-select"
                required
                onchange="
                    var option = this.selectedOptions[0];
                    var form = this.form;
                    var needed = option ? option.getAttribute('data-document') : '';
                    form.querySelector('[data-loan-type-help]').textContent = option ? option.getAttribute('data-hint') : '';
                    form.querySelector('[data-financing-party]').style.display = needed ? '' : 'none';
                    form.querySelector('[data-financing-party-label]').textContent = this.value === 'lpo' ? 'Buyer who issued the LPO' : 'Supplier';
                    form.querySelector('[data-attachments-label]').textContent = needed ? needed : 'Attachments (optional)';
                    form.querySelector('[data-attachments-required]').style.display = needed ? '' : 'none';
                "
            >
                <?php foreach (loan_financing_types() as $typeKey => $typeInfo): ?>
                    <option
                        value="<?= addLoanEscape($typeKey) ?>"
                        data-document="<?= addLoanEscape($typeInfo['document']) ?>"
                        data-hint="<?= addLoanEscape($typeInfo['hint']) ?>"
                    ><?= addLoanEscape($typeInfo['label']) ?></option>
                <?php endforeach; ?>
            </select>

            <small class="form-help" data-loan-type-help><?= addLoanEscape(loan_financing_types()['standard']['hint']) ?></small>
        </div>

        <!-- Supplier / LPO issuer -->
        <div class="form-group" data-financing-party style="display:none">
            <label class="form-label" for="financing_party" data-financing-party-label>Supplier</label>
            <input
                type="text"
                name="financing_party"
                id="financing_party"
                class="form-control"
                maxlength="190"
                placeholder="Company name"
            >
        </div>

        <!-- Attachments -->
        <div class="form-group" style="grid-column:1/-1">
            <label class="form-label" for="loan_attachments">
                <span data-attachments-label>Attachments (optional)</span>
                <span class="text-danger" data-attachments-required style="display:none">*</span>
            </label>

            <input
                type="file"
                name="attachments[]"
                id="loan_attachments"
                class="form-control"
                accept="application/pdf,image/jpeg,image/png,image/webp"
                multiple
            >

            <small class="form-help">
                PDF, JPG, PNG or WebP, up to <?= LOAN_ATTACHMENT_MAX_FILES ?> files of 8 MB each.
            </small>
        </div>

        <!-- Notes -->
        <div
            class="form-group"
            style="grid-column:1/-1"
        >
            <label
                class="form-label"
                for="loan_notes"
            >
                Reason for the Loan <span class="text-danger">*</span>
            </label>

            <textarea
                name="notes"
                id="loan_notes"
                class="form-control"
                rows="3"
                maxlength="1000"
                placeholder="Enter the purpose of the loan"
                required
            ></textarea>
        </div>

        <div
            class="form-group"
            style="grid-column:1/-1"
        >
            <label
                class="form-label"
                for="loan_expected_impact"
            >
                Expected Growth or Impact <span class="text-danger">*</span>
            </label>

            <textarea
                name="expected_impact"
                id="loan_expected_impact"
                class="form-control"
                rows="3"
                maxlength="1000"
                placeholder="If the loan is approved, what does the applicant expect to achieve with it?"
                required
            ></textarea>
        </div>

        <div class="form-group">
            <label class="form-label" for="loan_has_existing_loans">
                Other Loans Right Now? <span class="text-danger">*</span>
            </label>
            <select
                name="has_existing_loans"
                id="loan_has_existing_loans"
                class="form-select"
                required
                onchange="
                    var box = this.form.querySelector('[data-existing-loans-details]');
                    var yes = this.value === 'yes';
                    box.hidden = !yes;
                    box.querySelector('textarea').required = yes;
                "
            >
                <option value="">Choose</option>
                <option value="no">No</option>
                <option value="yes">Yes</option>
            </select>
            <small class="form-help"><?= htmlspecialchars(LOAN_EXISTING_LOANS_HINT) ?></small>
        </div>

        <div class="form-group" style="grid-column:1/-1" data-existing-loans-details hidden>
            <label class="form-label" for="loan_existing_loans_details">
                About the Other Loans <span class="text-danger">*</span>
            </label>
            <textarea
                name="existing_loans_details"
                id="loan_existing_loans_details"
                class="form-control"
                rows="3"
                maxlength="1000"
                placeholder="Who the applicant owes, how much is left to pay and the monthly payment"
            ></textarea>
        </div>
    </div>

    <div class="d-flex gap-3 justify-end mt-4">
        <button
            type="button"
            class="btn btn-ghost"
            onclick="
                if (
                    window.Modal &&
                    typeof window.Modal.close === 'function'
                ) {
                    window.Modal.close('m-add-loan');
                }
            "
        >
            Cancel
        </button>

        <button
            type="submit"
            name="add"
            class="btn btn-primary"
            <?= $totalEligible === 0 ? 'disabled' : '' ?>
        >
            <i class="fas fa-check"></i>
            Create Loan
        </button>
    </div>
</form>
