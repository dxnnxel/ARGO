<?php
session_start();
require_once 'db.php';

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
  <link rel="stylesheet" href="argo.css?v=3">
  <link rel="stylesheet" href="responsive.css?v=3">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  <style>
    .gr-pending { color: #9aa6a0; }
    .gr-gwa-note { font-size: 12px; color: #6b7c74; margin-left: 4px; }
    .gr-empty { padding: 32px; text-align: center; color: #6b7c74; }
    .gr-td--code { color: #6b7c74; }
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
      <li><a href="fgrades.php"  class="active"><i class="fas fa-file-alt"></i><span>Final Grades</span></a></li>
      <li><a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>Log out</span></a></li>
    </ul>
  </div>

  <!--main-content-->
  <div class="main-content">
    <div class="header-wrapper">
      <div class="header-left"><img src="images/cvsulogo.png" alt="logo" class="logo"></div>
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
          <div><h1 class="gr-title">Final Grades</h1></div>
        </div>

        <div class="gr-table-wrap">
          <table class="gr-table">
            <thead>
              <tr>
                <th class="gr-th gr-th--left">Subject</th>
                <th class="gr-th">Code</th>
                <th class="gr-th">Initial Grade (Midterm)</th>
                <th class="gr-th">Final Grade</th>
                <th class="gr-th">Remarks</th>
              </tr>
            </thead>
            <tbody>
            <?php if (!$subjects): ?>
              <tr><td class="gr-empty" colspan="5">No grades have been recorded yet.</td></tr>
            <?php else: foreach ($subjects as $s):
                $hasFin = $s['final_grade'] !== null && $s['final_grade'] !== '';
                $hasMid = $s['midterm_grade'] !== null && $s['midterm_grade'] !== '';
                $rowRemark = $hasFin ? remark((float)$s['final_grade']) : '';
            ?>
              <tr class="gr-row">
                <td class="gr-td gr-td--name"><?= htmlspecialchars($s['subject_name']) ?></td>
                <td class="gr-td gr-td--code"><?= htmlspecialchars($s['subject_code']) ?></td>
                <td class="gr-td">
                  <?php if ($hasMid): ?>
                    <span class="gr-score"><?= fmt($s['midterm_grade']) ?></span>
                  <?php else: ?><span class="gr-pending">Not yet recorded</span><?php endif; ?>
                </td>
                <td class="gr-td">
                  <?php if ($hasFin): ?>
                    <span class="gr-score"><?= fmt($s['final_grade']) ?></span>
                  <?php else: ?><span class="gr-pending">Not yet recorded</span><?php endif; ?>
                </td>
                <td class="gr-td"><?= $rowRemark !== '' ? htmlspecialchars($rowRemark) : '<span class="gr-pending">Pending</span>' ?></td>
              </tr>
            <?php endforeach; endif; ?>
            </tbody>
          </table>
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
          <button class="gr-download-btn" onclick="downloadPDF()">↓ Download</button>
        </div>
      </div>
    </div>
  </div>
   <script src="script.js?v=2"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
  <script>
    function downloadPDF() {
      const el  = document.querySelector('.card-Consultation');
      const btn = el.querySelector('.gr-download-btn');
      btn.style.display = 'none';              // hide the button in the PDF

      html2pdf().set({
        margin: 10,
        filename: 'Final_Grades.pdf',
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2 },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'landscape' }
      }).from(el).save().then(() => { btn.style.display = ''; });
    }
  </script>
  <script src="script.js?v=2"></script>

  
</body>
   
</html>
