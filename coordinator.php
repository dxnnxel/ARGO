<?php
session_start();
require_once 'db.php';
require_once 'submission_schema.php';

if (!isset($_SESSION["user_id"]) || !in_array($_SESSION["user_role"] ?? "", ["coordinator", "administrator"], true)) {
    header("Location: login.php");
    exit;
}
$userId = (int) $_SESSION['user_id'];

function run(mysqli $c, string $sql, string $types = '', array $p = []): array {
    $st = $c->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$p);
    $st->execute();
    $res = $st->get_result();
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/* ---------- submissions table (made once; safe to run every load) ---------- */
$conn->query('CREATE TABLE IF NOT EXISTS submissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    subject_id INT NOT NULL,
    instructor_id INT NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT "pending",      -- pending | approved | returned
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    remarks TEXT NULL
) ENGINE=InnoDB AUTO_INCREMENT=100001');

/* ---------- logged-in coordinator ---------- */
$me = run($conn, 'SELECT COALESCE(ep.first_name, sp.first_name) AS first_name, COALESCE(ep.last_name, sp.last_name) AS last_name
                    FROM users u
                    LEFT JOIN employee_profiles ep ON ep.user_id = u.id
                    LEFT JOIN student_profiles sp ON sp.user_id = u.id
                   WHERE u.id = ?', 'i', [$userId])[0] ?? [];
$name = trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? '')) ?: 'Coordinator';
$parts = preg_split('/\s+/', $name);
$initials = strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1));

/* ---------- queue ---------- */
$filter = in_array($_GET['status'] ?? '', ['pending', 'approved', 'returned'], true) ? $_GET['status'] : '';
/* A coordinator sees only submissions from instructors of the SAME department (employee_profiles.department).
   Administrators see everything, so they can inspect any queue. */
$isAdmin = ($_SESSION['user_role'] ?? '') === 'administrator';
$myDept  = trim(run($conn, 'SELECT department FROM employee_profiles WHERE user_id = ?', 'i', [$userId])[0]['department'] ?? '');
$scope   = $isAdmin ? '' : ($myDept === '' ? ' AND 1 = 0' : ' AND LOWER(TRIM(ep.department)) = LOWER(?)');
$scopeT  = ($isAdmin || $myDept === '') ? '' : 's';
$scopeP  = ($isAdmin || $myDept === '') ? [] : [$myDept];

$sql = 'SELECT sb.id, sb.status, sb.type, sb.submitted_at, s.code, s.section,
               (SELECT COUNT(*) FROM submission_students x WHERE x.submission_id = sb.id) AS late_n,
               (SELECT COUNT(*) FROM enrollments e2 WHERE sb.type = "full" AND sb.status = "approved" AND e2.subject_id = sb.subject_id
                   AND e2.user_id NOT IN (SELECT r.user_id FROM submission_reviews r WHERE r.submission_id = sb.id)) AS waiting,
               TRIM(CONCAT(COALESCE(ep.first_name, ""), " ", COALESCE(ep.last_name, ""))) AS instructor
          FROM submissions sb
          JOIN subjects s ON s.id = sb.subject_id
          LEFT JOIN employee_profiles ep ON ep.user_id = sb.instructor_id '
     . 'WHERE 1 = 1 ' . $scope . ($filter !== '' ? ' AND sb.status = ? ' : '')
     . 'ORDER BY (sb.status = "pending") DESC, sb.submitted_at DESC';
$rows = $filter !== '' ? run($conn, $sql, $scopeT . 's', array_merge($scopeP, [$filter]))
                       : run($conn, $sql, $scopeT, $scopeP);

