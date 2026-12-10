<?php
declare(strict_types=1);

/**
 * Loan officers' travel logs and weekly outreach plans, for admins (1) and
 * accountants (6) only: how the transport stipend was used, and against
 * which planned field activity. Officers see their own in the mobile app.
 */

require "nav-head.php";
require_once dirname(__DIR__) . '/includes/outreach.php';

if (!in_array((int)$role, [1, 6], true)) {
    http_response_code(403);
    echo '<div class="container-fluid py-4"><div class="alert alert-danger">Only admins and accountants can view travel logs.</div></div>';
    require "footer.php";
    exit;
}

outreach_ensure_schema($conn);

function tl_h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$tz = new DateTimeZone(OUTREACH_TZ);
$monthParam = (string)($_GET['month'] ?? '');
$month = DateTimeImmutable::createFromFormat('!Y-m', $monthParam, $tz);
if (!$month || $month->format('Y-m') !== $monthParam) {
    $month = (new DateTimeImmutable('first day of this month', $tz))->setTime(0, 0);
}
$from = $month->format('Y-m-01 00:00:00');
$to = $month->modify('last day of this month')->format('Y-m-d 23:59:59');
$officerId = max(0, (int)($_GET['officer'] ?? 0));

$officers = [];
$res = $conn->query('SELECT id, TRIM(CONCAT(COALESCE(fname, ""), " ", COALESCE(lname, ""))) AS name FROM user WHERE role = ' . OFFICER_ROLE . ' ORDER BY fname, lname');
foreach ($res->fetch_all(MYSQLI_ASSOC) as $o) {
    $officers[(int)$o['id']] = $o['name'];
}

// Per-officer totals for the month.
$s = $conn->prepare('
    SELECT officer_id,
           COUNT(*) AS trips,
           COALESCE(SUM(amount), 0) AS total,
           SUM(plan_item_id IS NOT NULL) AS planned,
           SUM(subject_id IS NOT NULL) AS linked,
           SUM(outcome IS NOT NULL) AS with_outcome
    FROM travel_logs
    WHERE trip_at BETWEEN ? AND ?
    GROUP BY officer_id
');
$s->bind_param('ss', $from, $to);
$s->execute();
$summary = [];
foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
    $summary[(int)$row['officer_id']] = $row;
}
$s->close();

// Plans made for weeks starting in the month.
$s = $conn->prepare('SELECT officer_id, COUNT(*) AS n FROM outreach_plans WHERE week_start BETWEEN ? AND ? GROUP BY officer_id');
$monthFirst = $month->format('Y-m-01');
$monthLast = $month->modify('last day of this month')->format('Y-m-d');
$s->bind_param('ss', $monthFirst, $monthLast);
$s->execute();
$planCounts = [];
foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
    $planCounts[(int)$row['officer_id']] = (int)$row['n'];
}
$s->close();

$trips = [];
$plans = [];
if ($officerId > 0) {
    $trips = travel_log_query($conn, 't.officer_id = ? AND t.trip_at BETWEEN ? AND ?', 'iss', [$officerId, $from, $to], 1000, 0);
    $s = $conn->prepare('SELECT week_start FROM outreach_plans WHERE officer_id = ? AND week_start BETWEEN ? AND ? ORDER BY week_start');
    $s->bind_param('iss', $officerId, $monthFirst, $monthLast);
    $s->execute();
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $plans[] = outreach_plan_get($conn, $officerId, $row['week_start']);
    }
    $s->close();
}

