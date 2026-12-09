<?php
session_start();
require_once 'db.php';          // your existing mysqli connection ($conn)

require_once 'grading.php';   // weights, cases, grade formula, database upgrade
require_once 'term.php';      // archived classes are read-only

/* ---------- settings ---------- */
$ENFORCE_ROLE = false;           // only users with role 'instructor' may open this page

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$userId = (int) $_SESSION['user_id'];

function run(mysqli $c, string $sql, string $types = '', array $p = []): array {
    $st = $c->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$p);
    $st->execute();
    $res = $st->get_result();
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$me = run($conn, 'SELECT u.role, COALESCE(ep.first_name, sp.first_name) AS first_name,
                         COALESCE(ep.last_name, sp.last_name) AS last_name
                    FROM users u
                    LEFT JOIN employee_profiles ep ON ep.user_id = u.id
                    LEFT JOIN student_profiles sp ON sp.user_id = u.id
                   WHERE u.id = ?', 'i', [$userId])[0] ?? null;
if (!$me || ($ENFORCE_ROLE && !in_array($me['role'], ['instructor', 'administrator'], true))) { http_response_code(403); exit('Instructors only.'); }
$instrName = trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? '')) ?: 'Instructor';
$parts = preg_split('/\s+/', $instrName);
$initials = strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1));

/* ---------- which subject ---------- */
$subjectId = (int) ($_GET['subject_id'] ?? $_POST['subject_id'] ?? $_SESSION['subject_id'] ?? 0);
$subject = $subjectId ? (run($conn, 'SELECT * FROM subjects WHERE id = ?', 'i', [$subjectId])[0] ?? null) : null;
if (!$subject) { header('Location: index.php'); exit; }   
$_SESSION['subject_id'] = $subjectId;
$case = subjectCase($subject);
$lab = hasLab($case);
$readOnly = isArchivedRow($subject);      // class of an earlier semester: view only
$backUrl  = $readOnly ? 'archive_instructor.php' : 'index.php';                    

$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(16));

/* ---------- actions (add / remove activities, save scores) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) { http_response_code(400); exit('Bad request'); }
    $action = $_POST['action'] ?? '';
    $msg = '';
    if ($readOnly) { $_SESSION['flash'] = 'This class is archived and read-only.'; header('Location: list.php?subject_id=' . $subjectId); exit; }

    if ($action === 'add_activity') {
        $term = $_POST['term'] ?? '';
        $cat  = $_POST['category'] ?? '';
        $count = max(1, min(20, (int) ($_POST['count'] ?? 1)));
        $max  = (float) ($_POST['max_score'] ?? 100);
        $comp = (($_POST['component'] ?? 'lec') === 'lab' && $lab) ? 'lab' : 'lec';   // only activities can be lecture or lab
        if ($cat === 'practical_exam') $comp = 'lab';
        elseif ($cat !== 'activity') $comp = 'lec';
        $ok = in_array($term, ['midterm', 'finals'], true) && in_array($cat, ADDABLE, true) && $max > 0
              && !($cat === 'practical_exam' && !$lab)          // practical exam needs a laboratory
              && !($cat === 'midterm_exam' && $term !== 'midterm')
              && !($cat === 'final_exam' && $term !== 'finals');
        if ($ok) {
            for ($i = 0; $i < $count; $i++) {
                run($conn, 'INSERT INTO activities (subject_id, term, category, max_score, component) VALUES (?,?,?,?,?)',
                    'issds', [$subjectId, $term, $cat, $max, $comp]);
            }
        } else { $msg = 'Invalid activity details (a midterm exam belongs to Midterms, a final exam to Finals, a practical exam needs a lab).'; }

    } elseif ($action === 'remove_activity') {
        run($conn, 'DELETE FROM activities WHERE id = ? AND subject_id = ? AND is_group = 0', 'ii', [(int) ($_POST['activity_id'] ?? 0), $subjectId]);

    } elseif ($action === 'submit_class') {
        $busy = run($conn, 'SELECT 1 FROM submissions WHERE subject_id = ? AND status IN ("pending","approved")', 'i', [$subjectId]);
        if ($busy) $msg = 'This class was already submitted.';
        else run($conn, 'INSERT INTO submissions (subject_id, instructor_id) VALUES (?, ?)', 'ii', [$subjectId, $userId]);

    } elseif ($action === 'save') {
        $maxById = [];
        foreach (run($conn, 'SELECT id, max_score FROM activities WHERE subject_id = ? AND is_group = 0', 'i', [$subjectId]) as $a)
            $maxById[(int) $a['id']] = (float) $a['max_score'];
        $enrolled = [];
        foreach (run($conn, 'SELECT user_id FROM enrollments WHERE subject_id = ?', 'i', [$subjectId]) as $r)
            $enrolled[(int) $r['user_id']] = true;

        foreach (($_POST['score'] ?? []) as $aid => $byUser) {
            if (!isset($maxById[(int) $aid]) || !is_array($byUser)) continue;
            foreach ($byUser as $uid => $val) {
                if (!isset($enrolled[(int) $uid])) continue;
                $val = trim((string) $val);
                if ($val === '') continue;
                if (is_numeric($val) && $val >= 0 && $val <= $maxById[(int) $aid]) {
                    // INSERT IGNORE: a score that was already received is never overwritten
                    run($conn, 'INSERT IGNORE INTO activity_scores (activity_id, user_id, score) VALUES (?,?,?)',
                        'iid', [(int) $aid, (int) $uid, (float) $val]);
                } else { $msg = 'A score was ignored: it must be between 0 and the activity total.'; }
            }
        }
        foreach (['att' => 'attendance', 'part' => 'participation'] as $field => $column) {
            foreach (($_POST[$field] ?? []) as $uid => $val) {
                if (!isset($enrolled[(int) $uid])) continue;
                $val = trim((string) $val);
                if ($val === '') $v = null;
                elseif (is_numeric($val) && $val >= 0 && $val <= 100) $v = (float) $val;
                else { $msg = ucfirst($column) . ' must be between 0 and 100.'; continue; }
                run($conn, 'UPDATE enrollments SET ' . $column . ' = ? WHERE user_id = ? AND subject_id = ?', 'dii', [$v, (int) $uid, $subjectId]);
            }
        }
    }
    if ($msg !== '') $_SESSION['flash'] = $msg;
    header('Location: list.php?subject_id=' . $subjectId);
    exit;
}
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

/* ---------- load the table data ---------- */
$activities = run($conn, 'SELECT id, term, category, max_score, is_group, component FROM activities WHERE subject_id = ? ORDER BY id', 'i', [$subjectId]);

