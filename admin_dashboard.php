<?php
session_start();
require_once 'db.php';
require_once 'term.php';   // current semester / school year (saved in app_settings)

if (!isset($_SESSION["user_id"]) || ($_SESSION["user_role"] ?? "") !== "administrator") {
    header("Location: login.php");
    exit;
}
$adminId = (int) $_SESSION["user_id"];

function run(mysqli $c, string $sql, string $types = '', array $p = []): array {
    $st = $c->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$p);
    $st->execute();
    $res = $st->get_result();
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function make_initials(string $name): string {
    $out = "";
    foreach (preg_split('/\s+/', trim($name)) as $part) $out .= strtoupper(substr($part, 0, 1));
    return substr($out, 0, 2) ?: 'A';
}
function lastActive(?string $dt): string {
    if (!$dt) return 'Never';
    $t = strtotime($dt);
    if (date('Y-m-d', $t) === date('Y-m-d')) return 'Today, ' . date('g:i A', $t);
    if (date('Y-m-d', $t) === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday, ' . date('g:i A', $t);
    return date('M j, Y', $t);
}
function personName(array $r): string {
    $n = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
    return $n !== '' ? $n : ucfirst(strstr((string) $r['email'], '@', true) ?: (string) $r['email']);
}

/* ---------- removing a class and an account (everything that belongs to it) ---------- */
function quietly(mysqli $c, string $sql, string $types = '', array $p = []): void {
    try { run($c, $sql, $types, $p); } catch (Throwable $e) { /* a table or column this system does not have: skip */ }
}
function deleteClass(mysqli $c, int $sid): void {
    quietly($c, 'DELETE s FROM activity_scores s JOIN activities a ON a.id = s.activity_id WHERE a.subject_id = ?', 'i', [$sid]);
    quietly($c, 'DELETE FROM activities WHERE subject_id = ?', 'i', [$sid]);
    quietly($c, 'DELETE gs FROM group_scores gs JOIN class_groups g ON g.id = gs.group_id WHERE g.subject_id = ?', 'i', [$sid]);
    quietly($c, 'DELETE FROM group_members WHERE subject_id = ?', 'i', [$sid]);
    quietly($c, 'DELETE FROM class_groups WHERE subject_id = ?', 'i', [$sid]);
    quietly($c, 'DELETE r FROM submission_reviews r JOIN submissions b ON b.id = r.submission_id WHERE b.subject_id = ?', 'i', [$sid]);
    quietly($c, 'DELETE FROM submissions WHERE subject_id = ?', 'i', [$sid]);
    quietly($c, 'DELETE FROM enrollments WHERE subject_id = ?', 'i', [$sid]);
    quietly($c, 'DELETE FROM subjects WHERE id = ?', 'i', [$sid]);
}
function deleteAccount(mysqli $c, int $uid): void {
    foreach (run($c, 'SELECT id FROM subjects WHERE instructor_id = ?', 'i', [$uid]) as $s) deleteClass($c, (int) $s['id']);
    foreach (['activity_scores', 'enrollments', 'group_members', 'submission_reviews', 'authentication_codes',
              'employee_profiles', 'student_profiles', 'privacy_settings', 'profile_settings'] as $t)
        quietly($c, "DELETE FROM $t WHERE user_id = ?", 'i', [$uid]);
    run($c, 'DELETE FROM users WHERE id = ?', 'i', [$uid]);
}

$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(16));