$label = fn(array $map, ?string $code) => $code === null || $code === '' ? '' : ($map[$code] ?? $code);
$ugx = fn($n) => 'UGX ' . number_format((float)$n);
$monthLabel = $month->format('F Y');
?>
<style>
.tl-card { background:#fff; border-radius:18px; box-shadow:0 8px 24px rgba(15,23,42,.08); margin-bottom:1.2rem; overflow:hidden; }
.tl-card-header { padding:1rem 1.2rem; border-bottom:1px solid #e5e7eb; display:flex; justify-content:space-between; align-items:center; gap:1rem; flex-wrap:wrap; }
.tl-scroll { width:100%; overflow-x:auto; }
.tl-table { width:100%; margin:0; }
.tl-table th { background:#f8fafc; color:#64748b; font-size:.72rem; text-transform:uppercase; letter-spacing:.05em; padding:.8rem 1rem; white-space:nowrap; }
.tl-table td { padding:.75rem 1rem; vertical-align:top; }
.tl-muted { color:#64748b; font-size:.85rem; }
.tl-plan { padding:1rem 1.2rem; border-top:1px solid #e5e7eb; }
</style>

<div class="container-fluid py-4">
  <h4 class="mb-1">Travel Logs</h4>
  <p class="tl-muted mb-3">Loan officers' transport spending and the field work it paid for. Officers record trips in the mobile app; receipts are not required.</p>

  <form data-auto-filter method="get" class="d-flex flex-wrap gap-2 align-items-end mb-3">
    <div>
      <label class="form-label small mb-1" for="tl-month">Month</label>
      <input type="month" id="tl-month" name="month" class="form-control" value="<?= tl_h($month->format('Y-m')) ?>">
    </div>
    <div>
      <label class="form-label small mb-1" for="tl-officer">Officer</label>
      <select id="tl-officer" name="officer" class="form-select">
        <option value="0">All officers (summary)</option>
        <?php foreach ($officers as $id => $name): ?>
          <option value="<?= $id ?>"<?= $id === $officerId ? ' selected' : '' ?>><?= tl_h($name) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button class="btn btn-primary" type="submit">Show</button>
  </form>

  <div class="tl-card">
    <div class="tl-card-header"><strong>Summary, <?= tl_h($monthLabel) ?></strong></div>
    <div class="tl-scroll">
      <table class="table tl-table">
        <thead><tr><th>Officer</th><th>Trips</th><th>Total spent</th><th>On a planned activity</th><th>Linked to a client or startup</th><th>Outcome recorded</th><th>Weekly plans</th></tr></thead>
        <tbody>
        <?php $grand = 0; foreach ($officers as $id => $name): $r = $summary[$id] ?? null; $grand += (int)($r['total'] ?? 0); ?>
          <tr>
            <td><a href="travel_logs?month=<?= tl_h($month->format('Y-m')) ?>&amp;officer=<?= $id ?>"><?= tl_h($name) ?></a></td>
            <td><?= (int)($r['trips'] ?? 0) ?></td>
            <td><?= $ugx($r['total'] ?? 0) ?></td>
            <td><?= (int)($r['planned'] ?? 0) ?></td>
            <td><?= (int)($r['linked'] ?? 0) ?></td>
            <td><?= (int)($r['with_outcome'] ?? 0) ?></td>
            <td><?= (int)($planCounts[$id] ?? 0) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th>Total</th><th></th><th><?= $ugx($grand) ?></th><th colspan="4"></th></tr></tfoot>
      </table>
    </div>
  </div>

  <?php if ($officerId > 0): ?>
  <div class="tl-card">
    <div class="tl-card-header"><strong>Trips by <?= tl_h($officers[$officerId] ?? 'officer') ?>, <?= tl_h($monthLabel) ?></strong><span class="tl-muted"><?= count($trips) ?> trips</span></div>
    <div class="tl-scroll">
      <table class="table tl-table">
        <thead><tr><th>When</th><th>Amount</th><th>Transport</th><th>Destination</th><th>Purpose</th><th>Client / startup</th><th>Planned activity</th><th>Outcome</th></tr></thead>
        <tbody>
        <?php if (!$trips): ?><tr><td colspan="8" class="tl-muted">No trips logged this month.</td></tr><?php endif; ?>
        <?php foreach ($trips as $t): ?>
          <tr>
            <td><?= tl_h(date('D j M, H:i', strtotime($t['trip_at']))) ?></td>
            <td><?= $ugx($t['amount']) ?></td>
            <td><?= tl_h($label(TRAVEL_TRANSPORT, $t['transport'])) ?></td>
            <td><?= tl_h($t['destination']) ?></td>
            <td><?= tl_h($t['purpose']) ?></td>
            <td><?= $t['subject_type'] ? tl_h(ucfirst($t['subject_type']) . ': ' . $t['subject_name']) : '' ?></td>
            <td><?= $t['plan_item_id'] ? tl_h(date('D j M', strtotime($t['plan_item_date'])) . ' · ' . $label(OUTREACH_ACTIVITIES, $t['plan_item_activity']) . ' · ' . $t['plan_item_location']) : '<span class="tl-muted">Not planned</span>' ?></td>
            <td><?= tl_h($label(TRAVEL_OUTCOMES, $t['outcome'])) ?><?php if ($t['outcome_notes'] !== ''): ?><div class="tl-muted"><?= nl2br(tl_h($t['outcome_notes'])) ?></div><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="tl-card">
    <div class="tl-card-header"><strong>Weekly outreach plans</strong><span class="tl-muted">Weeks starting in <?= tl_h($monthLabel) ?></span></div>
    <?php if (!$plans): ?><div class="tl-plan tl-muted">No plans for these weeks.</div><?php endif; ?>
    <?php foreach ($plans as $p): ?>
      <div class="tl-plan">
        <strong>Week of <?= tl_h(date('j M Y', strtotime($p['week_start']))) ?></strong>
        <?php if ($p['notes'] !== ''): ?><div class="tl-muted"><?= nl2br(tl_h($p['notes'])) ?></div><?php endif; ?>
        <div class="tl-scroll mt-2">
          <table class="table tl-table">
            <thead><tr><th>Day</th><th>Location</th><th>Activity</th><th>Client / startup</th><th>Target</th><th>Trips</th></tr></thead>
            <tbody>
            <?php foreach ($p['items'] as $i): ?>
              <tr>
                <td><?= tl_h(date('D j M', strtotime($i['planned_date']))) ?></td>
                <td><?= tl_h($i['location']) ?></td>
                <td><?= tl_h($label(OUTREACH_ACTIVITIES, $i['activity'])) ?><?php if ($i['notes'] !== ''): ?><div class="tl-muted"><?= nl2br(tl_h($i['notes'])) ?></div><?php endif; ?></td>
                <td><?= $i['subject_type'] ? tl_h(ucfirst($i['subject_type']) . ': ' . $i['subject_name']) : '' ?></td>
                <td><?= tl_h($i['target']) ?></td>
                <td><?= (int)$i['trip_count'] ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<?php require "footer.php"; ?>
