<?php
session_start();
require_once 'db.php';

if (!$conn->query("SHOW COLUMNS FROM activities LIKE 'is_group'")->num_rows)   // 0 = individual activity, 1 = group activity
    $conn->query('ALTER TABLE activities ADD COLUMN is_group TINYINT(1) NOT NULL DEFAULT 0');

$ENFORCE_ROLE = false;
const CATEGORY_ORDER = ['quiz', 'activity', 'exam'];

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
function num($v): string { return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.'); }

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

$subjectId = (int) ($_GET['subject_id'] ?? $_POST['subject_id'] ?? $_SESSION['subject_id'] ?? 0);
$subject = $subjectId ? (run($conn, 'SELECT * FROM subjects WHERE id = ?', 'i', [$subjectId])[0] ?? null) : null;
if (!$subject) { header('Location: index.php'); exit; }   
$_SESSION['subject_id'] = $subjectId;                
    
$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(16));

/* ---------- enrolled students (used to validate group members) ---------- */
$enrolled = [];
foreach (run($conn, 'SELECT user_id FROM enrollments WHERE subject_id = ?', 'i', [$subjectId]) as $r)
    $enrolled[(int) $r['user_id']] = true;

function addMembers(mysqli $c, int $gid, int $sid, array $ids, array $enrolled): void {
    foreach ($ids as $uid) {
        $uid = (int) $uid;
        if (!isset($enrolled[$uid])) continue;
        // unique (subject_id, user_id): a student already in another group is skipped
        run($c, 'INSERT IGNORE INTO group_members (group_id, user_id, subject_id) VALUES (?,?,?)', 'iii', [$gid, $uid, $sid]);
    }
}
function isGraded(mysqli $c, int $gid): bool {
    return (bool) run($c, 'SELECT 1 FROM group_scores WHERE group_id = ? LIMIT 1', 'i', [$gid]);
}
function ownGroup(mysqli $c, int $gid, int $sid): bool {
    return (bool) run($c, 'SELECT 1 FROM class_groups WHERE id = ? AND subject_id = ?', 'ii', [$gid, $sid]);
}

