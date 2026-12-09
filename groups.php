<?php
session_start();
require_once 'db.php';
require_once 'grading.php';   // shared grading rules + database upgrade
require_once 'term.php';      // archived classes cannot be edited

if (!$conn->query("SHOW COLUMNS FROM activities LIKE 'is_group'")->num_rows)   // 0 = individual activity, 1 = group activity
    $conn->query('ALTER TABLE activities ADD COLUMN is_group TINYINT(1) NOT NULL DEFAULT 0');

$ENFORCE_ROLE = false;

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
/* a class of an earlier semester is archived: no group changes, show it read-only in the student list */
if (isArchivedRow($subject)) { header('Location: list.php?subject_id=' . $subjectId); exit; }
$_SESSION['subject_id'] = $subjectId;
$lab = hasLab(subjectCase($subject));   // lab subjects: a group activity counts as Lecture or Laboratory                

$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(16));

/* ---------- enrolled students (used to validate group members) ---------- */
$enrolled = [];
foreach (run($conn, 'SELECT user_id FROM enrollments WHERE subject_id = ?', 'i', [$subjectId]) as $r)
    $enrolled[(int) $r['user_id']] = true;

function addMembers(mysqli $c, int $gid, int $sid, int $setId, array $ids, array $enrolled): void {
    foreach ($ids as $uid) {
        $uid = (int) $uid;
        if (!isset($enrolled[$uid])) continue;
        // unique (set_id, user_id): a student already in another group of the same set is skipped
        run($c, 'INSERT IGNORE INTO group_members (group_id, user_id, subject_id, set_id) VALUES (?,?,?,?)', 'iiii', [$gid, $uid, $sid, $setId]);
    }
}
function isGraded(mysqli $c, int $gid): bool {
    return (bool) run($c, 'SELECT 1 FROM group_scores WHERE group_id = ? LIMIT 1', 'i', [$gid]);
}
function setOwn(mysqli $c, int $setId, int $sid): bool {
    return $setId > 0 && (bool) run($c, 'SELECT 1 FROM group_sets WHERE id = ? AND subject_id = ?', 'ii', [$setId, $sid]);
}

/* a class always has at least one group set; the newest one is the default */
$latest = (int) (run($conn, 'SELECT id FROM group_sets WHERE subject_id = ? ORDER BY id DESC LIMIT 1', 'i', [$subjectId])[0]['id'] ?? 0);
if (!$latest) {
    run($conn, "INSERT INTO group_sets (subject_id, name) VALUES (?, 'Set 1')", 'i', [$subjectId]);
    $latest = (int) $conn->insert_id;
}

