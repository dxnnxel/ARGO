<?php
session_start();
require_once 'db.php';          // your existing mysqli connection ($conn)
require_once 'grading.php';     // shared grading rules + database upgrade (adds subjects.grading_case)
require_once 'term.php';          // current semester; older classes live in archive_instructor.php
require_once 'activity_log.php'; // recent-activity log (creates the activity_log table if missing)

if (!isset($_SESSION["user_id"]) || !in_array($_SESSION["user_role"] ?? "", ["instructor", "administrator"], true)) {
    header("Location: login.php");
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

/* ---------- unique id + join code ---------- */
function newClassId(mysqli $c): int {          // random 9-digit id that no other subject has
    do { $id = random_int(100000000, 999999999); } while (run($c, 'SELECT 1 FROM subjects WHERE id = ?', 'i', [$id]));
    return $id;
}
function newJoinCode(mysqli $c): string {      // 6 characters, no look-alikes (0/O, 1/I)
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $code = '';
        for ($i = 0; $i < 6; $i++) $code .= $abc[random_int(0, strlen($abc) - 1)];
    } while (run($c, 'SELECT 1 FROM subjects WHERE join_code = ?', 's', [$code]));
    return $code;
}
foreach (run($conn, 'SELECT id FROM subjects WHERE join_code IS NULL') as $r)   // give old rows a code too
    run($conn, 'UPDATE subjects SET join_code = ? WHERE id = ?', 'si', [newJoinCode($conn), (int) $r['id']]);

/* ---------- logged-in instructor ---------- */
$me = run($conn, 'SELECT COALESCE(ep.first_name, sp.first_name) AS first_name, COALESCE(ep.last_name, sp.last_name) AS last_name
                    FROM users u
                    LEFT JOIN employee_profiles ep ON ep.user_id = u.id
                    LEFT JOIN student_profiles sp ON sp.user_id = u.id
                   WHERE u.id = ?', 'i', [$userId])[0] ?? [];
$instrName = trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? '')) ?: 'Instructor';
$parts = preg_split('/\s+/', $instrName);
$initials = strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1));

$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(16));

/* ---------- actions: create class / remove class ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) { http_response_code(400); exit('Bad request'); }
    $action = $_POST['action'] ?? '';
    $msg = '';

    if ($action === 'create_class') {
        $code  = trim($_POST['code'] ?? '');
        $title = trim($_POST['title'] ?? '');
        $sect  = trim($_POST['section'] ?? '');
        $units = max(1, min(9, (int) ($_POST['units'] ?? 3)));
        $gcase = (int) ($_POST['grading_case'] ?? 1);
        if (!isset(CASES[$gcase])) $gcase = 1;
        $sched = trim($_POST['schedule'] ?? '');
        $sem   = CURRENT_SEMESTER;          // new classes always belong to the current term set by the administrator
        $year  = CURRENT_SCHOOL_YEAR;
        if ($code === '' || $title === '') { $msg = 'Enter the subject code and the subject title.'; }
        else {
            $newId = newClassId($conn);
            run($conn, 'INSERT INTO subjects (id, code, title, units, schedule, semester, school_year, section, join_code, instructor_id, grading_case)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?)', 'ississsssii',
                [$newId, mb_substr($code, 0, 20), mb_substr($title, 0, 120), $units, mb_substr($sched, 0, 40),
                 $sem, mb_substr($year, 0, 12), mb_substr($sect, 0, 30), newJoinCode($conn), $userId, $gcase]);
            log_activity($conn, $newId, 'Class created', $userId);
        }

    } elseif ($action === 'remove_class') {
        $sid = (int) ($_POST['subject_id'] ?? 0);
        $own = $isAdmin ? run($conn, 'SELECT 1 FROM subjects WHERE id = ?', 'i', [$sid])
                        : run($conn, 'SELECT 1 FROM subjects WHERE id = ? AND instructor_id = ?', 'ii', [$sid, $userId]);
        if (!$own) { $msg = 'Class not found.'; }
        else {   // remove everything that belongs to the class, then the class itself
            $conn->begin_transaction();
            run($conn, 'DELETE s FROM activity_scores s JOIN activities a ON a.id = s.activity_id WHERE a.subject_id = ?', 'i', [$sid]);
            run($conn, 'DELETE FROM activities WHERE subject_id = ?', 'i', [$sid]);
            run($conn, 'DELETE gs FROM group_scores gs JOIN class_groups g ON g.id = gs.group_id WHERE g.subject_id = ?', 'i', [$sid]);
            run($conn, 'DELETE FROM group_members WHERE subject_id = ?', 'i', [$sid]);
            run($conn, 'DELETE FROM class_groups WHERE subject_id = ?', 'i', [$sid]);
            run($conn, 'DELETE FROM enrollments WHERE subject_id = ?', 'i', [$sid]);
            run($conn, 'DELETE FROM activity_log WHERE subject_id = ?', 'i', [$sid]);
            run($conn, 'DELETE FROM subjects WHERE id = ?', 'i', [$sid]);
            $conn->commit();
        }
    }
    if ($msg !== '') $_SESSION['flash'] = $msg;
    header('Location: index.php');
    exit;
}
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

/* ---------- classes of this instructor (administrators see all) ---------- */
$sql = 'SELECT s.id, s.code, s.title, s.section, s.join_code,
               (SELECT COUNT(*) FROM enrollments e WHERE e.subject_id = s.id) AS students
          FROM subjects s WHERE NOT ' . archivedCond('s') . ($isAdmin ? '' : ' AND s.instructor_id = ?') . ' ORDER BY s.code, s.section, s.id';