/* ---------- actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) { http_response_code(400); exit('Bad request'); }
    $action = $_POST['action'] ?? '';
    $id = (int) ($_POST['id'] ?? 0);
    $msg = '';

    if ($action === 'approve_request') {
        $a = run($conn, 'SELECT email, role FROM authorized_employees WHERE id = ? AND is_active = 0', 'i', [$id])[0] ?? null;
        if ($a) {
            run($conn, 'UPDATE authorized_employees SET is_active = 1 WHERE id = ?', 'i', [$id]);
            // someone who already verified their email is switched on right away
            run($conn, 'UPDATE users SET account_status = "active" WHERE email = ? AND role = ? AND email_verified = 1 AND account_status = "pending"', 'ss', [$a['email'], $a['role']]);
            $msg = 'Approved. ' . $a['email'] . ' can now log in.';
        }

    } elseif ($action === 'reject_request') {
        $a = run($conn, 'SELECT email, role FROM authorized_employees WHERE id = ? AND is_active = 0', 'i', [$id])[0] ?? null;
        if ($a) {
            $conn->begin_transaction();
            foreach (run($conn, 'SELECT id FROM users WHERE email = ? AND role = ?', 'ss', [$a['email'], $a['role']]) as $u) deleteAccount($conn, (int) $u['id']);
            run($conn, 'DELETE FROM authorized_employees WHERE id = ? AND is_active = 0', 'i', [$id]);
            $conn->commit();
            $msg = 'Request rejected and the unused account was removed.';
        }

    } elseif ($action === 'set_term') {
        $semNew = $_POST['semester'] ?? '';
        $syNew  = trim($_POST['school_year'] ?? '');
        if (isset(SEMESTER_RANK[$semNew]) && preg_match('/^(\d{4})-(\d{4})$/', $syNew, $m) && (int) $m[2] === (int) $m[1] + 1) {
            saveTerm($conn, $semNew, $syNew, $adminId);
            $msg = "Current term set to $semNew, A.Y. $syNew. Classes from any other term are now in the Archive.";
        } else {
            $msg = 'Choose a valid semester and school year.';
        }
    } elseif (in_array($action, ['activate', 'deactivate', 'remove_user'], true)) {
        $u = run($conn, 'SELECT role FROM users WHERE id = ?', 'i', [$id])[0] ?? null;
        if (!$u || $id === $adminId || $u['role'] === 'administrator') { $msg = 'That account cannot be changed here.'; }
        elseif ($action === 'remove_user') {
            $conn->begin_transaction();
            deleteAccount($conn, $id);
            $conn->commit();
            $msg = 'Account removed.';
        } else {
            run($conn, 'UPDATE users SET account_status = ? WHERE id = ?', 'si', [$action === 'activate' ? 'active' : 'deactivated', $id]);
        }
    }
    if ($msg !== '') $_SESSION['flash'] = $msg;
    header('Location: admin_dashboard.php');
    exit;
}
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

/* ---------- data ---------- */
$adminName = $_SESSION["user_name"] ?? '';
if ($adminName === '') {
    $me = run($conn, 'SELECT email FROM users WHERE id = ?', 'i', [$adminId])[0] ?? ['email' => 'admin'];
    $adminName = ucfirst(strstr($me['email'], '@', true) ?: 'Admin');
}
$initials = make_initials($adminName);

