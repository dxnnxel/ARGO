<?php
session_start();
require_once 'db.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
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
function pct($v): string { return rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.'); }
function num($v): string { return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.'); }
function rating(float $eq): string {
    if ($eq <= 1.25) return 'Outstanding';
    if ($eq <= 1.75) return 'Very Satisfactory';
    if ($eq <= 2.50) return 'Satisfactory';
    if ($eq <= 3.00) return 'Fair';
    return 'Failed';
}
/* same column order and numbering as list.php */
function termColumns(array $acts, string $term): array {
    $cols = [];
    foreach (['quiz', 'activity', 'group', 'exam'] as $cat) {
        $n = 0;
        foreach ($acts as $a) {
            $isG = !empty($a['is_group']);
            $match = $cat === 'group' ? ($a['category'] === 'activity' && $isG)
                                      : ($a['category'] === $cat && !($cat === 'activity' && $isG));
            if ($a['term'] === $term && $match) {
                $n++;
                $cols[] = ['id' => (int) $a['id'], 'category' => $cat, 'number' => $n, 'max' => (float) $a['max_score']];
            }
        }
    }
    return $cols;
}

/* ---------- student ---------- */
$profile = run($conn, 'SELECT * FROM student_profiles WHERE user_id = ?', 'i', [$userId])[0] ?? [];
$name = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
if ($name === '') $name = 'Student';
$parts = preg_split('/\s+/', $name);
$initials = strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1));

