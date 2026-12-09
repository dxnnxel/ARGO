<?php
session_start();
require_once 'db.php';
require_once 'term.php';   // only the current semester counts here; older ones are in archive.php

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

/* ---------- Profile ---------- */
$stmt = $conn->prepare('SELECT * FROM student_profiles WHERE user_id = ?');
$stmt->bind_param('i', $_SESSION['user_id']);
$stmt->execute();
$profile = $stmt->get_result()->fetch_assoc();

$name = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
if ($name === '') $name = 'Student';

/* ---------- Grade settings (EDIT THESE to match your grading system) ---------- */
// Weight of each category inside a term (should add up to 100).
$WEIGHTS = ['activity' => 30, 'quiz' => 30, 'exam' => 40];

// Percentage -> grade (CvSU scale). Checked from top to bottom.
function percentToGrade($p) {
    $scale = [[98,1.00],[95,1.25],[92,1.50],[89,1.75],[86,2.00],
              [83,2.25],[80,2.50],[77,2.75],[75,3.00]];
    foreach ($scale as [$min, $g]) if ($p >= $min) return $g;
    return 5.00;
}

/* ---------- Load every scored activity of the student's enrolled subjects ----------
   Individual activities read activity_scores; group activities read group_scores
   through group_members. Activities with no score yet are ignored. */
$uid = (int)$_SESSION['user_id'];
$stmt = $conn->prepare(
    'SELECT sub.id AS subject_id, sub.code, sub.title,
            a.term, a.category, a.max_score,
            CASE WHEN a.is_group = 1 THEN gs.score ELSE s.score END AS score
       FROM enrollments e
       JOIN subjects sub ON sub.id = e.subject_id
  LEFT JOIN activities a ON a.subject_id = sub.id
  LEFT JOIN activity_scores s ON s.activity_id = a.id AND s.user_id = e.user_id
  LEFT JOIN group_members gm ON gm.subject_id = sub.id AND gm.user_id = e.user_id
  LEFT JOIN group_scores gs ON gs.activity_id = a.id AND gs.group_id = gm.group_id
      WHERE e.user_id = ?
        AND NOT ' . archivedCond('sub') . '
      ORDER BY sub.code'
);
$stmt->bind_param('i', $uid);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Totals per subject -> term -> category
$data = [];
foreach ($rows as $r) {
    $id = $r['subject_id'];
    if (!isset($data[$id])) {
        $data[$id] = ['code' => $r['code'], 'title' => $r['title'], 'terms' => []];
    }
    if ($r['term'] === null || $r['score'] === null) continue; // not graded yet
    $t = $r['term']; $c = $r['category'];
    $data[$id]['terms'][$t][$c]['got'] = ($data[$id]['terms'][$t][$c]['got'] ?? 0) + (float)$r['score'];
    $data[$id]['terms'][$t][$c]['max'] = ($data[$id]['terms'][$t][$c]['max'] ?? 0) + (float)$r['max_score'];
}

// Term percentage: weighted by category, using only categories that have scores
function termPercent($cats, $weights) {
    $sum = 0; $w = 0;
    foreach ($cats as $cat => $v) {
        if ($v['max'] > 0 && isset($weights[$cat])) {
            $sum += ($v['got'] / $v['max'] * 100) * $weights[$cat];
            $w   += $weights[$cat];
        }
    }
    return $w > 0 ? $sum / $w : null;
}

$subjects = [];
foreach ($data as $d) {
    $mp = isset($d['terms']['midterm']) ? termPercent($d['terms']['midterm'], $WEIGHTS) : null;
    $fp = isset($d['terms']['finals'])  ? termPercent($d['terms']['finals'],  $WEIGHTS) : null;
    $mid = $mp !== null ? percentToGrade($mp) : null;
    $fin = null;
    // Final grade = average of the midterm and finals grades, once finals exist
    if ($mid !== null && $fp !== null) $fin = round(($mid + percentToGrade($fp)) / 2, 2);
    $subjects[] = [
        'subject_code'  => $d['code'],
        'subject_name'  => $d['title'],
        'midterm_grade' => $mid,
        'final_grade'   => $fin,
    ];
}

/* ---------- GWA computation ---------- */
$midSum = 0; $midCount = 0;
$finSum = 0; $finCount = 0;
$recorded = 0; // subjects that have at least a midterm or a final grade

foreach ($subjects as $s) {
    $hasMid = $s['midterm_grade'] !== null && $s['midterm_grade'] !== '';
    $hasFin = $s['final_grade']   !== null && $s['final_grade']   !== '';
    if ($hasMid) { $midSum += (float)$s['midterm_grade']; $midCount++; }
    if ($hasFin) { $finSum += (float)$s['final_grade'];   $finCount++; }
    if ($hasMid || $hasFin) $recorded++;
}

$initialGwa = $midCount > 0 ? $midSum / $midCount : null;
$finalGwa   = $finCount > 0 ? $finSum / $finCount : null;

/* Final GWA overwrites Initial GWA only when every recorded subject
   already has a final grade. Otherwise the Initial GWA is shown. */