$classes = $isAdmin ? run($conn, $sql) : run($conn, $sql, 'i', [$userId]);
$total = count($classes);
function classLabel(array $c): string { return $c['code'] . (($c['section'] ?? '') !== '' ? '_' . $c['section'] : ''); }

/* ---------- dashboard side cards: grading progress + recent activity ---------- */
function timeAgo(string $ts): string {
    $d = time() - strtotime($ts);
    if ($d < 60)     return 'Just now';
    if ($d < 3600)   return floor($d / 60) . 'm ago';
    if ($d < 86400)  return floor($d / 3600) . 'h ago';
    if ($d < 604800) return floor($d / 86400) . 'd ago';
    return date('M j', strtotime($ts));
}

$progress = [];   // class id => term => [expected, graded, incomplete activities]
$feed     = [];
$ids      = array_map('intval', array_column($classes, 'id'));
if ($ids) {
    $in = implode(',', $ids);   // integers only, safe to inline

    // one row per activity: how many students should have a score vs how many do
    $rows = run($conn, "SELECT a.id AS activity_id, a.subject_id, a.term,
                               COUNT(e.user_id) AS expected,
                               SUM(CASE WHEN (CASE WHEN a.is_group = 1 THEN gs.score ELSE s.score END) IS NOT NULL THEN 1 ELSE 0 END) AS graded
                          FROM activities a
                          JOIN enrollments e ON e.subject_id = a.subject_id
                     LEFT JOIN activity_scores s ON s.activity_id = a.id AND s.user_id = e.user_id
                     LEFT JOIN group_members gm ON gm.subject_id = a.subject_id AND gm.user_id = e.user_id
                     LEFT JOIN group_scores gs ON gs.activity_id = a.id AND gs.group_id = gm.group_id
                         WHERE a.subject_id IN ($in)
                         GROUP BY a.id, a.subject_id, a.term");
    foreach ($rows as $r) {
        if (!in_array($r['term'], ['midterm', 'finals'], true)) continue;
        $sid = (int) $r['subject_id'];
        $t   = $r['term'];
        $cur = $progress[$sid][$t] ?? ['expected' => 0, 'graded' => 0, 'incomplete' => 0];
        $cur['expected']   += (int) $r['expected'];
        $cur['graded']     += (int) $r['graded'];
        $cur['incomplete'] += ((int) $r['graded'] < (int) $r['expected']) ? 1 : 0;
        $progress[$sid][$t] = $cur;
    }

    $feed = run($conn, "SELECT l.message, l.created_at, s.code, s.section
                          FROM activity_log l JOIN subjects s ON s.id = l.subject_id
                         WHERE l.subject_id IN ($in)
                         ORDER BY l.created_at DESC, l.id DESC LIMIT 20");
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
        <?php require_once 'theme.php'; echo themeHead($conn); ?>
    </head>
    <link rel="stylesheet" href="argo.css?v=14"/>
    <link rel="stylesheet" href="responsive.css?v=5">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    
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
            <span><?= h($instrName) ?></span>
        </div>
       </div>
           <ul class="menu">
        <li>
          <a href="index.php"  class="active">
           <i class="fas fa-book-open"></i>
            <span>My Classes</span>
            </a>
       </li>
       <li>
         <a href="archive_instructor.php">
            <i class="fas fa-archive"></i>
            <span>Archive</span>
         </a>
       </li>
       <li>
        <button type="button" id="btnCreate" class="subsum-btn subsum-btn-add"><i class="fas fa-plus"></i> CREATE CLASS</button>
       </li>
       <li>
         <button type="button" id="btnRemove" class="subsum-btn subsum-btn-return"><i class="fas fa-trash"></i> REMOVE CLASS</button>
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
             <p> Instructor Dashboard</p>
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

         <div class="ins-dashboard-container">
            <div class="date">
               <p><?= date('l, F j') ?></p>
            </div>
            <div class="dahsboard-card">
               <h1 class="ins">Instructor Dashboard,</h1>
               <div class="dahsboard">
                  <span class="your-classes">Your Classes</span>
                  <div class="message">
                  <span class="motiv">Set High Goals, Get High Grades</span>
                  <span class="motiv">Aim High, Achieve Higher</span>
                  </div>
               </div>
            </div>
             <div class="stats">
                     <div class="C">
                      <span class="stats-num"><?= $total ?></span>
                      <span class="stats-label">Classes</span></div>
              </div>
         </div>
         <div class="main-page">
          <div class="main-page-container">
          <div class="class-label-container">
          <h1>CLASSES</h1>
          </div>
          <div class="class-label">
          <span class="all-class">All <?= $total ?></span>
          </div>
          <div class="classes-content">
            <?php if (!$classes): ?>
              <div class="no-class">No classes yet. Use CREATE CLASS to add your first one.</div>
            <?php endif; ?>
            <?php foreach ($classes as $c): ?>
              <div class="card">
                <div class="card-r">
                  <h1><?= h(classLabel($c)) ?></h1>
                  <p class="sub_des"><?= h($c['title']) ?></p>
                  <button type="button" class="join-code" data-code="<?= h($c['join_code']) ?>" title="Click to copy the join code">Join code: <b><?= h($c['join_code']) ?></b></button>
                  <span class="cls-count"><?= (int) $c['students'] ?> student<?= (int) $c['students'] === 1 ? '' : 's' ?></span>
                </div>
                 <div class="card-l">
                  <a href="list.php?subject_id=<?= (int) $c['id'] ?>">
                  <button class="b1">View Student List</button>
                  </a>
                </div>
              </div>
            <?php endforeach; ?>
              </div>
              </div>
          </div>

          <!--side cards-->
          <aside class="side-col">
            <section class="side-card">
              <h2 class="side-title">Grading progress</h2>
              <div class="side-scroll side-scroll--progress">
              <?php if (!$classes): ?>
                <p class="side-empty">Create a class to start tracking grading.</p>
              <?php else: foreach ($classes as $c):
                  $pr = $progress[(int) $c['id']] ?? [];
                  $missing = 0; $anyData = false;
              ?>
                <div class="gp-class">
                  <div class="gp-name"><?= h(classLabel($c)) ?></div>
                  <?php if ((int) $c['students'] === 0): ?>
                    <div class="gp-note muted">No students enrolled yet</div>
                  <?php else: ?>
                    <?php foreach (['midterm' => 'Midterm', 'finals' => 'Finals'] as $k => $label):
                        $t = $pr[$k] ?? null;
                        $pct = ($t && $t['expected'] > 0) ? (int) round($t['graded'] / $t['expected'] * 100) : 0;
                        if ($t) { $missing += $t['incomplete']; $anyData = true; }
                    ?>
                      <div class="gp-row"><span><?= $label ?></span><span><?= $t ? $pct . '%' : 'No activities yet' ?></span></div>
                      <div class="gp-bar"><i style="width:<?= $pct ?>%"></i></div>
                    <?php endforeach; ?>
                    <?php if ($missing > 0): ?>
                      <div class="gp-note warn"><?= $missing ?> activit<?= $missing === 1 ? 'y has' : 'ies have' ?> missing scores</div>
                    <?php elseif ($anyData): ?>
                      <div class="gp-note">All scores recorded</div>
                    <?php endif; ?>
                  <?php endif; ?>
                </div>
              <?php endforeach; endif; ?>
              </div>
            </section>

            <section class="side-card">
              <h2 class="side-title">Recent activity</h2>
              <div class="side-scroll side-scroll--feed">
              <?php if (!$feed): ?>
                <p class="side-empty">No activity yet. Updates appear here as you manage your classes.</p>
              <?php else: foreach ($feed as $f): ?>
                <div class="ra-item">
                  <div class="ra-msg"><?= h($f['message']) ?>
                    <span class="ra-class"><?= h(classLabel($f)) ?></span></div>
                  <span class="ra-time"><?= h(timeAgo($f['created_at'])) ?></span>
                </div>
              <?php endforeach; endif; ?>
              </div>
            </section>
          </aside>
        </div>

    <!-- create class -->
    <dialog id="createDialog" class="argo-dialog">
      <form method="post" action="index.php">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="create_class">
        <div class="dlg-head">
          <div class="dlg-icon"><i class="fas fa-plus"></i></div>
          <div><h3>Create class</h3><p>A join code is made automatically for your students</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <div class="row2">
            <div class="dlg-field"><label class="dlg-label" for="cCode">Subject code</label><input class="txt" id="cCode" name="code" maxlength="20" placeholder="DCIT 23" required></div>
            <div class="dlg-field"><label class="dlg-label" for="cSect">Section</label><input class="txt" id="cSect" name="section" maxlength="30" placeholder="BSCS2B"></div>
          </div>
          <div class="dlg-field"><label class="dlg-label" for="cTitle">Subject title</label><input class="txt" id="cTitle" name="title" maxlength="120" placeholder="Computer Programming 2" required></div>
          <div class="row2">
            <div class="dlg-field"><label class="dlg-label" for="cUnits">Units</label><input class="num" id="cUnits" type="number" name="units" min="1" max="9" value="3"></div>
            <div class="dlg-field"><label class="dlg-label" for="cSched">Schedule</label><input class="txt" id="cSched" name="schedule" maxlength="40" placeholder="MWF 7:30-8:30AM"></div>
          </div>
          <div class="dlg-field"><label class="dlg-label" for="cCase">Grading case (lecture / lab share)</label>
            <select class="txt" id="cCase" name="grading_case">
              <?php foreach (CASE_TEXT as $k => $t): ?><option value="<?= $k ?>"<?= $k === 1 ? ' selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?>
            </select></div>
          <div class="row2">
            <div class="dlg-field"><label class="dlg-label" for="cSem">Semester</label>
              <input class="txt" id="cSem" value="<?= h(CURRENT_SEMESTER) ?>" readonly></div>
            <div class="dlg-field"><label class="dlg-label" for="cYear">School year</label><input class="txt" id="cYear" value="<?= h(CURRENT_SCHOOL_YEAR) ?>" readonly></div>
          </div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-primary">Create</button></div>
      </form>
    </dialog>

    <!-- remove class -->
    <dialog id="removeDialog" class="argo-dialog">
      <form method="post" action="index.php" onsubmit="return confirm('Remove this class? Its enrolled students, activities, scores and groups are deleted too.')">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="remove_class">
        <div class="dlg-head" style="background:linear-gradient(135deg,#7a1f16,#c0392b)">
          <div class="dlg-icon"><i class="fas fa-trash"></i></div>
          <div><h3>Remove class</h3><p>Pick the class to delete</p></div>
          <button type="button" class="dlg-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="dlg-body">
          <?php foreach ($classes as $i => $c): ?>
            <label class="item">
              <input type="radio" name="subject_id" value="<?= (int) $c['id'] ?>" <?= $i === 0 ? 'checked' : '' ?>>
              <span><?= h(classLabel($c)) ?> &ndash; <?= h($c['title']) ?></span>
              <small><?= (int) $c['students'] ?> student<?= (int) $c['students'] === 1 ? '' : 's' ?></small>
            </label>
          <?php endforeach; ?>
          <div class="warn">Everything that belongs to the class is deleted with it, including student scores.</div>
        </div>
        <div class="dlg-foot"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn btn-danger">Remove</button></div>
      </form>
    </dialog>
          <script src="settings.js"></script>
         <script src="script.js?v=2"></script>
         <script>
         (function () {
           var create = document.getElementById('createDialog'), rm = document.getElementById('removeDialog');
           document.getElementById('btnCreate').onclick = function () { create.showModal(); };
           document.getElementById('btnRemove').onclick = function () {
             if (!rm.querySelector('input[name="subject_id"]')) { alert('There are no classes to remove.'); return; }
             rm.showModal();
           };
           document.querySelectorAll('[data-close]').forEach(function (b) { b.onclick = function () { b.closest('dialog').close(); }; });
           [create, rm].forEach(function (d) { d.addEventListener('click', function (e) { if (e.target === d) d.close(); }); });
           document.querySelectorAll('.join-code').forEach(function (b) {
             b.onclick = function () {
               if (navigator.clipboard) navigator.clipboard.writeText(b.dataset.code);
               var old = b.innerHTML; b.textContent = 'Copied!';
               setTimeout(function () { b.innerHTML = old; }, 1200);
             };
           });
           <?php if ($flash !== ''): ?>alert(<?= json_encode($flash) ?>);<?php endif; ?>
         })();
         </script>
    </body>
</html>