/* ---------- the subject: must be one this student is enrolled in ---------- */
$subjectId = (int) ($_GET['subject_id'] ?? 0);
$row = $subjectId ? (run($conn, 'SELECT s.code, s.title, e.grade, e.attendance
                                   FROM enrollments e JOIN subjects s ON s.id = e.subject_id
                                  WHERE e.user_id = ? AND e.subject_id = ?', 'ii', [$userId, $subjectId])[0] ?? null) : null;
if (!$row) { header('Location: student.php'); exit; }

/* released = the coordinator approved the class and a grade was saved */
$approved = (bool) run($conn, 'SELECT 1 FROM submissions WHERE subject_id = ? AND status = "approved" LIMIT 1', 'i', [$subjectId]);
$released = $approved && $row['grade'] !== null;

$terms = ['midterm' => [], 'finals' => []];
$tally = ['activity' => [0, 0], 'quiz' => [0, 0], 'exam' => [0, 0]];   // [recorded, total]
if ($released) {
    $acts = run($conn, 'SELECT id, term, category, max_score, is_group FROM activities WHERE subject_id = ? ORDER BY id', 'i', [$subjectId]);
    $sc = [];
    foreach (run($conn, 'SELECT s.activity_id, s.score FROM activity_scores s JOIN activities a ON a.id = s.activity_id
                          WHERE a.subject_id = ? AND s.user_id = ?', 'ii', [$subjectId, $userId]) as $r)
        $sc[(int) $r['activity_id']] = (float) $r['score'];

    $groupTitle = ['activity' => 'Activities', 'group' => 'Group Activities', 'quiz' => 'Quizzes', 'exam' => 'Exams'];
    $itemName   = ['activity' => 'Activity', 'group' => 'Group Activity', 'quiz' => 'Quiz', 'exam' => 'Exam'];
    foreach (array_keys($terms) as $t) {
        if ($row['attendance'] !== null && $row['attendance'] !== '')
            $terms[$t]['Attendance'][] = ['name' => 'Attendance', 'no' => '', 'score' => (float) $row['attendance'], 'max' => 100.0];
        foreach (termColumns($acts, $t) as $c) {
            $has = isset($sc[$c['id']]);
            $terms[$t][$groupTitle[$c['category']]][] = ['name' => $itemName[$c['category']] . ' ' . $c['number'], 'no' => $c['number'],
                'score' => $has ? $sc[$c['id']] : null, 'max' => $c['max']];
            $k = $c['category'] === 'group' ? 'activity' : $c['category'];
            $tally[$k][1]++;
            if ($has) $tally[$k][0]++;
        }
    }
}
function cardNote(array $t): string {
    if ($t[1] === 0) return 'None added yet';
    return $t[0] === $t[1] ? 'Completed' : ($t[1] - $t[0]) . ' not yet graded';
}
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
          <style>.gr-pending{padding:34px;text-align:center;color:#6b7f76}@media print{.sidebar,.header-wrapper,.gr-back-btn,.gr-download-btn,.gr-tabs{display:none}}</style>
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
                <a href="student.php">
                <i class="fas fa-book-open fa-outline"></i> 
                <span> My Subject</span>
                </a>
             </li>
             <li>
                <a href="fgrades.php">
                <i class="fas fa-file-alt fa-outline"></i>  
                <span>Grades</span>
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
        <!--main-content-->
         <div class="main-content">
          <!--header-->
             <div class="header-wrapper">
          <div class="header-left">
              <img src="images/cvsulogo.png" alt="logo" class="logo"> 
          </div>
          <div class="header-center">
             <p> CvSU E-Grade </p>
          </div>
          <div class="header-right">
            <div class="profile"><i class="far fa-user profile-icon"></i>
               <div class="profile-text">
                  <h1><?= h($name) ?></h1>
                   <p>STUDENT PROFILE</p>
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
    <?php if ($released): ?>
    <div class="card-container">
    <div class="card-Consultation">
        <div class="header"><span class="title dark-green">Activity</span><i class="fas fa-user dark-green"></i></div>
        <div class="val"><span class="value"><?= $tally['activity'][0] ?>/<?= $tally['activity'][1] ?></span><p><?= h(cardNote($tally['activity'])) ?></p></div>
    </div>
    <div class="card-Consultation">
        <div class="header"><span class="title blue">Quizzes</span><i class="fas fa-user blue"></i></div>
        <div class="val"><span class="value"><?= $tally['quiz'][0] ?>/<?= $tally['quiz'][1] ?></span><p><?= h(cardNote($tally['quiz'])) ?></p></div>
    </div>
    <div class="card-Consultation">
        <div class="header"><span class="title orange">Exams</span><i class="fas fa-user orange"></i></div>
        <div class="val"><span class="value"><?= $tally['exam'][0] ?>/<?= $tally['exam'][1] ?></span><p><?= h(cardNote($tally['exam'])) ?></p></div>
    </div>
    <div class="card-Consultation">
        <div class="header"><span class="title magenta">Attendance</span><i class="fas fa-user magenta"></i></div>
        <div class="val"><span class="value"><?= $row['attendance'] !== null && $row['attendance'] !== '' ? h(pct($row['attendance'])) . '%' : '--' ?></span><p>Class attendance</p></div>
    </div>
  </div>
  <?php endif; ?>
  <div class="gr-page">
  <div class="gr-card">

    <!-- Header -->
    <div class="gr-header">
      <div>
        <h1 class="gr-title">Grade Report Breakdown</h1>
        <p class="gr-subtitle"><?= h($row['code'] . ' – ' . $row['title']) ?></p>
      </div>
     <a href="student.php"><button class="gr-back-btn" aria-label="Back" >←</button></a>
    </div>

  <?php if (!$released): ?>
    <div class="gr-pending">Your grades for this subject have not been released yet. They appear here once the coordinator approves them.</div>
  </div>
  </div>
  <?php else: ?>
    <!-- Tabs -->
    <div class="gr-tabs">
      <button class="gr-tab gr-tab--active" data-tab="midterm">MIDTERM</button>
      <button class="gr-tab" data-tab="finals">FINALS</button>
    </div>

    <!-- Table -->
    <div class="gr-table-wrap">
  <table class="gr-table">
    <thead>
      <tr>
        <th class="gr-th gr-th--left">Activity</th>
        <th class="gr-th">No.</th>
        <th class="gr-th">Score</th>
        <th class="gr-th">Total Points</th>
        <th class="gr-th">Percentage</th>
      </tr>
    </thead>
    <?php foreach ($terms as $t => $groups): ?>
    <tbody data-term="<?= $t ?>" <?= $t === 'midterm' ? '' : 'style="display:none"' ?>>
      <tr class="gr-termhead" style="display:none"><td class="gr-cat-td" colspan="5"><b><?= strtoupper($t === 'finals' ? 'Finals' : 'Midterm') ?></b></td></tr>
      <?php if (!$groups): ?>
        <tr class="gr-row"><td class="gr-td" colspan="5" style="text-align:center">No items recorded for this term.</td></tr>
      <?php endif; ?>
      <?php foreach ($groups as $title => $items): ?>
        <tr class="gr-cat"><td class="gr-cat-td" colspan="5"><?= h($title) ?></td></tr>
        <?php foreach ($items as $it): $p = $it['score'] === null ? null : $it['score'] / $it['max'] * 100; ?>
        <tr class="gr-row">
          <td class="gr-td gr-td--name"><?= h($it['name']) ?></td>
          <td class="gr-td gr-td--no"><?= h($it['no']) ?></td>
          <td class="gr-td"><span class="gr-score"><?= $it['score'] === null ? '—' : h(num($it['score'])) ?></span></td>
          <td class="gr-td gr-total"><?= h(num($it['max'])) ?></td>
          <td class="gr-td gr-percent<?= $p !== null && $p >= 100 ? ' gr-percent--full' : '' ?>"><?= $p === null ? '—' : h(pct($p)) . '%' ?></td>
        </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </tbody>
    <?php endforeach; ?>
  </table>
</div>

    <!-- Footer -->
    <div class="gr-footer">
      <div class="gr-overall">
        <span class="gr-overall-label">Overall Grade</span>
        <span class="gr-grade-pill"><?= number_format((float) $row['grade'], 2) ?></span>
        <span class="gr-badge"><?= h(rating((float) $row['grade'])) ?></span>
      </div>
      <button class="gr-download-btn" type="button" id="btnDownload">↓ Download</button>
    </div>

  </div>
</div>
  <?php endif; ?>

  </div>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
  <script>
  document.querySelectorAll('.gr-tab').forEach(function (tab) {
    tab.addEventListener('click', function () {
      document.querySelectorAll('.gr-tab').forEach(function (t) { t.classList.toggle('gr-tab--active', t === tab); });
      document.querySelectorAll('.gr-table tbody[data-term]').forEach(function (b) { b.style.display = b.dataset.term === tab.dataset.tab ? '' : 'none'; });
    });
  });

  /* Download: saves the whole report (Midterm and Finals) as a PDF file */
  var dl = document.getElementById('btnDownload');
  if (dl) dl.addEventListener('click', function () {
    if (typeof html2pdf === 'undefined') { alert('The PDF tool could not load. Check your internet connection and try again.'); return; }
    var card = document.querySelector('.gr-card');
    var hide = card.querySelectorAll('.gr-tabs, .gr-download-btn, .gr-back-btn');
    var bodies = card.querySelectorAll('tbody[data-term]'), heads = card.querySelectorAll('.gr-termhead');
    hide.forEach(function (e) { e.style.display = 'none'; });
    bodies.forEach(function (b) { b.style.display = ''; });
    heads.forEach(function (r) { r.style.display = ''; });
    function restore() {
      var active = document.querySelector('.gr-tab--active').dataset.tab;
      hide.forEach(function (e) { e.style.display = ''; });
      heads.forEach(function (r) { r.style.display = 'none'; });
      bodies.forEach(function (b) { b.style.display = b.dataset.term === active ? '' : 'none'; });
    }
    html2pdf().set({
      margin: 10,
      filename: 'Grades_<?= h(preg_replace('/\s+/', '_', $row['code'])) ?>.pdf',
      html2canvas: { scale: 2 },
      jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
    }).from(card).save().then(restore, restore);
  });
  </script>
         </body>
    </html>
