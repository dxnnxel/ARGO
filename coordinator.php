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
           <?php require_once 'theme.php'; echo themeHead($conn); ?>
          <link rel="stylesheet" href="argo.css?v=14">
    <link rel="stylesheet" href="responsive.css?v=5">
          <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
         
          <style>
            /* banner in row 2, the submissions table takes the full width in row 3 (no right panel) */
            .main-content:has(> .ins-dashboard-container):has(> .sg-page) { grid-template-columns: minmax(0, 1fr); }
            .main-content:has(> .ins-dashboard-container):has(> .sg-page) > .sg-page { grid-column: 1; grid-row: 3; align-self: start; }
          </style>
         </head>
         <body>
        <!--sidebar-->
        <div class="sidebar">
        <!--profile-->
        <div class="brand">
        <div class="sidebar-logo">
         <div class="sidebar-logo"><div class="initial"><img class="logo" src="images/cvsulogo.png" alt="CvSU logo"></div></div>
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
          <a href="coordinator.php" class="active">
           <i class="fas fa-book-open"></i> 
            <span>Submission Queue</span>
            </a>
       </li>
       <?php include 'settings_menu.php'; ?>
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
         
              <img src="images/cvsulogo.png" alt="logo" class="logo"> 
       
          <div class="header-center">
             <p> Coordinator Dashboard</p>
          </div>
          <div class="header-right">
            <div class="profile"><i class="far fa-user profile-icon"></i>
               <div class="profile-text"> 
                <h1><?= h($name) ?></h1>
                <p>COORDINATOR</p>
              </div>
          </div>        
         </div>
         </div>
         
         <!--dashboard banner (same design as the instructor dashboard)-->
         <div class="ins-dashboard-container">
            <div class="date">
               <p><?= date('l, F j') ?></p>
            </div>
            <div class="dahsboard-card">
               <div class="dahsboard">
                  <span class="your-classes">Submission Queue</span>
                  <div class="message">
                  <span class="motiv">Set High Goals, Get High Grades</span>
                  <span class="motiv">Aim High, Achieve Higher</span>
                  </div>
               </div>
            </div>
            <div class="stats">
               <div class="R">
                  <span class="stats-num"><?= $counts['pending'] ?></span>
                  <span class="stats-label">Pending approval</span>
               </div>
               <div class="C">
                  <span class="stats-num"><?= $done ?></span>
                  <span class="stats-label">Approval done</span>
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


         </div>
   <script src="script.js?v-=2"></script>
   <script src="settings.js"></script>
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
