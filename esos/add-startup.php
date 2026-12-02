<?php
declare(strict_types=1);

/*
 * ESO portal: register a startup the ESO supports. It is created as a pending
 * application linked to this ESO; an admin approves it on People > Startups.
 */

require_once __DIR__ . '/portal.php';

if (empty($_SESSION['eso_portal_csrf'])) {
    $_SESSION['eso_portal_csrf'] = bin2hex(random_bytes(32));
}

$values = [];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    [$values, $errors] = startup_application_read($_POST);
    [$files, $fileErrors] = startup_docs_from_request($_FILES);
    $errors = array_merge($errors, $fileErrors);
    if (!hash_equals($_SESSION['eso_portal_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $errors = ['This page expired. Please submit the form again.'];
    }
    if (!$errors) {
        try {
            startup_application_create($conn, $values, 'eso', (int)$esoRow['id'], $files);
            $_SESSION['eso_portal_flash'] = $values['company_name'] . ' was registered and is waiting for approval. We will email the founder and you once it is reviewed.';
            header('Location: dashboard');
            exit;
        } catch (DomainException $e) {
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            error_log('ESO startup registration failed: ' . $e->getMessage());
            $errors[] = 'We could not save this startup right now. Please try again later.';
        }
    }
}

eso_page_start('Register a Startup', 'add-startup');
?>
<h3 class="fw-bold mb-1">Register a startup</h3>
<p class="text-muted">Enter the details of a business you support. We review each startup; once approved, the founder signs in with the username and password below to apply for financing.</p>

<?php if ($errors): ?>
    <div class="alert alert-danger"><?php foreach ($errors as $error): ?><div><?= eso_p_e($error) ?></div><?php endforeach; ?></div>
<?php endif; ?>

<div class="eso-card">
    <form class="enquiry-form" method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= eso_p_e($_SESSION['eso_portal_csrf']) ?>">
        <?= startup_application_fields_html($values, 'Create the founder\'s sign-in details and share them with the founder. They can change the password after signing in.') ?>
        <button type="submit" class="btn btn-success mt-2"><i class="fas fa-paper-plane me-1"></i> Register startup</button>
    </form>
</div>
<?php eso_page_end(); ?>