/* ---------- actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) { http_response_code(400); exit('Bad request'); }
    $action = $_POST['action'] ?? '';
    $gid = (int) ($_POST['group_id'] ?? 0);
    $msg = '';
    $setId = (int) ($_POST['set_id'] ?? 0);                 // the set the page was showing
    if (!setOwn($conn, $setId, $subjectId)) $setId = $latest;
    $goSet = $setId;                                         // the set to show after the action
    $grp = $gid ? (run($conn, 'SELECT id, set_id FROM class_groups WHERE id = ? AND subject_id = ?', 'ii', [$gid, $subjectId])[0] ?? null) : null;

    if ($action === 'create_group') {
        $name = trim($_POST['name'] ?? '');
        if ($name === '') { $msg = 'Enter a group name.'; }
        else {
            run($conn, 'INSERT INTO class_groups (subject_id, name, set_id) VALUES (?,?,?)', 'isi', [$subjectId, mb_substr($name, 0, 80), $setId]);
            addMembers($conn, (int) $conn->insert_id, $subjectId, $setId, $_POST['members'] ?? [], $enrolled);
        }

    } elseif ($action === 'set_members') {
        if (!$grp) $msg = 'Group not found.';
        elseif (isGraded($conn, $gid)) $msg = 'This group is already graded, so its members are locked. Create a new group set to change the groups for the next activity.';
        else {
            run($conn, 'DELETE FROM group_members WHERE group_id = ?', 'i', [$gid]);
            addMembers($conn, $gid, $subjectId, (int) $grp['set_id'], $_POST['members'] ?? [], $enrolled);
        }

    } elseif ($action === 'add_group_activity') {
        $term = $_POST['term'] ?? '';
        $count = max(1, min(20, (int) ($_POST['count'] ?? 1)));
        $max = (float) ($_POST['max_score'] ?? 100);
        $comp = (($_POST['component'] ?? 'lec') === 'lab' && $lab) ? 'lab' : 'lec';
        if (in_array($term, ['midterm', 'finals'], true) && $max > 0) {
            for ($i = 0; $i < $count; $i++)
                run($conn, "INSERT INTO activities (subject_id, term, category, max_score, is_group, component, group_set_id) VALUES (?,?, 'activity', ?, 1, ?, ?)", 'isdsi', [$subjectId, $term, $max, $comp, $setId]);
        } else { $msg = 'Invalid group activity details.'; }

    } elseif ($action === 'remove_group_activity') {
        $aid = (int) ($_POST['activity_id'] ?? 0);
        if (run($conn, 'SELECT 1 FROM activities WHERE id = ? AND subject_id = ? AND is_group = 1', 'ii', [$aid, $subjectId])) {
            run($conn, 'DELETE FROM group_scores WHERE activity_id = ?', 'i', [$aid]);
            run($conn, 'DELETE FROM activity_scores WHERE activity_id = ?', 'i', [$aid]);
            run($conn, 'DELETE FROM activities WHERE id = ? AND subject_id = ? AND is_group = 1', 'ii', [$aid, $subjectId]);
        }

    } elseif ($action === 'remove_group') {
        if (!$grp) $msg = 'Group not found.';
        else {
            run($conn, 'DELETE FROM group_members WHERE group_id = ?', 'i', [$gid]);
            run($conn, 'DELETE FROM class_groups WHERE id = ?', 'i', [$gid]);   // members' scores stay in activity_scores
        }

    } elseif ($action === 'grade_group') {
        $aid = (int) ($_POST['activity_id'] ?? 0);
        $val = trim((string) ($_POST['score'] ?? ''));
        $act = run($conn, "SELECT max_score, group_set_id FROM activities WHERE id = ? AND subject_id = ? AND is_group = 1", 'ii', [$aid, $subjectId])[0] ?? null;
        $mem = $grp ? run($conn, 'SELECT user_id FROM group_members WHERE group_id = ?', 'i', [$gid]) : [];
        if (!$act || !$mem)                                   $msg = 'Pick a group with members and an activity.';
        elseif ((int) $act['group_set_id'] !== (int) $grp['set_id']) $msg = 'That activity belongs to a different group set.';
        elseif (!is_numeric($val) || $val < 0 || $val > $act['max_score']) $msg = 'The score must be between 0 and ' . num($act['max_score']) . '.';
        elseif (run($conn, 'SELECT 1 FROM group_scores WHERE group_id = ? AND activity_id = ?', 'ii', [$gid, $aid])) $msg = 'This group already has a grade for that activity. It cannot be changed.';
        else {
            $conn->begin_transaction();
            run($conn, 'INSERT INTO group_scores (group_id, activity_id, score) VALUES (?,?,?)', 'iid', [$gid, $aid, (float) $val]);
            foreach ($mem as $m)   // one-time grade copied to every member -> shows up in list.php
                run($conn, 'INSERT IGNORE INTO activity_scores (activity_id, user_id, score) VALUES (?,?,?)', 'iid', [$aid, (int) $m['user_id'], (float) $val]);
            $conn->commit();
        }

    } elseif ($action === 'create_set') {
        /* a new arrangement of groups. Pre-fill: copy the groups + members of an existing set, only the group names, or start empty */
        $name = trim($_POST['set_name'] ?? '');
        $mode = $_POST['copy_mode'] ?? 'members';
        $src  = (int) ($_POST['source_set'] ?? 0);
        if (!in_array($mode, ['members', 'names', 'empty'], true)) $mode = 'members';
        if ($mode !== 'empty' && !setOwn($conn, $src, $subjectId)) $mode = 'empty';
        if ($name === '') $name = 'Set ' . (count(run($conn, 'SELECT id FROM group_sets WHERE subject_id = ?', 'i', [$subjectId])) + 1);
        $conn->begin_transaction();
        run($conn, 'INSERT INTO group_sets (subject_id, name) VALUES (?,?)', 'is', [$subjectId, mb_substr($name, 0, 80)]);
        $new = (int) $conn->insert_id;
        if ($mode !== 'empty') {
            foreach (run($conn, 'SELECT id, name FROM class_groups WHERE set_id = ? AND subject_id = ? ORDER BY id', 'ii', [$src, $subjectId]) as $g) {
                run($conn, 'INSERT INTO class_groups (subject_id, name, set_id) VALUES (?,?,?)', 'isi', [$subjectId, $g['name'], $new]);
                $ng = (int) $conn->insert_id;
                if ($mode === 'members')   // only students who are still enrolled are carried over
                    run($conn, 'INSERT IGNORE INTO group_members (group_id, user_id, subject_id, set_id)
                                SELECT ?, gm.user_id, gm.subject_id, ? FROM group_members gm
                                  JOIN enrollments e ON e.user_id = gm.user_id AND e.subject_id = gm.subject_id
                                 WHERE gm.group_id = ?', 'iii', [$ng, $new, (int) $g['id']]);
            }
        }
        $conn->commit();
        $goSet = $new;

    } elseif ($action === 'remove_set') {
        $rid = (int) ($_POST['remove_set_id'] ?? 0);
        $howMany = count(run($conn, 'SELECT id FROM group_sets WHERE subject_id = ?', 'i', [$subjectId]));
        if (!setOwn($conn, $rid, $subjectId))                $msg = 'Group set not found.';
        elseif ($howMany < 2)                                $msg = 'A class needs at least one group set.';
        elseif (run($conn, 'SELECT 1 FROM activities WHERE group_set_id = ? AND is_group = 1 LIMIT 1', 'i', [$rid]))
                                                             $msg = 'A group activity uses this set, so it cannot be removed.';
        else {
            run($conn, 'DELETE FROM group_members WHERE set_id = ?', 'i', [$rid]);
            run($conn, 'DELETE FROM class_groups WHERE set_id = ? AND subject_id = ?', 'ii', [$rid, $subjectId]);
            run($conn, 'DELETE FROM group_sets WHERE id = ? AND subject_id = ?', 'ii', [$rid, $subjectId]);
            if ($rid === $setId) $goSet = 0;
        }
    }
    if ($msg !== '') $_SESSION['flash'] = $msg;
    header('Location: groups.php?subject_id=' . $subjectId);
    exit;
}
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