// Everyone who joined this subject (enrollments row) shows here automatically.
$students = run($conn, 'SELECT u.id AS user_id, u.email, e.attendance, e.participation,
                               COALESCE(sp.student_id, CAST(u.id AS CHAR)) AS student_no,
                               sp.first_name, sp.last_name
                          FROM enrollments e
                          JOIN users u ON u.id = e.user_id
                          LEFT JOIN student_profiles sp ON sp.user_id = u.id
                         WHERE e.subject_id = ?
                         ORDER BY sp.last_name, sp.first_name, u.id', 'i', [$subjectId]);

$scores = [];
foreach (run($conn, 'SELECT s.activity_id, s.user_id, s.score FROM activity_scores s
                       JOIN activities a ON a.id = s.activity_id WHERE a.subject_id = ?', 'i', [$subjectId]) as $r)
    $scores[(int) $r['user_id']][(int) $r['activity_id']] = (float) $r['score'];

/* ---------- grading (rules live in grading.php) ---------- */
function fmtEq(?float $pct): string {
    $eq = gradeEq($pct);
    return $eq === null ? '' : number_format($eq, 2);
}
function fmt(?float $v): string { return $v === null ? '' : number_format($v, 2); }

function scoreCells(array $cols, array $sc, int $uid): void {
    foreach ($cols as $c) {
        if (isset($sc[$c['id']])) {
            // score already received: shown as plain text, no input, cannot be changed
            echo '<td>' . rtrim(rtrim(number_format($sc[$c['id']], 2, '.', ''), '0'), '.') . '</td>';
        } elseif (!empty($c['group'])) {
            echo '<td></td>';   // group activity: filled automatically when the group is graded
        } else {
            echo '<td><input class="score-input" data-lock="1" form="gradeForm" type="number" min="0" max="' . $c['max'] . '" step="any"'
               . ' name="score[' . $c['id'] . '][' . $uid . ']" value="" title="Max ' . $c['max'] . '"></td>';
        }
    }
}

$mid = termColumns($activities, 'midterm');
$fin = termColumns($activities, 'finals');

$all = array_merge($mid, $fin);
$rows = []; $passed = 0; $failed = 0;
foreach ($students as $s) {
    $sc = $scores[(int) $s['user_id']] ?? [];
    $midG = gradePercent($case, $mid, $sc, $s['attendance'], $s['participation'], false);   // initial grade: midterm items only
    $overall = gradePercent($case, $all, $sc, $s['attendance'], $s['participation'], true);  // whole semester; null until the exams are in
    $incomplete = isIncomplete($all, $sc);          // an added activity has no score yet -> INC, final grade 5.00
    $finalEq    = $incomplete ? 5.00 : gradeEq($overall);
    $remark = 'Pending';
    if ($incomplete) $remark = 'INC';
    elseif ($overall !== null) $remark = $overall >= PASSING ? 'Passed' : 'Failed';
    if ($remark === 'Passed') $passed++;
    if ($remark === 'Failed') $failed++;
    $name = trim(($s['last_name'] ?? '') . ', ' . ($s['first_name'] ?? ''), ', ');
    $rows[] = ['s' => $s, 'name' => $name !== '' ? $name : $s['email'], 'sc' => $sc,
               'mid' => $midG, 'overall' => $overall, 'final_eq' => $finalEq, 'remark' => $remark];
}
$total = count($students);
$pct = $total ? round($passed / $total * 100) : 0;
$reviewed = $passed + $failed;
$counts = ['midterm' => [], 'finals' => []];          // how many of each "type|lec/lab" already exist, for the preview text
foreach ($activities as $a) {
    if (!empty($a['is_group'])) continue;
    $k = $a['category'] . '|' . effComp($a);
    $counts[$a['term']][$k] = ($counts[$a['term']][$k] ?? 0) + 1;
}
$scoreCount = [];
foreach ($scores as $byAct) { foreach ($byAct as $aid => $v) { $scoreCount[$aid] = ($scoreCount[$aid] ?? 0) + 1; } }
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
        <div class="sidebar-logo">
         <img src="images/cvsulogo.png" alt="logo" class="logo">
        </div>
         <div class="sys-title-card">
            <div class="sys-title"> A.R.G.O </div>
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
        <li><a href="list.php?subject_id=<?= $subjectId ?>"  class="active"><i class="fas fa-file-alt"></i><span>Student List</span></a></li>
        <li><a href="groups.php?subject_id=<?= $subjectId ?>" style="text-decoration: none;">
            <button type="button" class="subsum-btn subsum-btn-add"><i class="fas fa-users"></i>SET GROUP ACTIVITIES</button>
          </a></li>
        <li> <button type="button" id="btnAdd" class="subsum-btn subsum-btn-add"><i class="fas fa-plus"></i> ADD ACTIVITIES</button></li>
        <li><button type="button" id="btnRemove" class="subsum-btn subsum-btn-return"><i class="fas fa-trash"></i> REMOVE ACTIVITIES</button></li>
        <li><a href="groups.php?subject_id=<?= $subjectId ?>"><i class="fas fa-users"></i><span>Group Settings</span></a></li>
        <?php include 'settings_menu.php'; ?>
        <li><a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>Log out</span></a></li>
       
      </ul>
      </div>

    <div class="main-content">
      <!--header-->
      <div class="header-wrapper">
       <img src="images/cvsulogo.png" alt="logo" class="logo">
        <div class="header-center">
           <p>Student Grade Portal</p>
        </div>
        <div class="header-right">
          <div class="profile"><i class="far fa-user profile-icon"></i>
            <div class="profile-text">
              <h1><?= h($instrName) ?></h1>
              <p>INSTRUCTOR</p>
            </div>
          </div>
        </div>
      </div>

      <div class="info-card">
        <div class="info-item"><span class="info-label">SUBJECT:</span><span class="info-value"><?= h($subject['code']) ?></span></div>
        <div class="info-item"><span class="info-label">INSTRUCTOR:</span><span class="info-value"><?= h(strtoupper($instrName)) ?></span></div>
        <div class="info-item"><span class="info-label">PROGRAM:</span><span class="info-value">BSCS</span></div>
        <div class="info-item"><span class="info-label">SECTION:</span><span class="info-value">2B</span></div>
        <div class="info-item"><span class="info-label">GRADING:</span><span class="info-value"><?= h($lab ? CASES[$case][0] . '% LEC / ' . CASES[$case][1] . '% LAB' : '100% LEC') ?></span></div>
        <?php if ($readOnly): ?><div class="info-item"><span class="info-label">STATUS:</span><span class="info-value">ARCHIVED (READ-ONLY)</span></div><?php endif; ?>
        <div class="info-item"><span class="info-label">SEMESTER:</span><span class="info-value"><?= h(strtoupper($subject['semester'])) ?></span></div>
      </div>

      <!-- inputs in the table point to this form with form="gradeForm" -->
      <form id="gradeForm" method="post" action="list.php?subject_id=<?= $subjectId ?>">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
      </form>

      <div class="table-container">
        <table>
          <thead>
            <tr>
              <th rowspan="2" class="align-left">STUDENT ID</th>
              <th rowspan="2" class="align-left">STUDENT NAME</th>
              <th rowspan="2">ATTENDANCE</th>
              <th rowspan="2">PARTICIPATION</th>
              <th colspan="<?= count($mid) + 1 ?>" class="group-header">MIDTERMS</th>
              <th colspan="<?= count($fin) + 1 ?>" class="group-header">FINALS</th>
              <th rowspan="2" class="align-right">REMARKS</th>
            </tr>
            <tr>
              <?php foreach ($mid as $c): ?><th class="sub-header"><?= h(colHead($c, $lab)) ?></th><?php endforeach; ?>
              <th class="sub-header border-right">INITIAL<br>GRADE</th>
              <?php foreach ($fin as $c): ?><th class="sub-header"><?= h(colHead($c, $lab)) ?></th><?php endforeach; ?>
              <th class="sub-header">FINAL<br>GRADE</th>
            </tr>
          </thead>
          <tbody>
          <?php if (!$rows): ?>
            <tr><td colspan="<?= 7 + count($mid) + count($fin) ?>" style="text-align:center;padding:24px">No students have joined this class yet.</td></tr>
          <?php endif; ?>
          <?php foreach ($rows as $r): $s = $r['s']; $uid = (int) $s['user_id']; ?>
            <tr>
              <td><?= h($s['student_no']) ?></td>
              <td><?= h($r['name']) ?></td>
              <td><input class="score-input" form="gradeForm" type="number" min="0" max="100" step="any"
                         name="att[<?= $uid ?>]" value="<?= $s['attendance'] === null ? '' : (float) $s['attendance'] ?>"></td>
              <td><input class="score-input" form="gradeForm" type="number" min="0" max="100" step="any"
                         name="part[<?= $uid ?>]" value="<?= $s['participation'] === null ? '' : (float) $s['participation'] ?>"></td>
              <?php scoreCells($mid, $r['sc'], $uid); ?>
              <td><?= fmtEq($r['mid']) ?></td>
              <?php scoreCells($fin, $r['sc'], $uid); ?>
              <td><?= $r['final_eq'] === null ? '' : number_format($r['final_eq'], 2) ?></td>
              <td class="remark-<?= strtolower($r['remark']) ?>"><?= $r['remark'] ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <aside class="subsum-panel">
        <div class="subsum-header">
          <i class="far fa-file-lines subsum-header-icon"></i>
          <h2 class="subsum-title">STUDENT STATUS SUMMARY</h2>
        </div>
        <ul class="subsum-stats">
          <li class="subsum-stat"><span class="subsum-stat-label">Total Student:</span><span class="subsum-stat-value"><?= $total ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Total Student Passed:</span><span class="subsum-stat-value"><?= $passed ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Total Student Failed:</span><span class="subsum-stat-value"><?= $failed ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Reviewed</span><span class="subsum-stat-value"><?= $reviewed ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Student Percentage Passed:</span><span class="subsum-stat-value"><?= $pct ?>%</span></li>
        </ul>

        <div class="subsum-actions">
          <?php $subStatus = run($conn, 'SELECT status FROM submissions WHERE subject_id = ? ORDER BY id DESC LIMIT 1', 'i', [$subjectId])[0]['status'] ?? ''; ?>
          <form method="post" action="list.php?subject_id=<?= $subjectId ?>" onsubmit="return confirm('Submit this class to the coordinator for approval?')">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="submit_class">
            <button type="submit" class="subsum-btn subsum-btn-submit" <?= in_array($subStatus, ['pending', 'approved'], true) ? 'disabled' : '' ?>>
              <?= $subStatus === 'pending' ? 'Submitted (waiting for approval)' : ($subStatus === 'approved' ? 'Approved' : ($subStatus === 'returned' ? '&larr; Resubmit (returned)' : '&larr; Submit')) ?>
            </button>
          </form>
          <a href="<?= h($backUrl) ?>" style="text-decoration: none;">
            <button type="button" class="subsum-btn subsum-btn-back">&larr; <?= $readOnly ? 'Back to Archive' : 'Back to Classes' ?></button>
          </a>
        </div>

        <div class="subsum-note">
          <h3 class="subsum-note-title">Summited Records</h3>
          <p class="subsum-note-text">Summited entries are checked and wil approve by Coordinator before releasing to student portals automatically.</p>
        </div>
      </aside>
    </div>

    <!-- add activities -->
    <dialog id="addDialog" class="argo-dialog">
      <form method="post" action="list.php?subject_id=<?= $subjectId ?>" id="addForm">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="add_activity">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <div class="dlg-head">
          <div class="dlg-icon"><i class="fas fa-plus"></i></div>
          <div><h3>Add activities</h3><p><?= h($subject['code']) ?> &middot; new columns in the grade table</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <div class="dlg-field">
            <span class="dlg-label">Term</span>
            <div class="pills">
              <label class="pill"><input type="radio" name="term" value="midterm" checked><span>Midterms</span></label>
              <label class="pill"><input type="radio" name="term" value="finals"><span>Finals</span></label>
            </div>
          </div>
          <div class="dlg-field">
            <span class="dlg-label">Type</span>
            <div class="pills">
              <label class="pill"><input type="radio" name="category" value="quiz"><span>Quiz</span></label>
              <label class="pill"><input type="radio" name="category" value="long_exam"><span>Long Exam</span></label>
              <label class="pill"><input type="radio" name="category" value="activity" checked><span>Activity</span></label>
              <label class="pill"><input type="radio" name="category" value="midterm_exam"><span>Midterm Exam</span></label>
              <label class="pill"><input type="radio" name="category" value="final_exam"><span>Final Exam</span></label>
              <?php if ($lab): ?><label class="pill"><input type="radio" name="category" value="practical_exam"><span>Practical Exam</span></label><?php endif; ?>
            </div>
          </div>
          <?php if ($lab): ?>
          <div class="dlg-field" id="compField">
            <span class="dlg-label">Counts as</span>
            <div class="pills">
              <label class="pill"><input type="radio" name="component" value="lec" checked><span>Lecture</span></label>
              <label class="pill"><input type="radio" name="component" value="lab"><span>Laboratory</span></label>
            </div>
          </div>
          <?php endif; ?>
          <div class="row2">
            <div class="dlg-field">
              <label class="dlg-label" for="addCount">How many</label>
              <div class="stepper">
                <button type="button" data-step="-1" aria-label="Fewer">&minus;</button>
                <input class="num" id="addCount" type="number" name="count" min="1" max="20" value="1" required>
                <button type="button" data-step="1" aria-label="More">+</button>
              </div>
            </div>
            <div class="dlg-field">
              <label class="dlg-label" for="addMax">Total points each</label>
              <input class="num" id="addMax" type="number" name="max_score" min="1" step="any" value="100" required>
            </div>
          </div>
          <div class="preview" id="addPreview"></div>
        </div>
        <div class="dlg-foot">
          <button type="button" class="btn" data-close>Cancel</button>
          <button type="submit" class="btn btn-primary">Add</button>
        </div>
      </form>
    </dialog>

    <!-- remove activity -->
    <dialog id="removeDialog" class="argo-dialog">
      <form method="post" action="list.php?subject_id=<?= $subjectId ?>" onsubmit="return confirm('Remove this item and all scores entered for it?')">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="remove_activity">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <div class="dlg-head" style="background:linear-gradient(135deg,#7a1f16,#c0392b)">
          <div class="dlg-icon"><i class="fas fa-trash"></i></div>
          <div><h3>Remove activity</h3><p>Pick the item to delete</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <?php $first = true; foreach (['midterm' => 'Midterms', 'finals' => 'Finals'] as $t => $tl):
                  $cols = array_values(array_filter(termColumns($activities, $t), fn($c) => empty($c['group']))); if (!$cols) continue; ?>
            <p class="group-title"><?= $tl ?></p>
            <?php foreach ($cols as $c): $n = $scoreCount[$c['id']] ?? 0; ?>
              <label class="item">
                <input type="radio" name="activity_id" value="<?= $c['id'] ?>" <?= $first ? 'checked' : '' ?>>
                <span><?= h(colName($c, $lab)) ?></span>
                <small><?= $n ?> score<?= $n === 1 ? '' : 's' ?> &middot; <?= rtrim(rtrim(number_format($c['max'], 2, '.', ''), '0'), '.') ?> pts</small>
              </label>
            <?php $first = false; endforeach; ?>
          <?php endforeach; ?>
          <div class="warn">Scores already entered for the item are deleted with it. Items after it are renumbered automatically.</div>
        </div>
        <div class="dlg-foot">
          <button type="button" class="btn" data-close>Cancel</button>
          <button type="submit" class="btn btn-danger">Remove</button>
        </div>
      </form>
    </dialog>
<script src="settings.js"></script>
<script src="script.js?v=2"></script>
<script>
(function () {
  var add = document.getElementById('addDialog'), rm = document.getElementById('removeDialog');
  var counts = <?= json_encode($counts) ?>;
  var HAS_LAB = <?= $lab ? 'true' : 'false' ?>;
  var labels = { quiz: 'Quiz', long_exam: 'Long Exam', activity: 'Activity', midterm_exam: 'Midterm Exam', final_exam: 'Final Exam', practical_exam: 'Practical Exam' };
  var termNames = { midterm: 'Midterms', finals: 'Finals' };
  var f = document.getElementById('addForm'), cnt = document.getElementById('addCount');
  var compField = document.getElementById('compField');

  function currentComp(cat) {
    if (cat === 'practical_exam') return 'lab';
    if (cat !== 'activity') return 'lec';
    return (HAS_LAB && f.component && f.component.value === 'lab') ? 'lab' : 'lec';
  }
  function setEnabled(value, on) {
    var i = f.querySelector('input[name="category"][value="' + value + '"]');
    if (!i) return;
    i.disabled = !on;
    i.closest('label').style.opacity = on ? '' : '.35';
    i.closest('label').style.pointerEvents = on ? '' : 'none';
    if (!on && i.checked) f.querySelector('input[name="category"][value="activity"]').checked = true;
  }
  function preview() {
    setEnabled('midterm_exam', f.term.value === 'midterm');      // midterm exam only in Midterms, final exam only in Finals
    setEnabled('final_exam', f.term.value === 'finals');
    var n = Math.max(1, Math.min(20, parseInt(cnt.value, 10) || 1));
    var term = f.term.value, cat = f.category.value, comp = currentComp(cat);
    if (compField) compField.style.display = cat === 'activity' ? '' : 'none';
    var start = (counts[term] && counts[term][cat + '|' + comp]) || 0;
    var pre = (HAS_LAB && cat === 'activity') ? (comp === 'lab' ? 'Lab ' : 'Lec ') : '';
    var names = [];
    for (var i = 1; i <= n; i++) names.push(pre + labels[cat] + ' ' + (start + i));
    var txt = n > 3 ? names[0] + ', ' + names[1] + ' … ' + names[n - 1] : names.join(', ');
    document.getElementById('addPreview').textContent = 'Will add to ' + termNames[term] + ': ' + txt;
  }
  f.addEventListener('change', preview);
  cnt.addEventListener('input', preview);
  f.querySelectorAll('[data-step]').forEach(function (b) {
    b.onclick = function () {
      cnt.value = Math.max(1, Math.min(20, (parseInt(cnt.value, 10) || 1) + parseInt(b.getAttribute('data-step'), 10)));
      preview();
    };
  });
  preview();

  document.getElementById('btnAdd').onclick = function () { add.showModal(); };
  document.getElementById('btnRemove').onclick = function () {
    if (!rm.querySelector('input[name="activity_id"]')) { alert('There are no activities to remove.'); return; }
    rm.showModal();
  };
  document.querySelectorAll('[data-close]').forEach(function (b) { b.onclick = function () { b.closest('dialog').close(); }; });
  [add, rm].forEach(function (d) { d.addEventListener('click', function (e) { if (e.target === d) d.close(); }); });

  // saving: any edited score/attendance cell submits the whole table
  document.querySelectorAll('.score-input').forEach(function (i) {
    i.addEventListener('change', function () {
      if (i.hasAttribute('data-lock') && i.value !== '' &&
          !confirm('Save this score? Once saved it cannot be changed.')) { i.value = ''; return; }
      document.getElementById('gradeForm').submit();
    });
  });
  <?php if ($flash !== ''): ?>alert(<?= json_encode($flash) ?>);<?php endif; ?>
})();
</script>
    <?php if ($readOnly): ?>
    <style>
      /* hide the whole menu rows (not just the buttons) so Log out moves up next to Student List */
      .sidebar .menu li:has(#btnAdd), .sidebar .menu li:has(#btnRemove), .sidebar .menu li:has(a[href^="groups.php"]) { display: none !important; }
      .subsum-btn-submit { display: none !important; }
    </style>
    <script>document.querySelectorAll('.score-input').forEach(function (i) { i.disabled = true; });</script>
    <?php endif; ?>
    </body>
</html>
