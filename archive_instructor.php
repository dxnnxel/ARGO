<?php
session_start();
require_once 'db.php';
require_once 'grading.php';
require_once 'term.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['user_role'] ?? '', ['instructor', 'administrator'], true)) {
    header('Location: login.php');
    exit;
}
$userId  = (int) $_SESSION['user_id'];
$isAdmin = ($_SESSION['user_role'] ?? '') === 'administrator';

function run(mysqli $c, string $sql, string $types = '', array $p = []): array {
    $st = $c->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$p);
    $st->execute();
    $res = $st->get_result();
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function classLabel(array $c): string { return $c['code'] . (($c['section'] ?? '') !== '' ? '_' . $c['section'] : ''); }

/* ---------- logged-in instructor ---------- */
$me = run($conn, 'SELECT COALESCE(ep.first_name, sp.first_name) AS first_name, COALESCE(ep.last_name, sp.last_name) AS last_name
                    FROM users u
                    LEFT JOIN employee_profiles ep ON ep.user_id = u.id
                    LEFT JOIN student_profiles sp ON sp.user_id = u.id
                   WHERE u.id = ?', 'i', [$userId])[0] ?? [];
$instrName = trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? '')) ?: 'Instructor';
$parts = preg_split('/\s+/', $instrName);
$initials = strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1));

/* ---------- archived classes of this instructor (administrators see all) ---------- */
$sql = 'SELECT s.id, s.code, s.title, s.section, s.semester, s.school_year, s.grading_case,
               (SELECT COUNT(*) FROM enrollments e WHERE e.subject_id = s.id) AS students
          FROM subjects s
         WHERE ' . archivedCond('s') . ($isAdmin ? '' : ' AND s.instructor_id = ?') . '
         ORDER BY s.school_year DESC, s.code, s.section, s.id';
$classes = $isAdmin ? run($conn, $sql) : run($conn, $sql, 'i', [$userId]);