/* ---------- load ---------- */
$sets = run($conn, 'SELECT id, name FROM group_sets WHERE subject_id = ? ORDER BY id', 'i', [$subjectId]);
$curSet = $latest;                      // new groups / activities default to the newest set
$setName = array_column($sets, 'name', 'id');

// Group activities, numbered per term the same way list.php numbers them. Each one uses one group set.
$labels = []; $acts = []; $usedBy = [];
$n = [];
foreach (run($conn, 'SELECT id, term, max_score, component, group_set_id FROM activities WHERE subject_id = ? AND is_group = 1 ORDER BY id', 'i', [$subjectId]) as $a) {
    $k = $a['term'] . '|' . (($a['component'] ?? 'lec') === 'lab' ? 'lab' : 'lec');     // numbered per term and lecture/lab, same as list.php
    $n[$k] = ($n[$k] ?? 0) + 1;
    $labels[(int) $a['id']] = ($a['term'] === 'midterm' ? 'Midterms' : 'Finals') . ' ' . ($lab ? (($a['component'] ?? 'lec') === 'lab' ? 'Lab ' : 'Lec ') : '') . 'Group Activity ' . $n[$k];
    $row = ['id' => (int) $a['id'], 'label' => $labels[(int) $a['id']], 'max' => (float) $a['max_score'],
            'set' => (int) $a['group_set_id'], 'setName' => $setName[(int) $a['group_set_id']] ?? ''];
    $acts[] = $row;
    $usedBy[$row['set']][] = $row['label'];
}

