<?php
session_start();
require_once 'db.php';
require_once 'term.php';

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
function rating(float $eq): string {          // same wording as grades.php
    if ($eq <= 1.25) return 'Outstanding';
    if ($eq <= 1.75) return 'Very Satisfactory';
    if ($eq <= 2.50) return 'Satisfactory';
    if ($eq <= 3.00) return 'Fair';
    return 'Failed';
}

/* ---------- student ---------- */
$profile = run($conn, 'SELECT * FROM student_profiles WHERE user_id = ?', 'i', [$userId])[0] ?? [];
$name = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
if ($name === '') $name = 'Student';
$parts = preg_split('/\s+/', $name);
$initials = strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1));

/* ---------- every enrolled subject that belongs to an earlier semester ---------- */
$rows = run($conn, 'SELECT s.id, s.code, s.title, s.units, s.semester, s.school_year, e.grade,
                           EXISTS(SELECT 1 FROM submissions sb WHERE sb.subject_id = s.id AND sb.status = "approved") AS approved
                      FROM enrollments e
                      JOIN subjects s ON s.id = e.subject_id
                     WHERE e.user_id = ? AND ' . archivedCond('s') . '
                     ORDER BY s.code', 'i', [$userId]);

$groups = [];   // one block per semester + school year
foreach ($rows as $r) {
    $sy = trim($r['school_year']); $sem = trim($r['semester']);
    $key = $sy . '|' . $sem;
    if (!isset($groups[$key])) $groups[$key] = ['sy' => $sy, 'sem' => $sem, 'subjects' => [], 'w' => 0.0, 'u' => 0];
    $r['released'] = $r['approved'] && $r['grade'] !== null;      // same rule as grades.php
    if ($r['released']) { $groups[$key]['w'] += (float) $r['grade'] * (int) $r['units']; $groups[$key]['u'] += (int) $r['units']; }
    $groups[$key]['subjects'][] = $r;
}
uasort($groups, function ($a, $b) {           // newest semester first
    $c = strcmp($b['sy'], $a['sy']);
    return $c !== 0 ? $c : ((SEMESTER_RANK[$b['sem']] ?? 0) <=> (SEMESTER_RANK[$a['sem']] ?? 0));
});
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
        <span><?= h($name) ?></span>
      </div>
    </div>
    <ul class="menu">
      <li><a href="student.php"><i class="fas fa-book-open"></i><span> My Subject</span></a></li>
      <li><a href="fgrades.php"><i class="fas fa-file-alt"></i><span>Final Grades</span></a></li>
      <li><a href="archive.php" class="active"><i class="fas fa-archive"></i><span>Archive</span></a></li>
      <?php include 'settings_menu.php'; ?>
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
            <h1><?= h($name) ?></h1>
            <p>STUDENT PROFILE</p>
          </div>
        </div>
      </div>
    </div>

    <div class="arc-page">
      <div class="arc-card">
        <h1 class="arc-title">Archive</h1>
        <p class="arc-sub">Your grades from previous semesters. Current semester: <?= h(termLabel(CURRENT_SEMESTER, CURRENT_SCHOOL_YEAR)) ?>.</p>

        <?php if (!$groups): ?>
          <div class="arc-empty">No archived semesters yet. Your classes move here automatically once a new semester starts.</div>
        <?php else: $first = true; foreach ($groups as $g):
            $gwa = $g['u'] > 0 ? $g['w'] / $g['u'] : null; ?>
          <details class="arc-term"<?= $first ? ' open' : '' ?>>
            <summary>
              <span><i class="fas fa-chevron-right"></i><?= h(termLabel($g['sem'], $g['sy'])) ?></span>
              <span class="arc-gwa"><?= $gwa === null ? 'Semester GWA: not available yet'
                    : 'Semester GWA <b>' . number_format($gwa, 2) . '</b> &middot; ' . h(rating($gwa)) ?></span>
            </summary>
            <div class="arc-scroll">
              <table class="arc-table">
                <thead>
                  <tr><th>Subject</th><th>Units</th><th>Final grade</th><th>Remarks</th><th></th></tr>
                </thead>
                <tbody>
                <?php foreach ($g['subjects'] as $s): ?>
                  <tr>
                    <td><?= h($s['title']) ?> <span class="arc-code">&middot; <?= h($s['code']) ?></span></td>
                    <td><?= (int) $s['units'] ?></td>
                    <?php if ($s['released']): ?>
                      <td><b><?= number_format((float) $s['grade'], 2) ?></b></td>
                      <td><?= h(rating((float) $s['grade'])) ?></td>
                      <td><a class="arc-btn" href="grades.php?subject_id=<?= (int) $s['id'] ?>&amp;from=archive">View breakdown</a></td>
                    <?php else: ?>
                      <td class="arc-muted">&mdash;</td>
                      <td class="arc-muted">Not released</td>
                      <td></td>
                    <?php endif; ?>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </details>
        <?php $first = false; endforeach; endif; ?>
      </div>
    </div>
  </div>
  <script src="script.js?v=2"></script>
  <script src="settings.js"></script>
</body>
</html>
