<?php
session_start();
require_once 'db.php';
require_once 'submission_schema.php';

if (!isset($_SESSION["user_id"]) || !in_array($_SESSION["user_role"] ?? "", ["coordinator", "administrator"], true)) {
    header("Location: login.php");
    exit;
}
$userId = (int) $_SESSION['user_id'];

const PASSING = 75;
const WEIGHTS = ['attendance' => 0.10, 'quiz' => 0.20, 'activity' => 0.30, 'exam' => 0.40];
const CATEGORY_ORDER = ['quiz', 'activity', 'exam'];
const CAT_LABEL = ['quiz' => 'Quiz', 'activity' => 'Activity', 'group' => 'Group Activity', 'exam' => 'Exam'];
const GRADE_SCALE = [97 => 1.00, 95 => 1.25, 92 => 1.50, 89 => 1.75, 85 => 2.00,
                     82 => 2.25, 77 => 2.50, 75 => 2.75, 70 => 3.00];

function run(mysqli $c, string $sql, string $types = '', array $p = []): array {
    $st = $c->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$p);
    $st->execute();
    $res = $st->get_result();
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/* same grading rules as list.php */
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
                $cols[] = ['id' => (int) $a['id'], 'category' => $cat, 'wcat' => $cat === 'group' ? 'activity' : $cat,
                           'number' => $n, 'max' => (float) $a['max_score']];
            }
        }
    }
    return $cols;
}
function termGrade(array $cols, array $sc, $attendance): ?float {
    $parts = [];
    foreach (CATEGORY_ORDER as $cat) {
        $tot = 0; $n = 0;
        foreach ($cols as $c) {
            if ($c['wcat'] !== $cat || !isset($sc[$c['id']])) continue;
            $tot += $sc[$c['id']] / $c['max'] * 100; $n++;
        }
        if ($n) $parts[] = [$tot / $n, WEIGHTS[$cat]];
    }
    if ($attendance !== null && $attendance !== '') $parts[] = [(float) $attendance, WEIGHTS['attendance']];
    if (!$parts) return null;
    $w = 0; $s = 0;
    foreach ($parts as $p) { $s += $p[0] * $p[1]; $w += $p[1]; }
    return $s / $w;
}
function gradeEq(?float $pct): ?float {
    if ($pct === null) return null;
    foreach (GRADE_SCALE as $min => $eq) if ($pct >= $min) return $eq;
    return 5.00;
}
function rating(?float $eq): string {
    if ($eq === null) return 'Pending';
    if ($eq <= 1.25) return 'Outstanding';
    if ($eq <= 1.75) return 'Very Satisfactory';
    if ($eq <= 2.50) return 'Satisfactory';
    if ($eq <= 3.00) return 'Fair';
    return 'Failed';
}

/* final grade equivalent of every enrolled student (same rules as list.php); null = grade not complete yet */
function finalGrades(mysqli $conn, int $subjectId): array {
    $acts = run($conn, 'SELECT id, term, category, max_score, is_group FROM activities WHERE subject_id = ? ORDER BY id', 'i', [$subjectId]);
    $mid = termColumns($acts, 'midterm');
    $fin = termColumns($acts, 'finals');
    $scores = [];
    foreach (run($conn, 'SELECT s.activity_id, s.user_id, s.score FROM activity_scores s JOIN activities a ON a.id = s.activity_id WHERE a.subject_id = ?', 'i', [$subjectId]) as $r)
        $scores[(int) $r['user_id']][(int) $r['activity_id']] = (float) $r['score'];
    $out = [];
    foreach (run($conn, 'SELECT user_id, attendance FROM enrollments WHERE subject_id = ?', 'i', [$subjectId]) as $s) {
        $sc = $scores[(int) $s['user_id']] ?? [];
        $m = termGrade($mid, $sc, $s['attendance']);
        $f = termGrade($fin, $sc, $s['attendance']);
        $out[(int) $s['user_id']] = ($m !== null && $f !== null) ? gradeEq(($m + $f) / 2) : null;
    }
    return $out;
}