$users = run($conn, 'SELECT u.id, u.email, u.role, u.account_status, u.email_verified, u.last_login_at,
                            COALESCE(ep.first_name, sp.first_name) AS first_name, COALESCE(ep.last_name, sp.last_name) AS last_name,
                            COALESCE(ep.employee_id, sp.student_id) AS account_no
                       FROM users u
                       LEFT JOIN employee_profiles ep ON ep.user_id = u.id
                       LEFT JOIN student_profiles sp ON sp.user_id = u.id
                      ORDER BY FIELD(u.role, "administrator", "coordinator", "instructor", "student"), u.created_at DESC');

$requests = run($conn, 'SELECT a.id, a.email, a.employee_id, a.role, a.department, u.email_verified, u.created_at,
                               ep.first_name, ep.last_name
                          FROM authorized_employees a
                          LEFT JOIN users u ON u.email = a.email AND u.role = a.role
                          LEFT JOIN employee_profiles ep ON ep.user_id = u.id
                         WHERE a.is_active = 0 ORDER BY u.created_at DESC');
$ready = count(array_filter($requests, fn($r) => (int) $r['email_verified'] === 1));

$totalAccounts = count($users);
$newMonth = (int) (run($conn, 'SELECT COUNT(*) AS n FROM users WHERE created_at >= NOW() - INTERVAL 30 DAY')[0]['n'] ?? 0);
$instr = run($conn, 'SELECT COUNT(*) AS n, COUNT(DISTINCT ep.department) AS d FROM users u LEFT JOIN employee_profiles ep ON ep.user_id = u.id
                      WHERE u.role = "instructor" AND u.account_status = "active"')[0] ?? ['n' => 0, 'd' => 0];

$stats = [
    ["icon" => "fa-users",          "tone" => "green", "label" => "Total Accounts",     "value" => (string) $totalAccounts,    "note" => "+$newMonth in the last 30 days"],
    ["icon" => "fa-graduation-cap", "tone" => "green", "label" => "Active Instructors", "value" => (string) $instr['n'],       "note" => $instr['d'] . " department" . ((int) $instr['d'] === 1 ? '' : 's')],
    ["icon" => "fa-clipboard-list", "tone" => "amber", "label" => "Pending Approvals",  "value" => (string) count($requests),  "note" => "$ready ready to approve"],
    ["icon" => "fa-heartbeat",      "tone" => "green", "label" => "System Status",      "value" => "Online",                   "note" => "All services operational"],
];
$roles = ["Student", "Instructor", "Coordinator", "Administrator"];
$termCounts = run($conn, 'SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN ' . archivedCond('s') . ' THEN 1 ELSE 0 END), 0) AS archived FROM subjects s')[0] ?? ['total' => 0, 'archived' => 0];
$y0 = (int) substr(CURRENT_SCHOOL_YEAR, 0, 4);
$csrf = h($_SESSION['csrf']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php require_once 'theme.php'; echo themeHead($conn); ?>
    <title>Admin Dashboard</title>
    <link rel="stylesheet" href="argo.css?v=14"/>
    <link rel="stylesheet" href="responsive.css?v=5">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    
</head>
<body>
<div class="admin-shell">

    <!-- sidebar -->
    <div class="sidebar">
        <div class="brand">
            <div class="sidebar-logo"><img class="logo" src="images/cvsulogo.png" alt="CvSU logo"></div>
            <div class="sys-title-card">
                <div class="sys-title">A.R.G.O</div>
                <div class="sys-description">Academic Record Grades Organizer</div>
            </div>
        </div>

        <div class="student_card">
            <div class="student_info">
                <div class="initial"><?= h($initials) ?></div>
                <span><?= h($adminName) ?></span>
            </div>
            
        </div>

        <ul class="menu">
            <li class="menu-label">Administration</li>
            <li><a href="admin_dashboard.php" class="active"><i class="fas fa-th-large"></i><span>User Management</span></a></li>
            <?php include 'settings_menu.php'; ?>
            <li><a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>Log out</span></a></li>
        </ul>
    </div>

    <!-- main content -->
    <main class="admin-main">
        <div class="topbar">
            <div class="topbar-left">
                <img class="logo admin-topbar-logo" src="images/cvsulogo.png" alt="CvSU logo">
                <h1 class="topbar-title">Admin Dashboard</h1>
            </div>
            <div class="topbar-right">
                <div class="topbar-user">
                    <div class="topbar-avatar"><i class="far fa-user"></i></div>
                    <div class="topbar-name">
                        <?= h($adminName) ?>
                        <span class="topbar-role">Administrator</span>
                    </div>
                </div>
                
            </div>
        </div>

        <div class="admin-content">
            <header class="page-head">
                <div>
                    <div class="crumb">ADMINISTRATION</div>
                    <h2>System Overview</h2>
                    <p>Monitor users, records, and portal activity.</p>
                </div>
            </header>

            <!-- role portals -->
            <section class="card portal-access" id="portal-access">
                <div class="card-head">
                    <div>
                        <h3>Access role interfaces</h3>
                        <p class="sub">Open any portal as an administrator to inspect its current UI and workflow.</p>
                    </div>
                    <span class="pill"><i class="fas fa-shield-alt"></i> Administrator access</span>
                </div>
                <div class="portal-grid">
                    <div class="portal-card featured">
                        <div class="portal-top"><div class="icon-box tone-green"><i class="fas fa-graduation-cap"></i></div><small>STUDENT VIEW</small></div>
                        <h4>Student Portal</h4>
                        <p>Review the student dashboard, enrolled subjects, and detailed grade reports.</p>
                        <a href="student.php">Open Student Portal <i class="fas fa-arrow-right"></i></a>
                    </div>
                    <div class="portal-card featured">
                        <div class="portal-top"><div class="icon-box tone-blue"><i class="fas fa-file-alt"></i></div><small>FACULTY VIEW</small></div>
                        <h4>Instructor Portal</h4>
                        <p>Inspect class rosters, grading tables, submissions, and attendance tools.</p>
                        <a href="index.php">Open Instructor Portal <i class="fas fa-arrow-right"></i></a>
                    </div>
                    <div class="portal-card featured">
                        <div class="portal-top"><div class="icon-box tone-amber"><i class="fas fa-shield-alt"></i></div><small>COORDINATOR VIEW</small></div>
                        <h4>Coordinator Portal</h4>
                        <p>Check submission queues, grade review workflows, and approval actions.</p>
                        <a href="coordinator.php">Open Coordinator Portal <i class="fas fa-arrow-right"></i></a>
                    </div>
                </div>
            </section>

            <!-- current semester / school year (decides which classes are archived) -->
            <section class="card" id="academic-term">
                <div class="card-head">
                    <div>
                        <h3>Academic term</h3>
                        <p class="sub">Classes from any other semester or school year move to the Archive automatically.</p>
                    </div>
                    <span class="pill"><i class="fas fa-calendar-alt"></i> <?= h(CURRENT_SEMESTER) ?> &middot; A.Y. <?= h(CURRENT_SCHOOL_YEAR) ?></span>
                </div>
                <form method="post" style="display:flex;flex-wrap:wrap;gap:14px;align-items:flex-end;margin-top:14px">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="set_term">
                    <label style="font-size:12px;color:#6b7f76">Semester<br>
                        <select name="semester" style="margin-top:4px;padding:8px 10px;border:1px solid #c5d3ca;border-radius:8px;min-width:170px">
                            <?php foreach (array_keys(SEMESTER_RANK) as $o): ?><option<?= $o === CURRENT_SEMESTER ? ' selected' : '' ?>><?= h($o) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label style="font-size:12px;color:#6b7f76">School year<br>
                        <select name="school_year" style="margin-top:4px;padding:8px 10px;border:1px solid #c5d3ca;border-radius:8px;min-width:140px">
                            <?php for ($y = $y0 - 4; $y <= $y0 + 2; $y++): $v = $y . '-' . ($y + 1); ?><option<?= $v === CURRENT_SCHOOL_YEAR ? ' selected' : '' ?>><?= h($v) ?></option><?php endfor; ?>
                        </select>
                    </label>
                    <button type="submit" class="um-btn" onclick="return confirm('Change the current term? Classes from any other term will move to the Archive.')">Save term</button>
                </form>
                <p class="sub" style="margin-top:12px"><?= (int) $termCounts['total'] - (int) $termCounts['archived'] ?> current class(es) &middot; <?= (int) $termCounts['archived'] ?> archived</p>
            </section>

            <!-- stats -->
            <section class="stat-grid">
                <?php foreach ($stats as $s): ?>
                    <div class="card stat">
                        <div class="icon-box tone-<?= $s["tone"] ?>"><i class="fas <?= $s["icon"] ?>"></i></div>
                        <div>
                            <div class="label"><?= h($s["label"]) ?></div>
                            <div class="value"><?= h($s["value"]) ?></div>
                            <div class="note"><?= h($s["note"]) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </section>

            <!-- pending instructor / coordinator requests -->
            <section id="user-management">
              <div id="pending-requests">
                <div class="um-top">
                    <h3>Pending approvals</h3>
                    <p>Instructors and coordinators who registered but are not on the approved employee list yet.</p>
                </div>
                <div class="um-scroll">
                    <div class="um-grid">
                        <div class="um-row um-head">
                            <div>User</div><div>Employee ID</div><div>Role</div><div>Email check</div><div>Department</div><div>Action</div>
                        </div>
                        <?php if (!$requests): ?>
                            <div class="um-empty" style="display:block">No requests are waiting. New registrations appear here automatically.</div>
                        <?php endif; ?>
                        <?php foreach ($requests as $r): $verified = (int) $r['email_verified'] === 1; ?>
                            <div class="um-row">
                                <div class="um-user">
                                    <div class="um-avatar"><?= h(make_initials(personName($r))) ?></div>
                                    <div><div class="um-name"><?= h(personName($r)) ?></div><div class="um-email"><?= h($r['email']) ?></div></div>
                                </div>
                                <div class="um-id"><?= h($r['employee_id']) ?></div>
                                <div><span class="um-pill role-<?= h($r['role']) ?>"><?= h(ucfirst($r['role'])) ?></span></div>
                                <div><span class="um-pill st-<?= $verified ? 'verified' : 'unverified' ?>"><?= $verified ? 'Verified' : 'Not verified' ?></span></div>
                                <div><?= h($r['department'] ?: '—') ?></div>
                                <div class="um-actions">
                                    <form method="post">
                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                        <input type="hidden" name="action" value="approve_request"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                        <button type="submit" class="um-btn" onclick="return confirm('Approve this <?= h($r['role']) ?>? They will be able to log in.')">Approve</button>
                                    </form>
                                    <form method="post">
                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                        <input type="hidden" name="action" value="reject_request"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                        <button type="submit" class="um-btn danger" onclick="return confirm('Reject this request and remove the account?')">Reject</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
              </div>

            <!-- user management -->
              <div id="all-users">
                <div class="um-top">
                    <h3>User management</h3>
                    <p>Manage access and roles across the E-Grade System. New accounts appear here as soon as people register.</p>
                </div>
                <div class="um-toolbar">
                    <div class="um-search">
                        <i class="fas fa-search"></i>
                        <input type="search" id="umSearch" placeholder="Search by name, email, or ID" aria-label="Search accounts">
                    </div>
                    <select id="umRole" aria-label="Filter by role">
                        <option value="">All roles</option>
                        <?php foreach ($roles as $r): ?><option value="<?= strtolower($r) ?>"><?= $r ?></option><?php endforeach; ?>
                    </select>
                    
                </div>

                <div class="um-scroll">
                    <div class="um-grid">
                        <div class="um-row um-head">
                            <div>User</div><div>Account ID</div><div>Role</div><div>Status</div><div>Last active</div><div>Action</div>
                        </div>
                        <div id="umBody">
                        <?php foreach ($users as $u):
                            $st = $u['account_status'];
                            $label = $st === 'active' ? 'Active' : ($st === 'pending' ? 'Pending' : 'Inactive');
                            $isAdminRow = $u['role'] === 'administrator' || (int) $u['id'] === $adminId;
                            $nm = personName($u); ?>
                            <div class="um-row" data-role="<?= h($u['role']) ?>"
                                 data-search="<?= h(strtolower($nm . ' ' . $u['email'] . ' ' . $u['account_no'])) ?>">
                                <div class="um-user">
                                    <div class="um-avatar"><?= h(make_initials($nm)) ?></div>
                                    <div><div class="um-name"><?= h($nm) ?></div><div class="um-email"><?= h($u['email']) ?></div></div>
                                </div>
                                <div class="um-id"><?= h($u['account_no'] ?: '—') ?></div>
                                <div><span class="um-pill role-<?= h($u['role']) ?>"><?= h(ucfirst($u['role'])) ?></span></div>
                                <div><span class="um-pill st-<?= strtolower($label) ?>"><?= $label ?></span></div>
                                <div><?= h(lastActive($u['last_login_at'])) ?></div>
                                <div class="um-actions">
                                <?php if ($isAdminRow): ?>
                                    <span class="um-none">Protected</span>
                                <?php else: ?>
                                    <?php if ($st === 'active' || $st !== 'pending'): ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                        <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                        <input type="hidden" name="action" value="<?= $st === 'active' ? 'deactivate' : 'activate' ?>">
                                        <button type="submit" class="um-btn" <?= $st === 'active' ? 'onclick="return confirm(\'Deactivate this account?\')"' : '' ?>><?= $st === 'active' ? 'Deactivate' : 'Activate' ?></button>
                                    </form>
                                    <?php endif; ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                        <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                        <input type="hidden" name="action" value="remove_user">
                                        <button type="submit" class="um-btn danger" onclick="return confirm('Remove this account permanently? <?= $u['role'] === 'instructor' ? 'Their classes, student lists and scores are deleted too. ' : ($u['role'] === 'student' ? 'Their enrollments and scores are deleted too. ' : '') ?>This cannot be undone.')">Remove</button>
                                    </form>
                                <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        </div>
                        <div class="um-empty" id="umEmpty">No accounts match your search.</div>
                    </div>
                </div>
              </div>
            </section>
        </div>
    </main>

</div>
<script src="script.js?v=2"></script>
<script src="settings.js"></script>
<script>
(function () {
    var search = document.getElementById('umSearch');
    var role   = document.getElementById('umRole');
    var rows   = document.querySelectorAll('#umBody .um-row');
    var count  = document.getElementById('umCount');
    var empty  = document.getElementById('umEmpty');

    function apply() {
        var q = search.value.trim().toLowerCase();
        var r = role.value;
        var shown = 0;
        rows.forEach(function (row) {
            var ok = (!q || row.dataset.search.indexOf(q) !== -1) && (!r || row.dataset.role === r);
            row.style.display = ok ? '' : 'none';
            if (ok) shown++;
        });
        count.textContent = shown + (shown === 1 ? ' account shown' : ' accounts shown');
        empty.style.display = shown ? 'none' : 'block';
    }
    search.addEventListener('input', apply);
    role.addEventListener('change', apply);
    <?php if ($flash !== ''): ?>alert(<?= json_encode($flash) ?>);<?php endif; ?>
})();

</script>

</body>
</html>