function fullName(array $r): string {
    $n = trim(($r['last_name'] ?? '') . ', ' . ($r['first_name'] ?? ''), ', ');
    return $n !== '' ? $n : ($r['email'] ?? '');
}
$students = run($conn, 'SELECT u.id AS user_id, u.email, COALESCE(sp.student_id, CAST(u.id AS CHAR)) AS student_no, sp.first_name, sp.last_name
                          FROM enrollments e JOIN users u ON u.id = e.user_id
                          LEFT JOIN student_profiles sp ON sp.user_id = u.id
                         WHERE e.subject_id = ? ORDER BY sp.last_name, sp.first_name, u.id', 'i', [$subjectId]);
$groups = run($conn, 'SELECT id, name, set_id FROM class_groups WHERE subject_id = ? ORDER BY set_id DESC, name, id', 'i', [$subjectId]);
$groupsBySet = [];
foreach ($groups as $g) $groupsBySet[(int) $g['set_id']][] = $g;

$byGroup = []; $inSet = [];     // $inSet[set][student] = group, so a student can be in a different group in each set
foreach (run($conn, 'SELECT gm.group_id, gm.user_id, g.set_id FROM group_members gm JOIN class_groups g ON g.id = gm.group_id WHERE g.subject_id = ?', 'i', [$subjectId]) as $r) {
    $byGroup[(int) $r['group_id']][] = (int) $r['user_id'];
    $inSet[(int) $r['set_id']][(int) $r['user_id']] = (int) $r['group_id'];
}
$gScores = [];
foreach (run($conn, 'SELECT gs.group_id, gs.activity_id, gs.score FROM group_scores gs JOIN class_groups g ON g.id = gs.group_id WHERE g.subject_id = ? ORDER BY gs.activity_id', 'i', [$subjectId]) as $r)
    $gScores[(int) $r['group_id']][(int) $r['activity_id']] = (float) $r['score'];
$maxOf = array_column($acts, 'max', 'id');

$stuById = [];
foreach ($students as $s) $stuById[(int) $s['user_id']] = $s;

$totalGroups = count($groups);
$grouped = count($inSet[$latest] ?? []);                 // the summary below counts the newest set
$ungrouped = count($students) - $grouped;
$graded = count($gScores);

$inSetJs = new stdClass;
foreach ($inSet as $k => $m) $inSetJs->{(string) $k} = (object) $m;
$js = [
  'latest'   => $latest,
  'sets'     => array_map(fn($x) => ['id' => (int) $x['id'], 'name' => $x['name'], 'used' => count($usedBy[(int) $x['id']] ?? [])], $sets),
  'students' => array_map(fn($s) => ['id' => (int) $s['user_id'], 'no' => $s['student_no'], 'name' => fullName($s)], $students),
  'inSet'    => $inSetJs,
  'groups'   => array_map(fn($g) => ['id' => (int) $g['id'], 'name' => $g['name'], 'set' => (int) $g['set_id'], 'setName' => $setName[(int) $g['set_id']] ?? '',
                  'count' => count($byGroup[(int) $g['id']] ?? []),
                  'locked' => isset($gScores[(int) $g['id']]), 'graded' => array_keys($gScores[(int) $g['id']] ?? [])], $groups),
  'acts'     => $acts,         // every group activity, each with the set it uses
];
?>
<!DOCTYPE html>
<html>
    <head>
        <title>ARGO</title>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <?php require_once 'theme.php'; echo themeHead($conn); ?>
        <link rel="stylesheet" href="argo.css?v=14">
        <link rel="stylesheet" href="responsive.css?v=5">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
        <style>
          tr.set-row td{background:#dcebe3 !important;color:#1b4d3a;font-size:13px;font-weight:700;padding:10px 14px !important;text-align:left}
          tr.set-row .set-use{margin-left:12px;font-weight:400;color:#4b5f55}
          tr.set-row .set-tag{margin-left:8px;padding:2px 8px;border-radius:999px;background:#1b4d3a;color:#fff;font-size:10px;letter-spacing:.06em}
          html.dark tr.set-row td{background:#1c2b23 !important;color:var(--d-accent)}
          html.dark tr.set-row .set-use{color:var(--d-muted)}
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
        <li><a href="list.php"><i class="fas fa-file-alt"></i><span>Student List</span></a></li>
        <li><a href="groups.php?subject_id=<?= $subjectId ?>" class="active"><i class="fas fa-users"></i><span>Group Settings</span></a></li>
        <li><button type="button" id="btnCreate" class="subsum-btn subsum-btn-add"><i class="fas fa-plus"></i> CREATE GROUP</button></li>
        <li><button type="button" id="btnMembers" class="subsum-btn subsum-btn-add"><i class="fas fa-user-plus"></i> ASSIGN MEMBERS</button></li>
        <li><button type="button" id="btnNewSet" class="subsum-btn subsum-btn-add"><i class="fas fa-layer-group"></i> NEW GROUP SET</button></li>
        <li><button type="button" id="btnGrade" class="subsum-btn subsum-btn-add"><i class="fas fa-pen"></i> GRADE GROUP</button></li>
        <li><button type="button" id="btnRemove" class="subsum-btn subsum-btn-return"><i class="fas fa-trash"></i> REMOVE GROUP</button></li>
        <li><button type="button" id="btnRemoveSet" class="subsum-btn subsum-btn-return"><i class="fas fa-trash"></i> REMOVE GROUP SET</button></li>
        <?php include 'settings_menu.php'; ?>
        <li><a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>Log out</span></a></li>
      </ul>
    </div>

    <div class="main-content">
      <!--header-->
      <div class="header-wrapper">
        <img src="images/cvsulogo.png" alt="logo" class="logo">
        <div class="header-center">
           <p>Group Settings</p>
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
          <?php foreach (array_reverse($sets) as $st): $sid = (int) $st['id']; ?>
            <tr class="set-row"><td colspan="4">
              <?= h($st['name']) ?><?= $sid === $latest ? '<span class="set-tag">NEWEST</span>' : '' ?>
              <span class="set-use"><?= !empty($usedBy[$sid]) ? 'Used by: ' . h(implode(', ', $usedBy[$sid])) : 'No group activity uses this set yet' ?></span>
            </td></tr>
            <?php if (empty($groupsBySet[$sid])): ?>
              <tr><td colspan="4" style="text-align:center;padding:18px;color:#6b7a73">No groups in this set yet. Use CREATE GROUP and pick this set.</td></tr>
            <?php endif; ?>
          <?php foreach ($groupsBySet[$sid] ?? [] as $g):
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
          <?php endforeach; /* sets */ ?>
          </tbody>
        </table>
      </div>

      <aside class="subsum-panel">
        <div class="subsum-header">
          <i class="fas fa-users subsum-header-icon"></i>
          <h2 class="subsum-title">GROUP SUMMARY</h2>
        </div>
        <ul class="subsum-stats">
          <li class="subsum-stat"><span class="subsum-stat-label">Group Sets:</span><span class="subsum-stat-value"><?= count($sets) ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Total Groups:</span><span class="subsum-stat-value"><?= $totalGroups ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">In a Group (newest set):</span><span class="subsum-stat-value"><?= $grouped ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Without Group (newest set):</span><span class="subsum-stat-value"><?= $ungrouped ?></span></li>
          <li class="subsum-stat"><span class="subsum-stat-label">Groups Graded:</span><span class="subsum-stat-value"><?= $graded ?></span></li>
        </ul>

        <div class="subsum-actions">
        
          <button type="button" id="btnAddAct" class="subsum-btn subsum-btn-approve"><i class="fas fa-plus-square"></i> ADD GROUP ACTIVITIES</button>
        
          <button type="button" id="btnRemoveAct" class="subsum-btn subsum-btn-return"><i class="fas fa-trash"></i> REMOVE GROUP ACTIVITIES</button>
          <a href="index.php" style="text-decoration: none;">
            <button type="button" class="subsum-btn subsum-btn-back">&larr; Back to Classes</button>
          </a>
        </div>

        <div class="subsum-note">
          <h3 class="subsum-note-title">One-time group grade</h3>
          <p class="subsum-note-text">A group grade is given once per activity. It is copied to every member and appears in the Student List automatically. Graded groups are locked. To change who is in each group for the next activity, make a NEW GROUP SET: it starts as a copy you can edit.</p>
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
          <div class="dlg-field"><label class="dlg-label" for="cSet">Group set</label>
            <select id="cSet" name="set_id" style="width:100%;height:42px;padding:0 10px;border:1.5px solid #cdd9d2;border-radius:10px;font:inherit">
              <?php foreach ($sets as $x): ?><option value="<?= (int) $x['id'] ?>"<?= (int) $x['id'] === $latest ? ' selected' : '' ?>><?= h($x['name']) ?></option><?php endforeach; ?>
            </select></div>
          <div class="dlg-field"><label class="dlg-label" for="gName">Group name</label><input type="text" id="gName" name="name" maxlength="80" required></div>
          <div class="dlg-field"><span class="dlg-label">Members (students without a group in this set)</span><div class="pick-list" id="createList"></div></div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-primary">Create</button></div>
      </form>
    </dialog>

    <!-- assign members -->
    <dialog id="membersDialog" class="argo-dialog">
      <form method="post" action="groups.php?subject_id=<?= $subjectId ?>">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="set_members">
        <input type="hidden" name="set_id" value="<?= $curSet ?>">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <div class="dlg-head">
          <div class="dlg-icon"><i class="fas fa-user-plus"></i></div>
          <div><h3>Assign members</h3><p>Each student can belong to one group per set</p></div>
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
        <input type="hidden" name="set_id" value="<?= $curSet ?>">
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
          <div class="dlg-field">
            <label class="dlg-label" for="gaSet">Group set (who is in which group)</label>
            <select id="gaSet" name="set_id" style="width:100%;height:42px;padding:0 10px;border:1.5px solid #cdd9d2;border-radius:10px;font:inherit">
              <?php foreach ($sets as $x): ?><option value="<?= (int) $x['id'] ?>"<?= (int) $x['id'] === $curSet ? ' selected' : '' ?>><?= h($x['name']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <?php if ($lab): ?>
          <div class="dlg-field">
            <span class="dlg-label">Counts as</span>
            <div class="pills">
              <label class="pill"><input type="radio" name="component" value="lec" checked><span>Lecture</span></label>
              <label class="pill"><input type="radio" name="component" value="lab"><span>Laboratory</span></label>
            </div>
          </div>
          <?php endif; ?>
          <div class="row2">
            <div class="dlg-field"><label class="dlg-label" for="gaCount">How many</label><input class="num" id="gaCount" type="number" name="count" min="1" max="20" value="1" required></div>
            <div class="dlg-field"><label class="dlg-label" for="gaMax">Total points each</label><input class="num" id="gaMax" type="number" name="max_score" min="1" step="any" value="100" required></div>
          </div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-primary">Add</button></div>
      </form>
    </dialog>

    <!-- new group set (pre-filled from an existing one) -->
    <dialog id="newSetDialog" class="argo-dialog">
      <form method="post" action="groups.php?subject_id=<?= $subjectId ?>">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="create_set">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <input type="hidden" name="set_id" value="<?= $curSet ?>">
        <div class="dlg-head">
          <div class="dlg-icon"><i class="fas fa-layer-group"></i></div>
          <div><h3>New group set</h3><p><?= h($subject['code']) ?> &middot; a new arrangement of groups for the next activities</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <div class="dlg-field"><label class="dlg-label" for="nsName">Set name (optional)</label><input class="txt" type="text" id="nsName" name="set_name" maxlength="80" placeholder="Set <?= count($sets) + 1 ?>"></div>
          <div class="dlg-field">
            <span class="dlg-label">Start from</span>
            <div class="pills">
              <label class="pill"><input type="radio" name="copy_mode" value="members" checked><span>Groups + members</span></label>
              <label class="pill"><input type="radio" name="copy_mode" value="names"><span>Group names only</span></label>
              <label class="pill"><input type="radio" name="copy_mode" value="empty"><span>Empty</span></label>
            </div>
          </div>
          <div class="dlg-field" id="nsSrcField"><label class="dlg-label" for="nsSrc">Copy from</label><select id="nsSrc" name="source_set" style="width:100%;height:42px;padding:0 10px;border:1.5px solid #cdd9d2;border-radius:10px;font:inherit"></select></div>
          <div class="preview">The old set stays as it is, so groups already graded keep their members. Make your changes in the new set, then add your next group activity to it.</div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-primary">Create set</button></div>
      </form>
    </dialog>

    <!-- remove group set -->
    <dialog id="removeSetDialog" class="argo-dialog">
      <form method="post" action="groups.php?subject_id=<?= $subjectId ?>" onsubmit="return confirm('Remove this group set and its groups?')">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="remove_set">
        <input type="hidden" name="subject_id" value="<?= $subjectId ?>">
        <input type="hidden" name="set_id" value="<?= $curSet ?>">
        <div class="dlg-head" style="background:linear-gradient(135deg,#7a1f16,#c0392b)">
          <div class="dlg-icon"><i class="fas fa-trash"></i></div>
          <div><h3>Remove group set</h3><p>Only sets no group activity uses</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <div class="dlg-field"><label class="dlg-label" for="rsSet">Group set</label><select id="rsSet" name="remove_set_id" style="width:100%;height:42px;padding:0 10px;border:1.5px solid #cdd9d2;border-radius:10px;font:inherit"></select></div>
          <div class="warn">The set's groups and members are deleted. Scores already given to students are never affected.</div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-danger">Remove</button></div>
      </form>
    </dialog>

    <!-- remove group activity -->
    <dialog id="removeActDialog" class="argo-dialog">
      <form method="post" action="groups.php?subject_id=<?= $subjectId ?>" onsubmit="return confirm('Remove this group activity and every group grade and student score given for it?')">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="remove_group_activity">
        <input type="hidden" name="set_id" value="<?= $curSet ?>">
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
        <input type="hidden" name="set_id" value="<?= $curSet ?>">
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
<script src="script.js?v=2"></script>
<script src="settings.js"></script>
<script>
(function () {
  var D = <?= json_encode($js, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
  function groupById(id) { return D.groups.filter(function (g) { return g.id == id; })[0]; }
  function fillSelect(sel, list, label) {
    sel.innerHTML = list.map(function (x) { return '<option value="' + x.id + '">' + esc(label(x)) + '</option>'; }).join('');
  }
  function pickList(el, gid, setId) {   // students without a group in this set, plus the ones already in gid
    var map = D.inSet[setId] || {};
    el.innerHTML = D.students.map(function (s) {
      var cur = map[s.id] || 0, other = cur && cur != gid, on = cur && cur == gid;
      var tag = other ? 'In ' + esc(groupById(cur).name) : esc(s.no);
      return '<label class="pick' + (other ? ' off' : '') + '"><input type="checkbox" name="members[]" value="' + s.id + '"' +
             (on ? ' checked' : '') + (other ? ' disabled' : '') + '><span>' + esc(s.name) + '</span><small>' + tag + '</small></label>';
    }).join('') || '<div class="pick">No students have joined this class yet.</div>';
  }
  function groupLabel(g) { return g.name + ' \u00b7 ' + g.setName; }
  function need(list, msg) { if (!list.length) { alert(msg); return false; } return true; }

  $('btnCreate').onclick = function () { $('cSet').value = D.latest; pickList($('createList'), 0, D.latest); $('createDialog').showModal(); };
  $('cSet').onchange = function () { pickList($('createList'), 0, this.value); };

  $('btnMembers').onclick = function () {
    var open = D.groups.filter(function (g) { return !g.locked; });
    if (!need(open, 'There are no groups to edit. Graded groups are locked.')) return;
    fillSelect($('mGroup'), open, groupLabel);
    pickList($('membersList'), open[0].id, open[0].set);
    $('membersDialog').showModal();
  };
  $('mGroup').onchange = function () { var g = groupById(this.value); pickList($('membersList'), g.id, g.set); };

  function actOptions() {
    var g = groupById($('gGroup').value) || { graded: [], set: 0 };
    var free = D.acts.filter(function (a) { return a.set == g.set && g.graded.indexOf(a.id) < 0; });   // only activities that use this group's set
    fillSelect($('gAct'), free, function (a) { return a.label + ' (' + a.max + ' pts)'; });
    $('gradeSave').disabled = !free.length;
    $('gScore').disabled = !free.length;
    var a = free[0]; $('gScore').max = a ? a.max : ''; $('gScoreLbl').textContent = a ? 'Score (out of ' + a.max + ')' : 'No activity left to grade';
  }
  $('btnGrade').onclick = function () {
    if (!need(D.acts, 'Add a group activity first (ADD GROUP ACTIVITIES).')) return;
    var ok = D.groups.filter(function (g) {
      return g.count > 0 && D.acts.some(function (a) { return a.set == g.set; });
    });
    if (!need(ok, 'Add members to a group, and add a group activity that uses its set, before grading.')) return;
    fillSelect($('gGroup'), ok, function (g) { return groupLabel(g) + ' (' + g.count + ' members)'; });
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
      return '<label class="item"><input type="radio" name="activity_id" value="' + a.id + '"' + (i ? '' : ' checked') + '><span>' + esc(a.label) + '</span><small>' + esc(a.setName) + ' &middot; ' + a.max + ' pts</small></label>';
    }).join('');
    $('removeActDialog').showModal();
  };

  /* group sets */
  $('btnNewSet').onclick = function () {
    fillSelect($('nsSrc'), D.sets, function (x) { return x.name; });
    $('nsSrc').value = D.latest;
    $('newSetDialog').showModal();
  };
  document.querySelectorAll('#newSetDialog input[name="copy_mode"]').forEach(function (r) {
    r.onchange = function () { $('nsSrcField').style.display = this.value === 'empty' ? 'none' : ''; };
  });
  $('btnRemoveSet').onclick = function () {
    var free = D.sets.filter(function (x) { return x.used === 0; });
    if (D.sets.length < 2) { alert('A class needs at least one group set.'); return; }
    if (!need(free, 'Every group set is used by a group activity, so none can be removed.')) return;
    fillSelect($('rsSet'), free, function (x) { return x.name; });
    $('removeSetDialog').showModal();
  };

  $('btnRemove').onclick = function () {
    if (!need(D.groups, 'There are no groups to remove.')) return;
    fillSelect($('rGroup'), D.groups, function (g) { return groupLabel(g) + (g.locked ? ' (graded)' : ''); });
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