/* ---------- actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) { http_response_code(400); exit('Bad request'); }
    $action = $_POST['action'] ?? '';
    $gid = (int) ($_POST['group_id'] ?? 0);
    $msg = '';

    if ($action === 'create_group') {
        $name = trim($_POST['name'] ?? '');
        if ($name === '') { $msg = 'Enter a group name.'; }
        else {
            run($conn, 'INSERT INTO class_groups (subject_id, name) VALUES (?,?)', 'is', [$subjectId, mb_substr($name, 0, 80)]);
            addMembers($conn, (int) $conn->insert_id, $subjectId, $_POST['members'] ?? [], $enrolled);
        }

    } elseif ($action === 'set_members') {
        if (!ownGroup($conn, $gid, $subjectId)) $msg = 'Group not found.';
        elseif (isGraded($conn, $gid)) $msg = 'This group is already graded, so its members are locked.';
        else {
            run($conn, 'DELETE FROM group_members WHERE group_id = ?', 'i', [$gid]);
            addMembers($conn, $gid, $subjectId, $_POST['members'] ?? [], $enrolled);
        }

    } elseif ($action === 'add_group_activity') {
        $term = $_POST['term'] ?? '';
        $count = max(1, min(20, (int) ($_POST['count'] ?? 1)));
        $max = (float) ($_POST['max_score'] ?? 100);
        if (in_array($term, ['midterm', 'finals'], true) && $max > 0) {
            for ($i = 0; $i < $count; $i++)
                run($conn, "INSERT INTO activities (subject_id, term, category, max_score, is_group) VALUES (?,?, 'activity', ?, 1)", 'isd', [$subjectId, $term, $max]);
        } else { $msg = 'Invalid group activity details.'; }

    } elseif ($action === 'remove_group_activity') {
        $aid = (int) ($_POST['activity_id'] ?? 0);
        if (run($conn, 'SELECT 1 FROM activities WHERE id = ? AND subject_id = ? AND is_group = 1', 'ii', [$aid, $subjectId])) {
            run($conn, 'DELETE FROM group_scores WHERE activity_id = ?', 'i', [$aid]);
            run($conn, 'DELETE FROM activity_scores WHERE activity_id = ?', 'i', [$aid]);
            run($conn, 'DELETE FROM activities WHERE id = ? AND subject_id = ? AND is_group = 1', 'ii', [$aid, $subjectId]);
        }

    } elseif ($action === 'remove_group') {
        if (!ownGroup($conn, $gid, $subjectId)) $msg = 'Group not found.';
        else run($conn, 'DELETE FROM class_groups WHERE id = ?', 'i', [$gid]);   // members' scores stay in activity_scores

    } elseif ($action === 'grade_group') {
        $aid = (int) ($_POST['activity_id'] ?? 0);
        $val = trim((string) ($_POST['score'] ?? ''));
        $act = run($conn, "SELECT max_score FROM activities WHERE id = ? AND subject_id = ? AND is_group = 1", 'ii', [$aid, $subjectId])[0] ?? null;
        $mem = ownGroup($conn, $gid, $subjectId) ? run($conn, 'SELECT user_id FROM group_members WHERE group_id = ?', 'i', [$gid]) : [];
        if (!$act || !$mem)                                   $msg = 'Pick a group with members and an activity.';
        elseif (!is_numeric($val) || $val < 0 || $val > $act['max_score']) $msg = 'The score must be between 0 and ' . num($act['max_score']) . '.';
        elseif (run($conn, 'SELECT 1 FROM group_scores WHERE group_id = ? AND activity_id = ?', 'ii', [$gid, $aid])) $msg = 'This group already has a grade for that activity. It cannot be changed.';
        else {
            $conn->begin_transaction();
            run($conn, 'INSERT INTO group_scores (group_id, activity_id, score) VALUES (?,?,?)', 'iid', [$gid, $aid, (float) $val]);
            foreach ($mem as $m)   // one-time grade copied to every member -> shows up in list.php
                run($conn, 'INSERT IGNORE INTO activity_scores (activity_id, user_id, score) VALUES (?,?,?)', 'iid', [$aid, (int) $m['user_id'], (float) $val]);
            $conn->commit();
        }
    }
    if ($msg !== '') $_SESSION['flash'] = $msg;
    header('Location: groups.php?subject_id=' . $subjectId);
    exit;
}
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

/* ---------- load ---------- */
// Group activities only, numbered per term the same way list.php numbers them
$labels = []; $acts = [];
$n = [];
foreach (run($conn, 'SELECT id, term, max_score FROM activities WHERE subject_id = ? AND is_group = 1 ORDER BY id', 'i', [$subjectId]) as $a) {
    $n[$a['term']] = ($n[$a['term']] ?? 0) + 1;
    $labels[(int) $a['id']] = ($a['term'] === 'midterm' ? 'Midterms' : 'Finals') . ' Group Activity ' . $n[$a['term']];
    $acts[] = ['id' => (int) $a['id'], 'label' => $labels[(int) $a['id']], 'max' => (float) $a['max_score']];
}