/* ---------- passed / failed / INC per class (same rules as list.php) ---------- */
$stats = [];
if ($classes) {
    $in = implode(',', array_map('intval', array_column($classes, 'id')));   // integers only
    $acts = []; $enr = []; $scs = [];
    foreach (run($conn, "SELECT id, subject_id, term, category, max_score, is_group, component FROM activities WHERE subject_id IN ($in) ORDER BY id") as $a)
        $acts[(int) $a['subject_id']][] = $a;
    foreach (run($conn, "SELECT subject_id, user_id, attendance, participation FROM enrollments WHERE subject_id IN ($in)") as $r)
        $enr[(int) $r['subject_id']][] = $r;
    foreach (run($conn, "SELECT a.subject_id, s.user_id, s.activity_id, s.score
                           FROM activity_scores s JOIN activities a ON a.id = s.activity_id
                          WHERE a.subject_id IN ($in)") as $r)
        $scs[(int) $r['subject_id']][(int) $r['user_id']][(int) $r['activity_id']] = (float) $r['score'];

    foreach ($classes as $c) {
        $sid  = (int) $c['id'];
        $case = subjectCase($c);
        $a    = $acts[$sid] ?? [];
        $all  = array_merge(termColumns($a, 'midterm'), termColumns($a, 'finals'));
        $st   = ['passed' => 0, 'failed' => 0, 'inc' => 0, 'pending' => 0];
        foreach ($enr[$sid] ?? [] as $e) {
            $sc = $scs[$sid][(int) $e['user_id']] ?? [];
            if (!$all)                         { $st['pending']++; continue; }
            if (isIncomplete($all, $sc))       { $st['inc']++;     continue; }
            $overall = gradePercent($case, $all, $sc, $e['attendance'], $e['participation'], true);
            if ($overall === null)             $st['pending']++;
            elseif ($overall >= PASSING)       $st['passed']++;
            else                               $st['failed']++;
        }
        $stats[$sid] = $st;
    }
}

/* ---------- terms for the filter chips ---------- */
$termList = [];
foreach ($classes as $c) {
    $key = trim($c['school_year']) . '|' . trim($c['semester']);
    $termList[$key] = termLabel($c['semester'], $c['school_year']);
}
$total = count($classes);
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

</head>
<body>
  <!--sidebar-->
  <div class="sidebar">
    <div class="brand">
      <div class="sidebar-logo"><img src="images/cvsulogo.png" alt="logo" class="logo"></div>
      <div class="sys-title-card">
        <div class="sys-title">A.R.G.O</div>
        <div class="sys-description">Academic Record Grades Organizer</div>
      </div>
    </div>
    <div class="student_card">
      <div class="student_info">
        <div class="initial"><?= h($initials) ?></div>
        <span><?= h($instrName) ?></span>
      </div>
    </div>
    <ul class="menu">
      <li><a href="index.php"><i class="fas fa-book-open"></i><span>My Classes</span></a></li>
      <li><a href="archive_instructor.php" class="active"><i class="fas fa-archive"></i><span>Archive</span></a></li>
      <?php include 'settings_menu.php'; ?>
      <li><a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>Log out</span></a></li>
    </ul>
  </div>

  <!--main-content-->
  <div class="main-content">
    <div class="header-wrapper">
      <div class="header-left"><img src="images/cvsulogo.png" alt="logo" class="logo"></div>
      <div class="header-center"><p>Instructor Dashboard</p></div>
      <div class="header-right">
        <div class="profile"><i class="far fa-user profile-icon"></i>
          <div class="profile-text">
            <h1><?= h($instrName) ?></h1>
            <p>INSTRUCTOR</p>
          </div>
        </div>
      </div>
    </div>

    <div class="arc-page">
      <div class="arc-card">
        <div class="arc-head">
          <div>
            <h1 class="arc-title">Archived classes</h1>
            <p class="arc-sub">Read-only records from previous semesters. Current semester: <?= h(termLabel(CURRENT_SEMESTER, CURRENT_SCHOOL_YEAR)) ?>.</p>
          </div>
          <span class="arc-count">All <?= $total ?></span>
        </div>

        <?php if (!$classes): ?>
          <div class="arc-empty">No archived classes yet. Classes move here automatically once a new semester starts.</div>
        <?php else: ?>
          <div class="arc-chips">
            <button type="button" class="arc-chip on" data-term="all">All</button>
            <?php foreach ($termList as $key => $label): ?>
              <button type="button" class="arc-chip" data-term="<?= h($key) ?>"><?= h($label) ?></button>
            <?php endforeach; ?>
          </div>

          <?php foreach ($classes as $c):
              $st = $stats[(int) $c['id']];
              $key = trim($c['school_year']) . '|' . trim($c['semester']); ?>
            <div class="arc-class" data-term="<?= h($key) ?>">
              <div>
                <div class="arc-name"><?= h(classLabel($c)) ?><span class="arc-pill">Archived</span></div>
                <div class="arc-meta"><?= h($c['title']) ?> &middot; <?= h(termLabel($c['semester'], $c['school_year'])) ?></div>
                <div class="arc-nums">
                  <?= (int) $c['students'] ?> student<?= (int) $c['students'] === 1 ? '' : 's' ?>
                  &middot; <b><?= $st['passed'] ?> passed</b>
                  &middot; <span class="bad"><?= $st['failed'] ?> failed</span>
                  &middot; <?= $st['inc'] ?> INC<?= $st['pending'] > 0 ? ' &middot; ' . $st['pending'] . ' pending' : '' ?>
                </div>
              </div>
              <a class="arc-btn" href="list.php?subject_id=<?= (int) $c['id'] ?>">View records</a>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <script src="script.js?v=2"></script>
  <script src="settings.js"></script>
  <script>
    document.querySelectorAll('.arc-chip').forEach(function (chip) {
      chip.addEventListener('click', function () {
        document.querySelectorAll('.arc-chip').forEach(function (c) { c.classList.toggle('on', c === chip); });
        document.querySelectorAll('.arc-class').forEach(function (card) {
          card.style.display = (chip.dataset.term === 'all' || card.dataset.term === chip.dataset.term) ? '' : 'none';
        });
      });
    });
  </script>
</body>
</html>