$counts = ['pending' => 0, 'approved' => 0, 'returned' => 0];
foreach (run($conn, 'SELECT sb.status, COUNT(*) AS n FROM submissions sb
                      LEFT JOIN employee_profiles ep ON ep.user_id = sb.instructor_id
                     WHERE 1 = 1 ' . $scope . ' GROUP BY sb.status', $scopeT, $scopeP) as $r)
    if (isset($counts[$r['status']])) $counts[$r['status']] = (int) $r['n'];
$all = array_sum($counts);
$done = $counts['approved'] + $counts['returned'];
?>
    <!DOCTYPE html>
    <html>
        <head>
          <title>
            ARGO
          </title>
          <link rel="stylesheet" href="">
          <meta charset="UTF-8">
          <meta name="viewport" content="width=device-width, initial-scale=1.0">
          <link rel="stylesheet" href="argo.css?v=3">
    <link rel="stylesheet" href="responsive.css?v=2">
          <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
          <style>
            .sg-tabs{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px}
            .sg-tabs a{padding:6px 14px;border-radius:99px;border:1px solid #cdd9d2;background:#fff;color:#1f5f45;font-size:12px;font-weight:600;text-decoration:none}
            .sg-tabs a.on{background:#1b4d3a;border-color:#1b4d3a;color:#fff}
            .sg-grades-table tbody tr[data-href]{cursor:pointer}
            .sg-empty{text-align:center;padding:26px;color:#6b7f76}
            .badge{display:inline-block;padding:2px 10px;border-radius:99px;font-size:11px;font-weight:600}
            .badge.late{background:#fff4dd;color:#9a6b00}.badge.approved{background:#e3f4ea;color:#1f6b45}.badge.returned{background:#fdf3f2;color:#b3261e}
          </style>
         </head>
         <body>
        <!--sidebar-->
        <div class="sidebar">
        <!--profile-->
        <div class="brand">
        <div class="sidebar-logo">
         <img calss="logo" src="images/cvsulogo.png" alt="logo" class="logo"> 
        </div> 
         <div class="sys-title-card">
            <div class="sys-title"> A.R.G.O </div>
            <div class="sys-description">Academic Record Grades Organizer</div>
         </div> 
      </div>
        
       <div class="student_card">
        <div class="student_info">
         <div class="initial"><?= h($initials) ?></div> 
            <span><?= h($name) ?></span>
        </div>
       </div>
           <ul class="menu">
        <li>
          <a href="coordinator.php">
           <i class="fas fa-book-open fa-outline"></i> 
            <span>Submission Queue</span>
            </a>
       </li>
       <li>
                <a href="logout.php">
                    <i class="fas fa-sign-out-alt"></i>
                    <span>Log out</span>
                </a>
       </li>
     
    </ul>
  </div>
        <div class="main-content">
          <!--header-->
         <div class="header-wrapper">
          <div class="header-left">
              <img src="images/cvsulogo.png" alt="logo" class="logo"> 
          </div>
          <div class="header-center">
             <p> Coordinator Dashboard</p>
          </div>
          <div class="header-right">
            <div class="profile"><i class="far fa-user profile-icon"></i>
               <div class="profile-text"> 
                <h1><?= h($name) ?></h1>
                <p>COORDINATOR</p>
              </div>
              <div class="bell-wrap">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"></path>
                <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                 </svg>
                <span class="bell-dot"></span>
            </div>
          </div>
         </div>
         </div>
          <main class="sg-page">
    <h1 class="sg-page-title">SUBMITTED GRADES</h1>

    <div class="sg-layout">

      <!-- Table card -->
      <section class="sg-table-card">
        <div class="sg-tabs" style="padding:14px 14px 0">
          <a href="coordinator.php" class="<?= $filter === '' ? 'on' : '' ?>">All <?= $all ?></a>
          <a href="coordinator.php?status=pending" class="<?= $filter === 'pending' ? 'on' : '' ?>">Pending <?= $counts['pending'] ?></a>
          <a href="coordinator.php?status=approved" class="<?= $filter === 'approved' ? 'on' : '' ?>">Approved <?= $counts['approved'] ?></a>
          <a href="coordinator.php?status=returned" class="<?= $filter === 'returned' ? 'on' : '' ?>">Returned <?= $counts['returned'] ?></a>
        </div>
        <div class="sg-table-wrap">
          <table class="sg-grades-table">
            <thead>
              <tr>
                <th>SUBMISSION ID</th>
                <th>INSTRUCTOR</th>
                <th>SUBJECT</th>
                <th>PROGRAM</th>
                <th>DATE</th>
                <th>SECTION</th>
                <th class="sg-center">ACTIONS</th>
              </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
              <tr><td colspan="7" class="sg-empty">No submissions here yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r):
                  $pending = $r['status'] === 'pending';
                  $sect = (string) ($r['section'] ?? '');
                  preg_match('/^[A-Za-z]+/', $sect, $m);
                  $href = 'approval.php?submission_id=' . (int) $r['id']; ?>
              <tr data-href="<?= h($href) ?>">
                <td><?= (int) $r['id'] ?></td>
                <td class="sg-bold"><?= h($r['instructor'] ?: 'Instructor') ?></td>
                <td><?= h($r['code']) ?><?php if ($r['type'] === 'late'): ?> <span class="badge late">Late &middot; <?= (int) $r['late_n'] ?> student<?= (int) $r['late_n'] === 1 ? '' : 's' ?></span><?php endif; ?></td>
                <td><?= h($m[0] ?? '—') ?></td>
                <td class="sg-bold"><?= h(date('n/j/Y', strtotime($r['submitted_at']))) ?></td>
                <td><?= h($sect !== '' ? $sect : '—') ?></td>
                <td class="sg-center">
                  <?php if ($pending): ?>
                    <a href="<?= h($href) ?>" class="sg-btn-review">REVIEW</a>
                  <?php else: ?>
                    <span class="badge <?= h($r['status']) ?>"><?= $r['status'] === 'approved' ? 'Approved' : 'Returned' ?></span>
                    <?php if ((int) $r['waiting'] > 0): ?>
                      <a href="<?= h($href) ?>" class="sg-btn-review">REVIEW</a> <span class="badge late"><?= (int) $r['waiting'] ?> waiting</span>
                    <?php else: ?>
                      <a href="<?= h($href) ?>" class="sg-link-view">VIEW</a>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="sg-table-footer">
          <button type="button" class="sg-btn-outline" id="btnReviewSel">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
              <polyline points="14 2 14 8 20 8"/>
              <line x1="8" y1="13" x2="16" y2="13"/>
              <line x1="8" y1="17" x2="16" y2="17"/>
            </svg>
            REVIEW SELECTED SUBMISSION
          </button>
        </div>
      </section>
    </div>
  </main>

 <aside class="subsum-panel">

    <!-- Title -->
    <div class="subsum-header">
      <i class="far fa-file-lines subsum-header-icon"></i>
      <h2 class="subsum-title">APPROVAL QUEUE STATISTICS</h2>
    </div>

    <!-- Stats -->
    <ul class="subsum-stats">
      <li class="subsum-stat">
        <span class="subsum-stat-label">Total Pending approval:</span>
        <span class="subsum-stat-value" id="sumTotal"><?= $counts['pending'] ?></span>
      </li>
      <li class="subsum-stat">
        <span class="subsum-stat-label">Total Approval Done:</span>
        <span class="subsum-stat-value" id="sumPassed"><?= $done ?></span>
      </li>
    </ul>

    <!-- Info box -->
    <div class="subsum-note">
      <h3 class="subsum-note-title">Approved Records</h3>
      <p class="subsum-note-text">
       Approved Records will be seen in the student account portal for transparency of their grades and performances.
      </p>
    </div>
  </aside>
         </div>
   <script src="script.js"></script>
   <script>
   (function () {
     var rows = document.querySelectorAll('tr[data-href]'), chosen = null;
     rows.forEach(function (tr) {
       tr.addEventListener('click', function (e) {
         if (e.target.closest('a')) return;            // the Review / View links work on their own
         rows.forEach(function (x) { x.classList.remove('sg-selected'); });
         tr.classList.add('sg-selected'); chosen = tr;
       });
     });
     document.getElementById('btnReviewSel').onclick = function () {
       if (!chosen) { alert('Click a submission in the table first.'); return; }
       location.href = chosen.dataset.href;
     };
   })();
   </script>
         </body>
    </html>