function fullName(array $r): string {
    $n = trim(($r['last_name'] ?? '') . ', ' . ($r['first_name'] ?? ''), ', ');
    return $n !== '' ? $n : ($r['email'] ?? '');
}
$students = run($conn, 'SELECT u.id AS user_id, u.email, COALESCE(sp.student_id, CAST(u.id AS CHAR)) AS student_no, sp.first_name, sp.last_name
                          FROM enrollments e JOIN users u ON u.id = e.user_id
                          LEFT JOIN student_profiles sp ON sp.user_id = u.id
                         WHERE e.subject_id = ? ORDER BY sp.last_name, sp.first_name, u.id', 'i', [$subjectId]);
$groups = run($conn, 'SELECT id, name FROM class_groups WHERE subject_id = ? ORDER BY name, id', 'i', [$subjectId]);

$byGroup = []; $inGroup = [];
foreach (run($conn, 'SELECT gm.group_id, gm.user_id FROM group_members gm WHERE gm.subject_id = ?', 'i', [$subjectId]) as $r) {
    $byGroup[(int) $r['group_id']][] = (int) $r['user_id'];
    $inGroup[(int) $r['user_id']] = (int) $r['group_id'];
}
$gScores = [];
foreach (run($conn, 'SELECT gs.group_id, gs.activity_id, gs.score FROM group_scores gs JOIN class_groups g ON g.id = gs.group_id WHERE g.subject_id = ? ORDER BY gs.activity_id', 'i', [$subjectId]) as $r)
    $gScores[(int) $r['group_id']][(int) $r['activity_id']] = (float) $r['score'];
$maxOf = array_column($acts, 'max', 'id');

$stuById = [];
foreach ($students as $s) $stuById[(int) $s['user_id']] = $s;

$totalGroups = count($groups);
$grouped = count($inGroup);
$ungrouped = count($students) - $grouped;
$graded = count($gScores);

$js = [
  'students' => array_map(fn($s) => ['id' => (int) $s['user_id'], 'no' => $s['student_no'], 'name' => fullName($s), 'gid' => $inGroup[(int) $s['user_id']] ?? 0], $students),
  'groups'   => array_map(fn($g) => ['id' => (int) $g['id'], 'name' => $g['name'], 'count' => count($byGroup[(int) $g['id']] ?? []),
                  'locked' => isset($gScores[(int) $g['id']]), 'graded' => array_keys($gScores[(int) $g['id']] ?? [])], $groups),
  'acts'     => $acts,
];
?>
<!DOCTYPE html>
<html>
    <head>
        <title>ARGO</title>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <link rel="stylesheet" href="argo.css?v=3">
        <link rel="stylesheet" href="responsive.css?v=2">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
        <style>
          /* only the few rules the new page needs; everything else comes from argo.css */
          .grp-name{font-weight:700;vertical-align:top;text-align:left}
          .grp-name small{display:block;font-weight:400;color:#6b7a73}
          .grade-chip{display:inline-block;margin:2px 4px 2px 0;padding:2px 9px;border-radius:99px;background:#eaf4ee;color:#1c4d38;font-size:12px;white-space:nowrap}
          .grp-start td{border-top:2px solid #1c4d38}
          .pick-list{max-height:240px;overflow:auto;border:1px solid #dde5e1;border-radius:8px}
          .pick{display:flex;gap:10px;align-items:center;padding:8px 10px;border-bottom:1px solid #eef2f0;cursor:pointer}
          .pick:last-child{border:0}.pick.off{opacity:.5;cursor:not-allowed}.pick span{flex:1}.pick small{color:#6b7a73}
          .dlg-field select,.dlg-field input[type=text]{width:100%;padding:9px 10px;border:1px solid #dde5e1;border-radius:6px;font:inherit}
        </style>
    </head>
    <body>

    <!--sidebar-->
    <div class="sidebar">
      <div class="brand">
        <div class="sidebar-logo"><img src="images/cvsulogo.png" alt="logo" class="logo"></div>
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
        <li><a href="list.php"><i class="fas fa-book-open fa-outline"></i><span>Student List</span></a></li>
        <li><a href="groups.php?subject_id=<?= $subjectId ?>"><i class="fas fa-users"></i><span>Group Settings</span></a></li>
        <li><a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>Log out</span></a></li>
      </ul>
    </div>

    <div class="main-content">
      <!--header-->
      <div class="header-wrapper">
        <div class="header-left"><img src="images/cvsulogo.png" alt="logo" class="logo"></div>
        <div class="header-center">
           <p>Group Settings</p>
           <p class="text-2">Group Members &amp; Group Activity Grades</p>
        </div>
        <div class="header-right">
          <div class="profile"><i class="far fa-user profile-icon"></i>
            <div class="profile-text">
              <h1><?= h($instrName) ?></h1>
              <p>INSTRUCTOR</p>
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

      <div class="info-card">
        <div class="info-item"><span class="info-label">SUBJECT:</span><span class="info-value"><?= h($subject['code']) ?></span></div>
        <div class="info-item"><span class="info-label">INSTRUCTOR:</span><span class="info-value"><?= h(strtoupper($instrName)) ?></span></div>
        <div class="info-item"><span class="info-label">PROGRAM:</span><span class="info-value">BSCS</span></div>
        <div class="info-item"><span class="info-label">SECTION:</span><span class="info-value">2B</span></div>
        <div class="info-item"><span class="info-label">SEMESTER:</span><span class="info-value"><?= h(strtoupper($subject['semester'])) ?></span></div>
      </div>

      <!-- list of groups and their members -->
      <div class="table-container">
        <table>
          <thead>
            <tr>
              <th class="align-left">GROUP</th>
              <th class="align-left">STUDENT ID</th>
              <th class="align-left">STUDENT NAME</th>
              <th class="align-left">GROUP GRADE RECEIVED</th>
            </tr>
          </thead>
          <tbody>
          <?php if (!$groups): ?>
            <tr><td colspan="4" style="text-align:center;padding:24px">No groups yet. Use CREATE GROUP to set up the first one.</td></tr>
          <?php endif; ?>
          <?php foreach ($groups as $g):
                $gid = (int) $g['id']; $mem = $byGroup[$gid] ?? []; $rs = max(1, count($mem)); $gs = $gScores[$gid] ?? []; ?>
            <?php if (!$mem): ?>
              <tr class="grp-start">
                <td class="grp-name"><?= h($g['name']) ?><small>0 members</small></td>
                <td colspan="3" style="color:#6b7a73;font-style:italic">No members yet</td>
              </tr>
            <?php endif; ?>
            <?php foreach ($mem as $i => $uid): $s = $stuById[$uid] ?? null; if (!$s) continue; ?>
              <tr class="<?= $i === 0 ? 'grp-start' : '' ?>">
                <?php if ($i === 0): ?>
                  <td class="grp-name" rowspan="<?= $rs ?>"><?= h($g['name']) ?><small><?= count($mem) ?> member<?= count($mem) === 1 ? '' : 's' ?></small></td>
                <?php endif; ?>
                <td><?= h($s['student_no']) ?></td>
                <td><?= h(fullName($s)) ?></td>
                <?php if ($i === 0): ?>
                  <td rowspan="<?= $rs ?>" style="vertical-align:top">
                    <?php if (!$gs): ?><span style="color:#6b7a73">Not graded</span><?php endif; ?>
                    <?php foreach ($gs as $aid => $sc): ?>
                      <span class="grade-chip"><?= h($labels[$aid] ?? 'Activity') ?>: <b><?= num($sc) ?></b> / <?= num($maxOf[$aid] ?? 0) ?></span><br>
                    <?php endforeach; ?>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <aside class="subsum-panel">
        <div class="subsum-header">
          <i class="fas fa-users subsum-header-icon"></i>
          <h2 class="subsum-title">GROUP SUMMARY</h2>
        </div>
        <ul class="subsum-stats">
          <li class="subsum-stat"><span class="subsum-stat-label">Total Groups:</span><span class="subsum-stat-value"><?= $totalGroups ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Students in a Group:</span><span class="subsum-stat-value"><?= $grouped ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Students Without Group:</span><span class="subsum-stat-value"><?= $ungrouped ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Groups Graded:</span><span class="subsum-stat-value"><?= $graded ?></span></li>
        </ul>

        <div class="subsum-actions">
          <button type="button" id="btnCreate" class="subsum-btn subsum-btn-approve"><i class="fas fa-plus"></i> CREATE GROUP</button>
          <button type="button" id="btnMembers" class="subsum-btn subsum-btn-approve"><i class="fas fa-user-plus"></i> ASSIGN MEMBERS</button>
          <button type="button" id="btnAddAct" class="subsum-btn subsum-btn-approve"><i class="fas fa-plus-square"></i> ADD GROUP ACTIVITIES</button>
          <button type="button" id="btnGrade" class="subsum-btn subsum-btn-approve"><i class="fas fa-pen"></i> GRADE GROUP</button>
          <button type="button" id="btnRemove" class="subsum-btn subsum-btn-return"><i class="fas fa-trash"></i> REMOVE GROUP</button>
          <button type="button" id="btnRemoveAct" class="subsum-btn subsum-btn-return"><i class="fas fa-trash"></i> REMOVE GROUP ACTIVITIES</button>
          <a href="index.php" style="text-decoration: none;">
            <button type="button" class="subsum-btn subsum-btn-back">&larr; Back to Classes</button>
          </a>
        </div>

        <div class="subsum-note">
          <h3 class="subsum-note-title">One-time group grade</h3>
          <p class="subsum-note-text">A group grade is given once per activity. It is copied to every member and appears in the Student List automatically. Graded groups are locked.</p>
        </div>
      </aside>
    </div>

    <!-- create group -->
    <dialog id="createDialog" class="argo-dialog">
      <form method="post" action="groups.php?subject_id=<?= $subjectId ?>">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="create_group">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <div class="dlg-head">
          <div class="dlg-icon"><i class="fas fa-plus"></i></div>
          <div><h3>Create group</h3><p><?= h($subject['code']) ?> &middot; name the group and pick its members</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <div class="dlg-field"><label class="dlg-label" for="gName">Group name</label><input type="text" id="gName" name="name" maxlength="80" required></div>
          <div class="dlg-field"><span class="dlg-label">Members (students without a group)</span><div class="pick-list" id="createList"></div></div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-primary">Create</button></div>
      </form>
    </dialog>

    <!-- assign members -->
    <dialog id="membersDialog" class="argo-dialog">
      <form method="post" action="groups.php?subject_id=<?= $subjectId ?>">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="set_members">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <div class="dlg-head">
          <div class="dlg-icon"><i class="fas fa-user-plus"></i></div>
          <div><h3>Assign members</h3><p>Each student can belong to one group only</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <div class="dlg-field"><label class="dlg-label" for="mGroup">Group</label><select id="mGroup" name="group_id"></select></div>
          <div class="dlg-field"><span class="dlg-label">Members</span><div class="pick-list" id="membersList"></div></div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-primary">Save members</button></div>
      </form>
    </dialog>

    <!-- grade group -->
    <dialog id="gradeDialog" class="argo-dialog">
      <form method="post" action="groups.php?subject_id=<?= $subjectId ?>" onsubmit="return confirm('Give this grade to every member? Once saved it cannot be changed.')">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="grade_group">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <div class="dlg-head">
          <div class="dlg-icon"><i class="fas fa-pen"></i></div>
          <div><h3>Grade group</h3><p>One score for the whole group</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <div class="dlg-field"><label class="dlg-label" for="gGroup">Group</label><select id="gGroup" name="group_id"></select></div>
          <div class="dlg-field"><label class="dlg-label" for="gAct">Activity</label><select id="gAct" name="activity_id"></select></div>
          <div class="dlg-field"><label class="dlg-label" for="gScore" id="gScoreLbl">Score</label><input class="num" id="gScore" type="number" name="score" min="0" step="any" required></div>
          <div class="warn">The score is copied to all members of the group and cannot be changed afterwards.</div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-primary" id="gradeSave">Save grade</button></div>
      </form>
    </dialog>

    <!-- add group activities (separate from the individual activities in list.php) -->
    <dialog id="addActDialog" class="argo-dialog">
      <form method="post" action="groups.php?subject_id=<?= $subjectId ?>">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="add_group_activity">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <div class="dlg-head">
          <div class="dlg-icon"><i class="fas fa-plus-square"></i></div>
          <div><h3>Add group activities</h3><p><?= h($subject['code']) ?> &middot; graded per group, shown as GROUP ACT in the Student List</p></div>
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
          <div class="row2">
            <div class="dlg-field"><label class="dlg-label" for="gaCount">How many</label><input class="num" id="gaCount" type="number" name="count" min="1" max="20" value="1" required></div>
            <div class="dlg-field"><label class="dlg-label" for="gaMax">Total points each</label><input class="num" id="gaMax" type="number" name="max_score" min="1" step="any" value="100" required></div>
          </div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-primary">Add</button></div>
      </form>
    </dialog>

    <!-- remove group activity -->
    <dialog id="removeActDialog" class="argo-dialog">
      <form method="post" action="groups.php?subject_id=<?= $subjectId ?>" onsubmit="return confirm('Remove this group activity and every group grade and student score given for it?')">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="remove_group_activity">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <div class="dlg-head" style="background:linear-gradient(135deg,#7a1f16,#c0392b)">
          <div class="dlg-icon"><i class="fas fa-trash"></i></div>
          <div><h3>Remove group activity</h3><p>Pick the item to delete</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <div id="removeActList"></div>
          <div class="warn">Group grades and the scores copied to students for this item are deleted with it.</div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-danger">Remove</button></div>
      </form>
    </dialog>

    <!-- remove group -->
    <dialog id="removeDialog" class="argo-dialog">
      <form method="post" action="groups.php?subject_id=<?= $subjectId ?>" onsubmit="return confirm('Remove this group? Scores already given to its members stay in the Student List.')">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="remove_group">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <div class="dlg-head" style="background:linear-gradient(135deg,#7a1f16,#c0392b)">
          <div class="dlg-icon"><i class="fas fa-trash"></i></div>
          <div><h3>Remove group</h3><p>Grades already given to students are kept</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <div class="dlg-field"><label class="dlg-label" for="rGroup">Group</label><select id="rGroup" name="group_id"></select></div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-danger">Remove</button></div>
      </form>
    </dialog>

<script>
(function () {
  var D = <?= json_encode($js, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
  function groupById(id) { return D.groups.filter(function (g) { return g.id == id; })[0]; }
  function fillSelect(sel, list, label) {
    sel.innerHTML = list.map(function (x) { return '<option value="' + x.id + '">' + esc(label(x)) + '</option>'; }).join('');
  }
  function pickList(el, gid) {   // students without a group, plus the ones already in gid
    el.innerHTML = D.students.map(function (s) {
      var other = s.gid && s.gid != gid, on = s.gid && s.gid == gid;
      var tag = other ? 'In ' + esc(groupById(s.gid).name) : esc(s.no);
      return '<label class="pick' + (other ? ' off' : '') + '"><input type="checkbox" name="members[]" value="' + s.id + '"' +
             (on ? ' checked' : '') + (other ? ' disabled' : '') + '><span>' + esc(s.name) + '</span><small>' + tag + '</small></label>';
    }).join('') || '<div class="pick">No students have joined this class yet.</div>';
  }
  function need(list, msg) { if (!list.length) { alert(msg); return false; } return true; }

  $('btnCreate').onclick = function () { pickList($('createList'), 0); $('createDialog').showModal(); };

  $('btnMembers').onclick = function () {
    var open = D.groups.filter(function (g) { return !g.locked; });
    if (!need(open, 'There are no groups to edit. Graded groups are locked.')) return;
    fillSelect($('mGroup'), open, function (g) { return g.name; });
    pickList($('membersList'), open[0].id);
    $('membersDialog').showModal();
  };
  $('mGroup').onchange = function () { pickList($('membersList'), this.value); };

  function actOptions() {
    var g = groupById($('gGroup').value) || { graded: [] };
    var free = D.acts.filter(function (a) { return g.graded.indexOf(a.id) < 0; });
    fillSelect($('gAct'), free, function (a) { return a.label + ' (' + a.max + ' pts)'; });
    $('gradeSave').disabled = !free.length;
    $('gScore').disabled = !free.length;
    var a = free[0]; $('gScore').max = a ? a.max : ''; $('gScoreLbl').textContent = a ? 'Score (out of ' + a.max + ')' : 'No activity left to grade';
  }
  $('btnGrade').onclick = function () {
    var ok = D.groups.filter(function (g) { return g.count > 0; });
    if (!need(D.acts, 'Add a group activity first (ADD GROUP ACTIVITIES).')) return;
    if (!need(ok, 'Add members to a group before grading it.')) return;
    fillSelect($('gGroup'), ok, function (g) { return g.name + ' (' + g.count + ' members)'; });
    actOptions(); $('gradeDialog').showModal();
  };
  $('gGroup').onchange = actOptions;
  $('gAct').onchange = function () {
    var a = D.acts.filter(function (x) { return x.id == $('gAct').value; })[0];
    if (a) { $('gScore').max = a.max; $('gScoreLbl').textContent = 'Score (out of ' + a.max + ')'; }
  };

  $('btnAddAct').onclick = function () { $('addActDialog').showModal(); };
  $('btnRemoveAct').onclick = function () {
    if (!need(D.acts, 'There are no group activities to remove.')) return;
    $('removeActList').innerHTML = D.acts.map(function (a, i) {
      return '<label class="item"><input type="radio" name="activity_id" value="' + a.id + '"' + (i ? '' : ' checked') + '><span>' + esc(a.label) + '</span><small>' + a.max + ' pts</small></label>';
    }).join('');
    $('removeActDialog').showModal();
  };

  $('btnRemove').onclick = function () {
    if (!need(D.groups, 'There are no groups to remove.')) return;
    fillSelect($('rGroup'), D.groups, function (g) { return g.name + (g.locked ? ' (graded)' : ''); });
    $('removeDialog').showModal();
  };

  document.querySelectorAll('[data-close]').forEach(function (b) { b.onclick = function () { b.closest('dialog').close(); }; });
  document.querySelectorAll('dialog').forEach(function (d) { d.addEventListener('click', function (e) { if (e.target === d) d.close(); }); });
  if (location.search.indexOf('open=add_activity') > -1) $('btnAddAct').click();   // arrives from the Student List button
  <?php if ($flash !== ''): ?>alert(<?= json_encode($flash) ?>);<?php endif; ?>
})();
</script>
    </body>
</html>