$conn->query('CREATE TABLE IF NOT EXISTS submission_reviews (
    submission_id INT NOT NULL,
    user_id INT NOT NULL,
    status VARCHAR(10) NOT NULL,                       -- reviewed | returned
    reviewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (submission_id, user_id)
) ENGINE=InnoDB');

/* ---------- the submission being reviewed ---------- */
$subId = (int) ($_GET['submission_id'] ?? $_POST['submission_id'] ?? 0);
$sub = $subId ? (run($conn, 'SELECT sb.*, s.code, s.title, s.semester, s.section,
                                    TRIM(CONCAT(COALESCE(ep.first_name, ""), " ", COALESCE(ep.last_name, ""))) AS instructor,
                                    ep.department AS instructor_dept
                               FROM submissions sb
                               JOIN subjects s ON s.id = sb.subject_id
                               LEFT JOIN employee_profiles ep ON ep.user_id = sb.instructor_id
                              WHERE sb.id = ?', 'i', [$subId])[0] ?? null) : null;
if (!$sub) { header('Location: coordinator.php'); exit; }
/* a coordinator may only open submissions from instructors of the same department (administrators may open any) */
if (($_SESSION['user_role'] ?? '') !== 'administrator') {
    $myDept = trim(run($conn, 'SELECT department FROM employee_profiles WHERE user_id = ?', 'i', [$userId])[0]['department'] ?? '');
    if ($myDept === '' || strcasecmp(trim((string) $sub['instructor_dept']), $myDept) !== 0) { header('Location: coordinator.php'); exit; }
}
$subjectId = (int) $sub['subject_id'];
$open = $sub['status'] === 'pending';
$isLate = ($sub['type'] ?? 'full') === 'late';      // a late submission covers only the students listed for it
$lateIds = $isLate ? array_map('intval', array_column(run($conn, 'SELECT user_id FROM submission_students WHERE submission_id = ?', 'i', [$subId]), 'user_id')) : [];

$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(16));

/* ---------- actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) { http_response_code(400); exit('Bad request'); }
    $action = $_POST['action'] ?? '';
    $msg = '';
    $approvedNow = $sub['status'] === 'approved';   // an approved submission can still approve students who were left out
    if (!$open && !$approvedNow) { $msg = 'This submission was returned, so it is locked.'; }

    elseif ($action === 'review_student') {
        $uid = (int) ($_POST['user_id'] ?? 0);
        $dec = $_POST['decision'] ?? '';
        $in = run($conn, 'SELECT 1 FROM enrollments WHERE user_id = ? AND subject_id = ?', 'ii', [$uid, $subjectId]);
        $already = run($conn, 'SELECT 1 FROM submission_reviews WHERE submission_id = ? AND user_id = ?', 'ii', [$subId, $uid]);
        if ($approvedNow && ($already || $dec !== 'reviewed')) {
            $msg = 'This submission is already approved. Only students who are still waiting can be approved now.';
        } elseif ($in && in_array($dec, ['reviewed', 'returned'], true)) {
            run($conn, 'INSERT INTO submission_reviews (submission_id, user_id, status) VALUES (?,?,?)
                        ON DUPLICATE KEY UPDATE status = VALUES(status), reviewed_at = NOW()', 'iis', [$subId, $uid, $dec]);
            if ($approvedNow) {   // approved late: release this student's grade right away
                $eq = finalGrades($conn, $subjectId)[$uid] ?? null;
                if ($eq !== null) run($conn, 'UPDATE enrollments SET grade = ? WHERE user_id = ? AND subject_id = ?', 'dii', [$eq, $uid, $subjectId]);
                else $msg = 'Approved, but this student does not have a complete midterm and finals grade yet, so no grade was released.';
            }
        }

    } elseif ($action === 'approve_all') {
        $bad = run($conn, 'SELECT COUNT(*) AS n FROM submission_reviews WHERE submission_id = ? AND status = "returned"', 'i', [$subId])[0]['n'] ?? 0;
        if ($bad > 0) { $msg = $bad . ' student(s) are marked Returned. Change them to Reviewed, or return the whole submission to the instructor.'; }
        else {
            // students not reviewed yet: everyone for a pending submission, only the left-out ones for an approved one
            $todo = array_map('intval', array_column(run($conn, 'SELECT e.user_id FROM enrollments e WHERE e.subject_id = ?
                         AND (? = 0 OR e.user_id IN (SELECT user_id FROM submission_students WHERE submission_id = ?))
                         AND e.user_id NOT IN (SELECT user_id FROM submission_reviews WHERE submission_id = ?)', 'iiii', [$subjectId, $isLate ? 1 : 0, $subId, $subId]), 'user_id'));
            $conn->begin_transaction();
            run($conn, 'INSERT IGNORE INTO submission_reviews (submission_id, user_id, status)
                        SELECT ?, user_id, "reviewed" FROM enrollments WHERE subject_id = ?
                           AND (? = 0 OR user_id IN (SELECT user_id FROM submission_students WHERE submission_id = ?))', 'iiii', [$subId, $subjectId, $isLate ? 1 : 0, $subId]);
            run($conn, 'UPDATE submissions SET status = "approved", reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND status = "pending"', 'ii', [$userId, $subId]);
            // release: copy each student's final grade to enrollments.grade, which student.php already shows
            $missing = 0;
            foreach (finalGrades($conn, $subjectId) as $uid => $eq) {
                if (!in_array($uid, $todo, true)) continue;   // never touch a grade that was already approved
                if ($eq === null) { $missing++; continue; }
                run($conn, 'UPDATE enrollments SET grade = ? WHERE user_id = ? AND subject_id = ?', 'dii', [$eq, $uid, $subjectId]);
            }
            $conn->commit();
            if ($missing > 0) $msg = 'Approved. ' . $missing . ' student(s) do not have a complete midterm and finals grade yet, so no grade was released for them.';
        }

    } elseif ($action === 'return_submission' && !$open) {
        $msg = 'Only a submission that is still waiting can be returned.';

    } elseif ($action === 'return_submission') {
        $why = mb_substr(trim($_POST['remarks'] ?? ''), 0, 500);
        run($conn, 'UPDATE submissions SET status = "returned", remarks = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?', 'sii', [$why, $userId, $subId]);
    }
    if ($msg !== '') $_SESSION['flash'] = $msg;
    header('Location: approval.php?submission_id=' . $subId);
    exit;
}
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

/* ---------- coordinator name ---------- */
$me = run($conn, 'SELECT COALESCE(ep.first_name, sp.first_name) AS first_name, COALESCE(ep.last_name, sp.last_name) AS last_name
                    FROM users u LEFT JOIN employee_profiles ep ON ep.user_id = u.id LEFT JOIN student_profiles sp ON sp.user_id = u.id
                   WHERE u.id = ?', 'i', [$userId])[0] ?? [];
$name = trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? '')) ?: 'Coordinator';
$parts = preg_split('/\s+/', $name);
$initials = strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1));

