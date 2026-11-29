<?php
session_start();
require_once 'db.php';          // your existing mysqli connection ($conn)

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
        $sched = trim($_POST['schedule'] ?? '');
        $sem   = in_array($_POST['semester'] ?? '', ['1st Semester', '2nd Semester', 'Summer'], true) ? $_POST['semester'] : '2nd Semester';
        $year  = trim($_POST['school_year'] ?? '');
        if ($code === '' || $title === '') { $msg = 'Enter the subject code and the subject title.'; }
        else {
            run($conn, 'INSERT INTO subjects (id, code, title, units, schedule, semester, school_year, section, join_code, instructor_id)
                        VALUES (?,?,?,?,?,?,?,?,?,?)', 'ississsssi',
                [newClassId($conn), mb_substr($code, 0, 20), mb_substr($title, 0, 120), $units, mb_substr($sched, 0, 40),
                 $sem, mb_substr($year, 0, 12), mb_substr($sect, 0, 30), newJoinCode($conn), $userId]);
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
          FROM subjects s ' . ($isAdmin ? '' : 'WHERE s.instructor_id = ? ') . 'ORDER BY s.code, s.section, s.id';
$classes = $isAdmin ? run($conn, $sql) : run($conn, $sql, 'i', [$userId]);
$total = count($classes);
function classLabel(array $c): string { return $c['code'] . (($c['section'] ?? '') !== '' ? '_' . $c['section'] : ''); }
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
    </head>
    <link rel="stylesheet" href="argo.css?v=3"/>
    <link rel="stylesheet" href="responsive.css?v=2">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
      /* new right-hand panel + join code chip (placed after argo.css so it wins) */
      .main-content .class-status{color:#1b1f1d;height:auto;overflow:visible;padding:18px;
        --subsum-green:#1f5f45;--subsum-green-dark:#194b32;--subsum-red:#b3261e;--subsum-red-soft:#fdf3f2;--subsum-line:#e3e8e5;--subsum-muted:#6b7f76}
      .class-status .cs-title{margin:0 0 10px;font-size:12px;font-weight:700;letter-spacing:.08em;color:#1f5f45}
      .class-status .subsum-actions{display:grid;gap:10px;margin-top:14px}
      .join-code{display:inline-block;margin-top:6px;padding:3px 10px;border-radius:99px;background:#eaf4ee;color:#1f5f45;font-size:12px;cursor:pointer;border:1px dashed #9fc7b2}
      .join-code b{letter-spacing:.14em}
      .cls-count{font-size:12px;color:#6b7f76;margin-left:8px}
      .no-class{padding:26px;text-align:center;color:#6b7f76}
      dialog.argo-dialog .txt{width:100%;height:42px;padding:0 12px;border:1.5px solid #cdd9d2;border-radius:10px;font:inherit;font-size:15px;background:#fff;color:#1f2a24}
      dialog.argo-dialog .txt:focus{outline:none;border-color:#1b6b4a;box-shadow:0 0 0 3px #cfe8dc}
    </style>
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
          <a href="index.php">
           <i class="fas fa-book-open fa-outline"></i>
            <span>My Classes</span>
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
        <div class="main-content">
          <!--header-->
         <div class="header-wrapper">
          <div class="header-left">
              <img src="images/cvsulogo.png" alt="logo" class="logo">
          </div>
          <div class="header-center">
             <p> Instructor Dashboard</p>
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
         <div class="class-status">
            <p class="cs-title">MY CLASSES</p>
            <ul class="subsum-stats">
              <li class="subsum-stat"><span class="subsum-stat-label">Total Classes:</span><span class="subsum-stat-value"><?= $total ?></span></li>
            </ul>
            <div class="subsum-actions">
              <button type="button" id="btnCreate" class="subsum-btn subsum-btn-approve"><i class="fas fa-plus"></i> CREATE CLASS</button>
              <button type="button" id="btnRemove" class="subsum-btn subsum-btn-return"><i class="fas fa-trash"></i> REMOVE CLASS</button>
            </div>
         </div>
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
          <div class="row2">
            <div class="dlg-field"><label class="dlg-label" for="cSem">Semester</label>
              <select class="txt" id="cSem" name="semester"><option>1st Semester</option><option selected>2nd Semester</option><option>Summer</option></select></div>
            <div class="dlg-field"><label class="dlg-label" for="cYear">School year</label><input class="txt" id="cYear" name="school_year" maxlength="12" value="2025-2026"></div>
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

         <script src="script.js"></script>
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