$finalComplete = $recorded > 0 && $finCount === $recorded;

if ($finalComplete) {
    $gwaLabel = 'Final GWA';
    $gwa      = $finalGwa;
} else {
    $gwaLabel = 'Initial GWA';
    $gwa      = $initialGwa;
}

function fmt($v) { return ($v === null || $v === '') ? '—' : number_format((float)$v, 2); }

function remark($g) {
    if ($g === null) return '';
    if ($g <= 1.50) return 'Excellent';
    if ($g <= 2.00) return 'Very Good';
    if ($g <= 2.50) return 'Good';
    if ($g <= 3.00) return 'Passed';
    return 'Failed';
}
?>
<!DOCTYPE html>
<html>
<head>
  <title>ARGO</title>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <?php require_once 'theme.php'; echo themeHead($conn); ?>
  <link rel="stylesheet" href="argo.css?v=11">
  <link rel="stylesheet" href="responsive.css?v=5">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  <style>
    .gr-pending { color: #9aa6a0; }
    .gr-gwa-note { font-size: 12px; color: #6b7c74; margin-left: 4px; }
    .gr-empty { padding: 32px; text-align: center; color: #6b7c74; }
    .gr-summary { display: flex; flex-wrap: wrap; gap: 16px; padding: 24px 32px; }
    .gr-stat { flex: 1 1 140px; background: #eef4f0; border: 1px solid #c5d3ca; border-radius: 12px; padding: 16px; text-align: center; }
    .gr-stat-num { display: block; font-size: 28px; font-weight: bold; color: #194b32; }
    .gr-stat-label { font-size: 12px; color: #6b7c74; }
  </style>
</head>
<body>
  <!--sidebar-->
  <div class="sidebar">
    <div class="brand">
      <div class="sidebar-logo">
        <img src="images/cvsulogo.png" alt="logo" class="logo">
      </div>
      <div class="sys-title-card">
        <div class="sys-title">A.R.G.O</div>
        <div class="sys-description">Academic Record Grades Organizer</div>
      </div>
    </div>
    <div class="student_card">
      <div class="student_info">
        <div class="initial"><?php
          $parts = preg_split('/\s+/', trim($name));
          $initials = strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1));
          echo htmlspecialchars($initials);
        ?></div>
        <span><?= htmlspecialchars($name) ?></span>
      </div>
    </div>
    <ul class="menu">
      <li><a href="student.php"><i class="fas fa-book-open"></i><span> My Subject</span></a></li>
      <li><a href="fgrades.php"  class="active"><i class="fas fa-file-alt"></i><span>Grades</span></a></li>
      <li><a href="archive.php"><i class="fas fa-archive"></i><span>Archive</span></a></li>
      <?php include 'settings_menu.php'; ?>
      <li><a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>Log out</span></a></li>
    </ul>
  </div>

  <!--main-content-->
  <div class="main-content">
    <div class="header-wrapper">
     <img src="images/cvsulogo.png" alt="logo" class="logo">
      <div class="header-center"><p>CvSU E-Grade</p></div>
      <div class="header-right">
        <div class="profile"><i class="far fa-user profile-icon"></i>
          <div class="profile-text">
            <h1><?= htmlspecialchars($name) ?></h1>
            <p>STUDENT PROFILE</p>
          </div>
        
        </div>
      </div>
    </div>

    <div class="card-container">
      <div class="card-Consultation">
        <div class="gr-header">
          <div><h1 class="gr-title">General Weighted Average</h1></div>
        </div>

        <div class="gr-summary">
          <?php if (!$subjects): ?>
            <div class="gr-empty">You are not enrolled in any subject yet.</div>
          <?php else: ?>
            <div class="gr-stat"><span class="gr-stat-num"><?= count($subjects) ?></span><span class="gr-stat-label">Enrolled subjects</span></div>
            <div class="gr-stat"><span class="gr-stat-num"><?= $midCount ?></span><span class="gr-stat-label">With midterm grade</span></div>
            <div class="gr-stat"><span class="gr-stat-num"><?= $finCount ?></span><span class="gr-stat-label">With final grade</span></div>
          <?php endif; ?>
        </div>

        <div class="gr-footer">
          <div class="gr-overall">
            <span class="gr-overall-label"><?= htmlspecialchars($gwaLabel) ?></span>
            <span class="gr-grade-pill"><?= fmt($gwa) ?></span>
            <?php if ($gwa !== null): ?>
              <span class="gr-badge"><?= htmlspecialchars(remark($gwa)) ?></span>
            <?php endif; ?>
            <?php if (!$finalComplete && $gwa !== null): ?>
              <span class="gr-gwa-note">Based on midterm grades. Updates to Final GWA once all final grades are recorded.</span>
            <?php endif; ?>
          </div>
          <button class="gr-download-btn" onclick="window.print()">↓ Download</button>
        </div>
      </div>
    </div>
  </div>
  
</body>
    <script src="script.js?v=2"></script>
    <script src="settings.js"></script>
</html>