/* ---------- students, scores, grades ---------- */
$acts = run($conn, 'SELECT id, term, category, max_score, is_group FROM activities WHERE subject_id = ? ORDER BY id', 'i', [$subjectId]);
$mid = termColumns($acts, 'midterm');
$fin = termColumns($acts, 'finals');
$scores = [];
foreach (run($conn, 'SELECT s.activity_id, s.user_id, s.score FROM activity_scores s JOIN activities a ON a.id = s.activity_id WHERE a.subject_id = ?', 'i', [$subjectId]) as $r)
    $scores[(int) $r['user_id']][(int) $r['activity_id']] = (float) $r['score'];
$review = [];
foreach (run($conn, 'SELECT user_id, status FROM submission_reviews WHERE submission_id = ?', 'i', [$subId]) as $r)
    $review[(int) $r['user_id']] = $r['status'];

$students = run($conn, 'SELECT u.id AS user_id, u.email, e.attendance, COALESCE(sp.student_id, CAST(u.id AS CHAR)) AS student_no, sp.first_name, sp.last_name
                          FROM enrollments e JOIN users u ON u.id = e.user_id LEFT JOIN student_profiles sp ON sp.user_id = u.id
                         WHERE e.subject_id = ? AND (? = 0 OR u.id IN (SELECT user_id FROM submission_students WHERE submission_id = ?))
                         ORDER BY sp.last_name, sp.first_name, u.id', 'iii', [$subjectId, $isLate ? 1 : 0, $subId]);

function breakdown(array $cols, array $sc, $att): array {
    $out = [];
    if ($att !== null && $att !== '') $out[] = ['type' => 'Attendance', 'no' => '', 'score' => (float) $att, 'max' => 100, 'pct' => round((float) $att, 1)];
    foreach ($cols as $c)
        if (isset($sc[$c['id']]))
            $out[] = ['type' => CAT_LABEL[$c['category']], 'no' => $c['number'], 'score' => $sc[$c['id']], 'max' => $c['max'], 'pct' => round($sc[$c['id']] / $c['max'] * 100, 1)];
    return $out;
}

$rows = []; $js = []; $eqs = [];
$cnt = ['pending' => 0, 'reviewed' => 0, 'returned' => 0];
foreach ($students as $s) {
    $uid = (int) $s['user_id'];
    $sc = $scores[$uid] ?? [];
    $m = termGrade($mid, $sc, $s['attendance']);
    $f = termGrade($fin, $sc, $s['attendance']);
    $overall = ($m !== null && $f !== null) ? ($m + $f) / 2 : null;
    $eq = gradeEq($overall);
    if ($eq !== null) $eqs[] = $eq;
    $st = $review[$uid] ?? 'pending';
    $cnt[$st]++;
    $nm = trim(($s['last_name'] ?? '') . ', ' . ($s['first_name'] ?? ''), ', ');
    $nm = $nm !== '' ? $nm : $s['email'];
    $rows[] = ['uid' => $uid, 'no' => $s['student_no'], 'name' => $nm, 'eq' => $eq, 'rating' => rating($eq), 'status' => $st];
    $js[$uid] = ['name' => $nm . ' (' . $s['student_no'] . ')', 'status' => $st,
                 'grade' => $eq === null ? '—' : number_format($eq, 2), 'remark' => rating($eq),
                 'midterm' => breakdown($mid, $sc, $s['attendance']), 'finals' => breakdown($fin, $sc, $s['attendance'])];
}
$total = count($rows);
$avg = $eqs ? number_format(array_sum($eqs) / count($eqs), 2) : '—';
$program = preg_match('/^[A-Za-z]+/', (string) ($sub['section'] ?? ''), $pm) ? $pm[0] : '—';
$sectionOnly = preg_replace('/^[A-Za-z]+[-\s]?/', '', (string) ($sub['section'] ?? '')) ?: ($sub['section'] ?? '—');
$canApproveMore = $open || ($sub['status'] === 'approved' && $cnt['pending'] > 0);
$disApprove = $canApproveMore ? '' : 'disabled title="Nothing left to approve"';
$disReturn  = $open ? '' : 'disabled title="This submission is already decided"';
?>
<!DOCTYPE html>
<html>
    <head>
      <title>ARGO</title>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1.0">
      <link rel="stylesheet" href="argo.css?v=3">
      <link rel="stylesheet" href="modal.css">
      <link rel="stylesheet" href="responsive.css">
      <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
      <style>.subsum-btn:disabled{opacity:.45;cursor:not-allowed}.decided{margin:10px 0 0;font-size:12px;font-weight:700}</style>
    </head>
    <body>
    <!--sidebar-->
    <div class="sidebar">
      <div class="brand">
        <div class="sidebar-logo"><img calss="logo" src="images/cvsulogo.png" alt="logo" class="logo"></div>
        <div class="sys-title-card">
          <div class="sys-title"> A.R.G.O </div>
          <div class="sys-description">Academic Record Grades Organizer</div>
        </div>
      </div>
      <div class="student_card"><div class="student_info"><div class="initial"><?= h($initials) ?></div><span><?= h($name) ?></span></div></div>
      <ul class="menu">
        <li><a href="coordinator.php"><i class="fas fa-book-open fa-outline"></i><span> Submission Queue</span></a></li>
        <li><a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>Log out</span></a></li>
      </ul>
    </div>

    <!--main-content-->
    <div class="main-content">
      <div class="header-wrapper">
        <div class="header-left"><img src="images/cvsulogo.png" alt="logo" class="logo"></div>
        <div class="header-center"><p> CvSU E-Grade </p></div>
        <div class="header-right">
          <div class="profile"><i class="far fa-user profile-icon"></i>
            <div class="profile-text"><h1><?= h($name) ?></h1><p>COORDINATOR</p></div>
            <div class="bell-wrap">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
              </svg>
              <span class="bell-dot"></span>
            </div>
          </div>
        </div>
      </div>

      <div class="info-card">
        <div class="info-item"><span class="info-label">SUBJECT:</span><span class="info-value"><?= h(strtoupper($sub['code'])) ?></span></div>
        <div class="info-item"><span class="info-label">INSTRUCTOR:</span><span class="info-value"><?= h(strtoupper($sub['instructor'] ?: 'Instructor')) ?></span></div>
        <div class="info-item"><span class="info-label">PROGRAM:</span><span class="info-value"><?= h($program) ?></span></div>
        <div class="info-item"><span class="info-label">SECTION:</span><span class="info-value"><?= h(strtoupper($sectionOnly)) ?></span></div>
        <div class="info-item"><span class="info-label">SEMESTER:</span><span class="info-value"><?= h(strtoupper($sub['semester'])) ?></span></div>
        <?php if ($isLate): ?><div class="info-item"><span class="info-label">TYPE:</span><span class="info-value">LATE SUBMISSION</span></div><?php endif; ?>
        <div class="info-item"><span class="info-label">DATE SUBMITTED:</span><span class="info-value"><?= h(strtoupper(date('F j, Y', strtotime($sub['submitted_at'])))) ?></span></div>
      </div>

      <aside class="subsum-panel">
        <div class="subsum-header"><i class="far fa-file-lines subsum-header-icon"></i><h2 class="subsum-title">Submission Summary</h2></div>
        <ul class="subsum-stats">
          <li class="subsum-stat"><span class="subsum-stat-label">Total Students</span><span class="subsum-stat-value"><?= $total ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Average Grade</span><span class="subsum-stat-value"><?= $avg ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Pending Reviews</span><span class="subsum-stat-value"><?= $cnt['pending'] ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Reviewed</span><span class="subsum-stat-value"><?= $cnt['reviewed'] ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Returned</span><span class="subsum-stat-value"><?= $cnt['returned'] ?></span></li>
        </ul>

        <div class="subsum-actions">
          <button type="button" id="btnApproveAll" class="subsum-btn subsum-btn-approve" <?= $disApprove ?>><i class="fas fa-check"></i> <?= $sub['status'] === 'approved' ? 'Approve Remaining' : 'Approve Grades' ?></button>
          <button type="button" id="btnReturnAll" class="subsum-btn subsum-btn-return" <?= $disReturn ?>><i class="far fa-clone"></i> Return to Instructor</button>
          <a href="coordinator.php" style="text-decoration: none;">
            <button type="button" class="subsum-btn subsum-btn-back">&larr; Back to Queue</button>
          </a>
          <?php if (!$open): ?>
            <p class="decided"><?= $sub['status'] === 'approved' ? ($cnt['pending'] > 0 ? 'Approved &middot; ' . $cnt['pending'] . ' student(s) still waiting' : 'Approved and locked') : 'Returned to instructor' ?><?= $sub['reviewed_at'] ? ' on ' . h(date('M j, Y', strtotime($sub['reviewed_at']))) : '' ?></p>
          <?php endif; ?>
        </div>

        <div class="subsum-note">
          <h3 class="subsum-note-title">Finalized Records</h3>
          <p class="subsum-note-text">Approved entries are locked and released to student portals automatically.</p>
        </div>
      </aside>

      <main class="revpage-main">
        <div class="gradetbl-wrap">
          <div class="table-toolbar">
            <div class="table-toolbar__left">
              <div class="search-bar" role="search">
                <svg class="search-bar__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                  <circle cx="11" cy="11" r="7"></circle><line x1="16.5" y1="16.5" x2="21" y2="21"></line>
                </svg>
                <input id="studentSearch" class="search-bar__input" type="text" placeholder="Search by student ID or name" aria-label="Search students" autocomplete="off">
                <button id="searchClear" class="search-bar__clear" type="button" aria-label="Clear search">&times;</button>
              </div>
              <span id="resultCount" class="result-count" aria-live="polite"></span>
            </div>
            <div class="table-toolbar__right">
              <select id="statusFilter" class="status-filter" aria-label="Filter by review status">
                <option value="all">All statuses</option>
                <option value="pending">Pending</option>
                <option value="reviewed">Reviewed</option>
                <option value="returned">Returned</option>
              </select>
            </div>
          </div>

          <div class="table-scroll">
            <table id="gradeTable">
              <thead>
                <tr><th>Student ID</th><th>Student Name</th><th>Final Grade</th><th>Instructor Remarks</th><th>Review Status</th><th class="col-action">Action</th></tr>
              </thead>
              <tbody>
              <?php foreach ($rows as $r): ?>
                <tr data-status="<?= h($r['status']) ?>">
                  <td><?= h($r['no']) ?></td><td><?= h($r['name']) ?></td>
                  <td><?= $r['eq'] === null ? '—' : number_format($r['eq'], 2) ?></td>
                  <td><?= h($r['rating']) ?></td>
                  <td><span class="status status-<?= h($r['status']) ?>"><?= ucfirst($r['status']) ?></span></td>
                  <td class="col-action"><button class="btn-review<?= $r['status'] === 'pending' ? '' : ' btn-review--secondary' ?>" type="button" data-uid="<?= $r['uid'] ?>"><?= $r['status'] === 'pending' ? 'Review' : 'View' ?></button></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div id="noResults" class="no-results">No students match your search.</div>
        </div>

        <div class="gm-overlay" id="gmOverlay">
          <div class="gm-modal" role="dialog" aria-modal="true" aria-labelledby="gmTitle">
            <div class="gm-header">
              <div>
                <h2 id="gmTitle">Grade Report Breakdown</h2>
                <div class="gm-course"><?= h($sub['code'] . ' – ' . $sub['title']) ?></div>
                <div class="gm-student" id="gmStudent"></div>
              </div>
              <button class="gm-close" id="gmClose" aria-label="Close">&times;</button>
            </div>
            <div class="gm-tabs">
              <button class="gm-tab gm-active" data-term="midterm">Midterm</button>
              <button class="gm-tab" data-term="finals">Finals</button>
            </div>
            <div class="gm-body">
              <table class="gm-table">
                <thead><tr><th>Activity</th><th>No.</th><th>Score</th><th>Total points</th><th>Percentage</th></tr></thead>
                <tbody id="gmBody"></tbody>
              </table>
            </div>
            <div class="gm-footer">
              <div class="gm-overall">
                <span class="gm-label">OVERALL GRADE</span>
                <span class="gm-grade" id="gmGrade"></span>
                <span class="gm-remark" id="gmRemark"></span>
              </div>
              <div class="gm-actions" id="gmActions">
                <button class="gm-return" id="gmReturn">RETURN</button>
                <button class="gm-approve" id="gmApprove">APPROVE</button>
              </div>
            </div>
          </div>
        </div>
      </main>
    </div>

    <!-- one hidden form carries every decision to the server -->
    <form method="post" action="approval.php?submission_id=<?= $subId ?>" id="decisionForm" style="display:none">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
      <input type="hidden" name="submission_id" value="<?= $subId ?>">
      <input type="hidden" name="action" id="fAction">
      <input type="hidden" name="user_id" id="fUser">
      <input type="hidden" name="decision" id="fDecision">
      <input type="hidden" name="remarks" id="fRemarks">
    </form>

<script>
(function () {
  var DATA = <?= json_encode($js, JSON_HEX_TAG | JSON_HEX_AMP) ?>, OPEN = <?= $open ? 'true' : 'false' ?>, SUB = <?= json_encode($sub['status']) ?>;
  var $ = function (id) { return document.getElementById(id); };
  var current = null, term = 'midterm';

  function send(action, extra) {
    $('fAction').value = action; $('fUser').value = (extra && extra.user) || '';
    $('fDecision').value = (extra && extra.decision) || ''; $('fRemarks').value = (extra && extra.remarks) || '';
    $('decisionForm').submit();
  }

  /* search + status filter */
  var rows = Array.prototype.slice.call(document.querySelectorAll('#gradeTable tbody tr'));
  function filter() {
    var q = $('studentSearch').value.trim().toLowerCase(), st = $('statusFilter').value, shown = 0;
    rows.forEach(function (tr) {
      var ok = (st === 'all' || tr.dataset.status === st) && (!q || tr.textContent.toLowerCase().indexOf(q) > -1);
      tr.style.display = ok ? '' : 'none'; if (ok) shown++;
    });
    $('resultCount').textContent = 'Showing ' + shown + ' of ' + rows.length + ' students';
    $('noResults').style.display = shown ? 'none' : 'block';
  }
  $('studentSearch').addEventListener('input', filter);
  $('statusFilter').addEventListener('change', filter);
  $('searchClear').addEventListener('click', function () { $('studentSearch').value = ''; filter(); });
  filter();

  /* grade report modal */
  function fmt(n) { return String(Math.round(n * 100) / 100); }
  function drawTerm() {
    var list = DATA[current][term], body = $('gmBody');
    body.innerHTML = '';
    if (!list.length) { body.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:18px">No scores recorded for this term yet.</td></tr>'; }
    list.forEach(function (r) {
      var tr = document.createElement('tr');
      [r.type, r.no, fmt(r.score), fmt(r.max), r.pct + '%'].forEach(function (v) {
        var td = document.createElement('td'); td.textContent = v; tr.appendChild(td);
      });
      body.appendChild(tr);
    });
    document.querySelectorAll('.gm-tab').forEach(function (t) { t.classList.toggle('gm-active', t.dataset.term === term); });
  }
  function openModal(uid) {
    current = uid; term = 'midterm';
    $('gmStudent').textContent = DATA[uid].name;
    $('gmGrade').textContent = DATA[uid].grade; $('gmRemark').textContent = DATA[uid].remark;
    var canAct = SUB === 'pending' || (SUB === 'approved' && DATA[uid].status === 'pending');
    $('gmActions').style.display = canAct ? '' : 'none';
    $('gmReturn').style.display = SUB === 'pending' ? '' : 'none';   // an approved submission can only approve the rest
    drawTerm(); $('gmOverlay').classList.add('gm-show'); $('gmOverlay').style.display = 'flex';
  }
  function closeModal() { $('gmOverlay').classList.remove('gm-show'); $('gmOverlay').style.display = 'none'; }
  document.querySelectorAll('.btn-review').forEach(function (b) { b.addEventListener('click', function () { openModal(b.dataset.uid); }); });
  document.querySelectorAll('.gm-tab').forEach(function (t) { t.addEventListener('click', function () { term = t.dataset.term; drawTerm(); }); });
  $('gmClose').addEventListener('click', closeModal);
  $('gmOverlay').addEventListener('click', function (e) { if (e.target === $('gmOverlay')) closeModal(); });
  $('gmApprove').addEventListener('click', function () { send('review_student', { user: current, decision: 'reviewed' }); });
  $('gmReturn').addEventListener('click', function () { send('review_student', { user: current, decision: 'returned' }); });

  /* whole-submission decisions */
  $('btnApproveAll').addEventListener('click', function () {
    if (confirm('Approve the grades of every student in this submission? They will be locked and released to the student portals.')) send('approve_all');
  });
  $('btnReturnAll').addEventListener('click', function () {
    var why = prompt('Why is this submission returned to the instructor? (optional)');
    if (why !== null) send('return_submission', { remarks: why });
  });
  <?php if ($flash !== ''): ?>alert(<?= json_encode($flash) ?>);<?php endif; ?>
})();
</script>
    </body>
</html>
