<?php
if (session_status() === PHP_SESSION_NONE) {
  session_start();
}
require_once dirname(__DIR__) . '/includes/site_cms.php';
require_once dirname(__DIR__) . '/includes/auth_lookup.php';
// Signed-in borrowers already have an account: start a new application in their portal.
if (isset($_SESSION['logged_in']) && auth_apply_url((int)($_SESSION['role'] ?? 0)) !== '') {
  header('Location: ' . auth_apply_url((int)$_SESSION['role']));
  exit;
}
$brand = site_settings($conn);

// "Who referred you?": loan officers and ESOs (includes/esos.php), Other or None.
// /apply?ref=<officer id> pre-selects an officer, so officers can share a link.
require_once dirname(__DIR__) . '/includes/esos.php';
$referralOfficers = [];
$referralEsos = [];
try {
  $referralOfficers = referral_officers($conn);
  $referralEsos = esos_list($conn);
} catch (Throwable $e) {
  error_log('Apply: could not load referrers: ' . $e->getMessage());
}
$referralPick = (int)($_GET['ref'] ?? 0);

// Version stamp so phones load new CSS/JS after a change instead of a cached copy.
$applyAsset = static function (string $path): string {
  $file = dirname(__DIR__) . '/' . ltrim($path, '/');
  return '/' . ltrim($path, '/') . (is_file($file) ? '?v=' . filemtime($file) : '');
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Apply for a loan | <?= site_e($brand['site_name']) ?></title>
  <!-- Favicon -->
<?= site_favicon_tags() ?>

  <!-- Reuse the shared application styles; avoid loading legacy CDN copies. -->
  <link rel="stylesheet" href="../assets/css/soft-ui-dashboard.css">
  <link rel="stylesheet" href="<?= site_e($applyAsset('assets/css/loanpro.css')) ?>">
  <link rel="stylesheet" href="<?= site_e($applyAsset('assets/css/profile-photo.css')) ?>">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
  <?= site_panel_style_tags() ?>
  <?= site_apply_style_tags() ?>

</head>
<body class="client-registration-page">
  <main class="main-content mt-0">
    <section>
      <div class="page-header min-vh-100 d-flex align-items-center">
        <div class="container">
          <div class="row justify-content-center">
            <div class="col-xl-8 col-lg-9 col-md-10">
              <div class="card card-plain mt-4">
                <div class="card-header text-white text-center">
                  <h3 class="font-weight-bold mb-0">Create an Account</h3>
                  <p class="mb-0">Join <?= site_e($brand['site_name']) ?> today</p>
                </div>
                <div class="card-body p-4">
                  <div class="returning-client">
                    <i class="fas fa-user-check" aria-hidden="true"></i>
                    <span><strong>Already have an account?</strong> Sign in to apply for a new loan or top-up.</span>
                    <a href="/login?next=apply" class="btn btn-sm btn-secondary mb-0">Sign in to apply</a>
                  </div>

                  <div class="step-indicator">
                    <div class="step active" id="step-1">1</div>
                    <div class="step" id="step-2">2</div>
                    <div class="step" id="step-3">3</div>
                  </div>

               
                  <div id="messageArea" class="alert" style="display: none; margin-bottom: 20px;">
                    <div id="messageContent"></div>
                  </div>

                  <form method="post" action="/clients/added_client.php" enctype="multipart/form-data" id="multiStepForm">
                
                    <div class="form-step active" data-step="1">
                      <h5 class="text-info mb-4">Personal Details</h5>
                      <div class="row">
                        <div class="col-md-6">
                          <input type="text" class="form-control" name="fname" placeholder="First Name" required>
                        </div>
                        <div class="col-md-6">
                          <input type="text" class="form-control" name="lname" placeholder="Last Name" required>
                        </div>
                        <div class="col-md-6">
                          <input type="text" class="form-control" name="username" placeholder="Username" required>
                        </div>
                        <div class="col-md-6">
                          <input type="text" class="form-control" name="nin" placeholder="National ID (NIN)" required>
                        </div>
                        <div class="col-md-6">
                          <label class="form-label">Upload National ID Front</label>
                          <input type="file" class="form-control" name="uploadid1" accept="image/*,application/pdf" required>
                        </div>
                        <div class="col-md-6">
                          <label class="form-label">Upload National ID Back</label>
                          <input type="file" class="form-control" name="uploadid2" accept="image/*,application/pdf" required>
                        </div>
                        <div class="col-md-6">
                         <label class="form-label">Select Your Gender</label>
                          <select name="gender" class="form-control" required>
                            <option value="">Select Your Gender</option>
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                          </select>
                        </div>
                        <div class="col-md-6">
                          <label class="form-label">Date of Birth</label>
                          <input type="date" class="form-control" name="dob" required>
                        </div>
                        <div class="col-md-6">
                          <input type="tel" class="form-control" name="phone" placeholder="Phone (e.g. 25677...)" required>
                        </div>
                        <div class="col-md-6">
                          <input type="email" class="form-control" name="email" placeholder="Email Address">
                        </div>
                        
                         <div class="col-md-6">
                          <input type="text" class="form-control" name="bank_name" placeholder="Bank Name" required>
                        </div>
                        <div class="col-md-6">
                          <input type="number" class="form-control" name="bank_account" placeholder="Bank Account">
                        </div>
                        
                      </div>
                      <div class="d-flex justify-content-end mt-4">
                      <button type="button" class="btn btn-info next-btn"> Next <i class="fas fa-arrow-right ms-2"></i></button>
                      </div>

                    </div>

                    <div class="form-step" data-step="2">
                      <h5 class="text-info mb-4">Business Information</h5>
                      <div class="row">
                        <div class="col-md-6">
  <select class="form-control" name="district" required>
    <option value="" disabled selected>Select District</option>
    <?php require_once __DIR__ . '/../includes/districts.php'; foreach (UGANDA_DISTRICTS as $d): ?>
    <option value="<?= htmlspecialchars($d) ?>"><?= htmlspecialchars($d) ?></option>
    <?php endforeach; ?>
  </select>
</div>

                      <!-- Business Name -->
<div class="col-md-6">
    <input type="text"
           class="form-control"
           name="business_name"
           placeholder="Business Name"
           required>
</div>

<!-- Business Type Select -->
<div class="col-md-6">
    <select class="form-control"
            id="businessTypeSelect"
            required>
        <option value="">Select Type of Business</option>
        <option value="Beauty salon">Beauty salon</option>
        <option value="Education">Education</option>
        <option value="Electronics">Electronics</option>
        <option value="Farming">Farming</option>
        <option value="Healthcare">Healthcare</option>
        <option value="Market stall">Market stall</option>
        <option value="Poultry keeping">Poultry keeping</option>
        <option value="Restaurant">Restaurant</option>
        <option value="Retail shop">Retail shop</option>
        <option value="Sell second hand clothes">Sell second hand clothes</option>
        <option value="Tailoring">Tailoring</option>
        <option value="Transportation">Transportation</option>
        <option value="Other">Other</option>
    </select>
</div>

<!-- Other Business Type -->
<div class="col-md-6 d-none" id="otherBusinessTypeField">
    <input type="text" class="form-control" id="otherBusinessInput" placeholder="Please specify business type">
</div>

<!-- Final Business Type -->
<input type="hidden" name="business_type" id="finalBusinessType">

                        <div class="col-md-6">
                          <input type="text" class="form-control" name="location" placeholder="Business Location" required>
                        </div>
                        <div class="col-md-6">
                          <label class="form-label">How long have you been in business?</label>
                          <select name="business_period" class="form-control" required>
                            <option value="">Select Period</option>
                            <option value="Less than 6 months">Less than 6 months</option>
                            <option value="6 months - 1 year">6 months - 1 year</option>
                            <option value="1 - 2 years">1 - 2 years</option>
                            <option value="2 - 5 years">2 - 5 years</option>
                            <option value="More than 5 years">More than 5 years</option>
                          </select>
                        </div>
                        <div class="col-md-6">
                          <label class="form-label" for="business_training">Have you ever received Financial/Business training?</label>
                          <select name="business_training" id="business_training" class="form-control" required>
                            <option value="">Select Yes or No</option>
                            <option value="1">Yes</option>
                            <option value="0">No</option>
                          </select>
                        </div>
                        <div class="col-md-6">
                          <label class="form-label">Upload Trading License (Optional)</label>
                          <input type="file" class="form-control" name="license" accept="image/*,application/pdf">
                        </div>
                        
                        <div class="col-md-6">
                          <label class="form-label">Sales Last Week (UGX)</label>
                          <select name="amount_last" class="form-control" required>
                            <option value="">Select Sales Range</option>
                            <option value="10,000 - 50,000">10,000 - 50,000</option>
                            <option value="50,000 - 100,000">50,000 - 100,000</option>
                            <option value="100,000 - 500,000">100,000 - 500,000</option>
                            <option value="500,000 - 1M">500,000 - 1M</option>
                            <option value="1 - 2M">1 - 2M</option>
                            <option value="Above 2M">Above 2M</option>
                          </select>
                        </div>
                        <div class="col-md-6">
                          <label class="form-label">Sales Two Weeks Ago (UGX)</label>
                          <select name="amount_this" class="form-control" required>
                            <option value="">Select Sales Range</option>
                             <option value="10,000 - 50,000">10,000 - 50,000</option>
                            <option value="50,000 - 100,000">50,000 - 100,000</option>
                            <option value="100,000 - 500,000">100,000 - 500,000</option>
                            <option value="500,000 - 1M">500,000 - 1M</option>
                            <option value="1 - 2M">1 - 2M</option>
                            <option value="Above 2M">Above 2M</option>
                          </select>
                        </div>
                        <div class="col-md-6">
                          <label class="form-label">Upload Business Photo</label>
                          <input type="file" class="form-control" name="stock" accept="image/*,application/pdf">
                        </div>
                      </div>
                      <div class="d-flex justify-content-between mt-4">
                        <button type="button" class="btn btn-secondary prev-btn"><i class="fa fa-arrow-left me-2"></i> Previous</button>
                        <button type="button" class="btn btn-info next-btn">Continue <i class="fa fa-arrow-right ms-2"></i></button>
                      </div>
                    </div>

                    <div class="form-step" data-step="3">
                      <h5 class="text-info mb-4">Next of Kin & Account Setup</h5>
                      <div class="row">
                        <div class="col-md-6">
                          <input type="text" class="form-control" name="nok_name" placeholder="Next of Kin Name" required>
                        </div>
                        <div class="col-md-6">
                          <input type="tel" class="form-control" name="nok_tel" placeholder="Next of Kin Phone" required>
                        </div>
                        <div class="col-md-6">
                          <input type="text" class="form-control" name="nok_rel" placeholder="Relationship to Next of Kin" required>
                        </div>
                         <div class="col-md-6">
                          <label>Your photo (selfie)</label>
                          <div class="selfie-box" data-selfie>
                            <div class="selfie-preview"><img alt="Your selfie" hidden><i class="fas fa-user"></i></div>
                            <div class="selfie-body">
                              <button type="button" class="btn btn-sm btn-primary mb-0" data-selfie-start><i class="fas fa-camera"></i> Take a selfie</button>
                              <div class="selfie-help" data-selfie-help>Use your phone or computer camera. Face the camera in good light, with no sunglasses or hat.</div>
                            </div>
                            <input type="file" class="selfie-input" name="profile_img" accept="image/jpeg,image/png" capture="user" required aria-label="Your selfie">
                          </div>
                        </div>
                        <div class="col-md-6">
                          <label for="referred_by">Who referred you?</label>
                          <select class="form-control" name="referred_by" id="referred_by" required>
                            <option value="">Select who referred you</option>
                            <?php if ($referralOfficers): ?>
                            <optgroup label="Loan officers">
                              <?php foreach ($referralOfficers as $officer): ?>
                                <option value="officer:<?= (int)$officer['id'] ?>"<?= $referralPick === (int)$officer['id'] ? ' selected' : '' ?>><?= site_e(trim($officer['fname'] . ' ' . $officer['lname'])) ?></option>
                              <?php endforeach; ?>
                            </optgroup>
                            <?php endif; ?>
                            <?php if ($referralEsos): ?>
                            <optgroup label="ESOs (Enterprise Support Organisations)">
                              <?php foreach ($referralEsos as $eso): ?>
                                <option value="eso:<?= (int)$eso['id'] ?>"><?= site_e($eso['name']) ?></option>
                              <?php endforeach; ?>
                            </optgroup>
                            <?php endif; ?>
                            <optgroup label="Something else">
                              <option value="other">Other (type the name)</option>
                              <option value="none">None, I found you myself</option>
                            </optgroup>
                          </select>
                          <input type="text" class="form-control mt-2" name="referral_other" id="referral_other" maxlength="190"
                                 placeholder="Who referred you? Type the name" hidden>
                        </div>
                        <script>
                          // "Other" shows a box for the name and makes it required.
                          (function () {
                            var pick = document.getElementById('referred_by');
                            var other = document.getElementById('referral_other');
                            function sync() {
                              var on = pick.value === 'other';
                              other.hidden = !on;
                              other.required = on;
                              if (!on) other.value = '';
                            }
                            pick.addEventListener('change', sync);
                            sync();
                          })();
                        </script>
                      </div>
                         <div class="col-md-6">
                          <label for="signature-pad">Your signature: sign in the box with your finger (or mouse)</label>
                          <div class="signature-wrapper">
                            <span class="signature-hint" aria-hidden="true"><i class="fas fa-signature"></i> Sign here</span>
                            <canvas id="signature-pad" role="img" aria-label="Signature pad"></canvas>
                            <input type="hidden" name="applicant_signature" id="signature-data" required>
                          </div>
                          <div class="signature-status empty" id="signature-status">
                            No signature drawn
                          </div>
                          <button type="button" class="btn btn-sm btn-danger mt-2" id="clear-signature">
                            Clear Signature
                          </button>
                        </div>
                      
                        
                        <div class="row">
                        <div class="col-md-6 position-relative">
                        <input type="password" class="form-control" id="password" name="password" placeholder="Create Password" minlength="6" required>
                        <span toggle="#password" class="fa fa-fw fa-eye toggle-password" style="position:absolute; top:50%; right:15px; transform:translateY(-50%);                         cursor:pointer;"></span>
                        </div>

    <div class="col-md-6 position-relative">
    <input type="password" class="form-control" id="con_password" name="con_password" placeholder="Confirm Password" minlength="6" required>
    <span toggle="#con_password" class="fa fa-fw fa-eye toggle-password" style="position:absolute; top:50%; right:15px; transform:translateY(-50%); cursor:pointer;"></span>
  </div>
</div>
                      <p class="text-sm mt-3 mb-0">By registering you agree that we may use your details to assess and manage your application, as explained in our <a href="/privacy-policy" target="_blank" class="text-info font-weight-bold">privacy policy</a>.</p>
                      <div class="d-flex justify-content-between mt-4">
                        <button type="button" class="btn btn-secondary prev-btn"><i class="fas fa-arrow-left me-2"></i> Previous</button>
                        <button type="submit" class="btn btn-success"><i class="fas fa-check me-2"></i> Register Now</button>
                      </div>
                    </div>
                  </form>

                </div>

                <div class="card-footer text-center pt-3">
                <p class="mb-0 text-sm">Have an account?
                <a href="../login" class="text-info font-weight-bold text-decoration-none">Login</a></p>
                </div>

              </div>
            </div>
          </div>
        </div>
      </div>
    </section>
  </main>
<script src="<?= site_e($applyAsset('assets/js/client-registration.js')) ?>" defer></script>
<script src="<?= site_e($applyAsset('assets/js/selfie-capture.js')) ?>" defer></script>

<script src="/assets/js/form-placeholders.js" defer></script>
</body>
</html>

