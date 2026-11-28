<?php
session_start();

if (!isset($_SESSION["user_id"]) || ($_SESSION["user_role"] ?? "") !== "administrator") {
    header("Location: login.php");
    exit;
}

$adminName = $_SESSION["user_name"] ?? "Admin";

function make_initials(string $name): string {
    $out = "";
    foreach (preg_split('/\s+/', trim($name)) as $part) {
        $out .= strtoupper(substr($part, 0, 1));
    }
    return substr($out, 0, 2);
}
$initials = make_initials($adminName);

/* Placeholder data - replace with database query (e.g. SELECT ... FROM users) */
$users = [
    ["id" => 1, "name" => "Rome Batumbakal", "email" => "rome.batumbakal@cvsu.edu.ph", "account_id" => "240112345", "role" => "Student",     "status" => "Active",   "last_active" => "Today, 9:42 AM"],
    ["id" => 2, "name" => "Abegail Turgo",   "email" => "abegail.turgo@cvsu.edu.ph",   "account_id" => "240100111", "role" => "Student",     "status" => "Active",   "last_active" => "Today, 8:15 AM"],
    ["id" => 3, "name" => "Prof. Miguel Hugo", "email" => "miguel.hugo@cvsu.edu.ph",   "account_id" => "FAC-0018",  "role" => "Instructor",  "status" => "Active",   "last_active" => "Yesterday, 4:20 PM"],
    ["id" => 4, "name" => "Prof. Elena Flores", "email" => "elena.flores@cvsu.edu.ph", "account_id" => "FAC-0024",  "role" => "Instructor",  "status" => "Active",   "last_active" => "Yesterday, 2:08 PM"],
    ["id" => 5, "name" => "Harvey Leen",     "email" => "harvey.leen@cvsu.edu.ph",     "account_id" => "COORD-004", "role" => "Coordinator", "status" => "Active",   "last_active" => "May 31, 2026"],
    ["id" => 6, "name" => "Rencel Galoso",   "email" => "rencel.galoso@cvsu.edu.ph",   "account_id" => "240100118", "role" => "Student",     "status" => "Inactive", "last_active" => "May 28, 2026"],
];
$roles = ["Student", "Instructor", "Coordinator"];

$stats = [
    ["icon" => "fa-users",          "tone" => "green", "label" => "Total Accounts",     "value" => "1,284",  "note" => "+24 this semester"],
    ["icon" => "fa-graduation-cap", "tone" => "green", "label" => "Active Instructors", "value" => "48",     "note" => "12 departments"],
    ["icon" => "fa-clipboard-list", "tone" => "amber", "label" => "Pending Approvals",  "value" => "18",     "note" => "5 need attention"],
    ["icon" => "fa-heartbeat",      "tone" => "green", "label" => "System Status",      "value" => "Online", "note" => "All services operational"],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Dashboard</title>
    <link rel="stylesheet" href="argo.css"/>
    <link rel="stylesheet" href="responsive.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">       
</head>
<body>
<div class="admin-shell">

    <!-- sidebar -->
    <div class="sidebar">
        <div class="brand">
            <div class="sidebar-logo">
                <img class="logo" src="images/cvsulogo.png" alt="CvSU logo">
            </div>
            <div class="sys-title-card">
                <div class="sys-title">A.R.G.O</div>
                <div class="sys-description">Academic Record Grades Organizer</div>
            </div>
        </div>

        <div class="student_card">
            <div class="student_info">
                <div class="initial"><?= htmlspecialchars($initials) ?></div>
                <span><?= htmlspecialchars($adminName) ?></span>
            </div>
            <small>System Administrator</small>
        </div>

        <ul class="menu">
            <li class="menu-label">Administration</li>
            <li>
                <a href="admin_dashboard.php" class="active">
                    <i class="fas fa-th-large"></i>
                    <span>User Management</span>
                </a>
            </li>
            <li>
                <a href="activity_logs.php">
                    <i class="fas fa-history"></i>
                    <span>Activity Logs</span>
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

    <!-- main content -->
    <main class="admin-main">
        <div class="topbar">
            <div class="topbar-left">
                <img src="images/cvsulogo.png" alt="CvSU logo">
                <h1 class="topbar-title">Admin Dashboard</h1>
            </div>
            <div class="topbar-right">
                <div class="topbar-user">
                    <div class="topbar-avatar"><i class="far fa-user"></i></div>
                    <div class="topbar-name">
                        <?= htmlspecialchars($adminName) ?>
                        <span class="topbar-role">Administrator</span>
                    </div>
                </div>
                <button type="button" class="bell" aria-label="Notifications">
                    <i class="far fa-bell"></i><span class="badge-dot"></span>
                </button>
            </div>
        </div>

        <div class="admin-content">
            <header class="page-head">
                <div>
                    <div class="crumb">ADMINISTRATION</div>
                    <h2>System Overview</h2>
                    <p>Monitor users, records, and portal activity.</p>
                </div>
                <a href="add_account.php" class="btn-primary"><i class="fas fa-plus"></i> Add account</a>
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
                        <div class="portal-top">
                            <div class="icon-box tone-green"><i class="fas fa-graduation-cap"></i></div>
                            <small>STUDENT VIEW</small>
                        </div>
                        <h4>Student Portal</h4>
                        <p>Review the student dashboard, enrolled subjects, and detailed grade reports.</p>
                        <a href="student.php">Open Student Portal <i class="fas fa-arrow-right"></i></a>
                    </div>
                    <div class="portal-card">
                        <div class="portal-top">
                            <div class="icon-box tone-blue"><i class="fas fa-file-alt"></i></div>
                            <small>FACULTY VIEW</small>
                        </div>
                        <h4>Instructor Portal</h4>
                        <p>Inspect class rosters, grading tables, submissions, and attendance tools.</p>
                        <a href="index.php">Open Instructor Portal <i class="fas fa-arrow-right"></i></a>
                    </div>
                    <div class="portal-card">
                        <div class="portal-top">
                            <div class="icon-box tone-amber"><i class="fas fa-shield-alt"></i></div>
                            <small>COORDINATOR VIEW</small>
                        </div>
                        <h4>Coordinator Portal</h4>
                        <p>Check submission queues, grade review workflows, and approval actions.</p>
                        <a href="coordinator.php">Open Coordinator Portal <i class="fas fa-arrow-right"></i></a>
                    </div>
                </div>
            </section>

            <!-- stats -->
            <section class="stat-grid">
                <?php foreach ($stats as $s): ?>
                    <div class="card stat">
                        <div class="icon-box tone-<?= $s["tone"] ?>"><i class="fas <?= $s["icon"] ?>"></i></div>
                        <div>
                            <div class="label"><?= htmlspecialchars($s["label"]) ?></div>
                            <div class="value"><?= htmlspecialchars($s["value"]) ?></div>
                            <div class="note"><?= htmlspecialchars($s["note"]) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </section>

            <!-- user management -->
            <section id="user-management">
                <div class="um-top">
                    <h3>User management</h3>
                    <p>Manage access and roles across the E-Grade System.</p>
                </div>
                <div class="um-toolbar">
                    <div class="um-search">
                        <i class="fas fa-search"></i>
                        <input type="search" id="umSearch" placeholder="Search by name, email, or ID" aria-label="Search accounts">
                    </div>
                    <select id="umRole" aria-label="Filter by role">
                        <option value="">All roles</option>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= strtolower($r) ?>"><?= $r ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="um-count" id="umCount"><?= count($users) ?> accounts shown</span>
                </div>

                <div class="um-scroll">
                    <div class="um-grid">
                        <div class="um-row um-head">
                            <div>User</div><div>Account ID</div><div>Role</div><div>Status</div><div>Last active</div><div>Action</div>
                        </div>
                        <div id="umBody">
                        <?php foreach ($users as $u):
                            $isActive = $u["status"] === "Active"; ?>
                            <div class="um-row" data-role="<?= strtolower($u["role"]) ?>"
                                 data-search="<?= htmlspecialchars(strtolower($u["name"] . " " . $u["email"] . " " . $u["account_id"])) ?>">
                                <div class="um-user">
                                    <div class="um-avatar"><?= htmlspecialchars(make_initials($u["name"])) ?></div>
                                    <div>
                                        <div class="um-name"><?= htmlspecialchars($u["name"]) ?></div>
                                        <div class="um-email"><?= htmlspecialchars($u["email"]) ?></div>
                                    </div>
                                </div>
                                <div class="um-id"><?= htmlspecialchars($u["account_id"]) ?></div>
                                <div><span class="um-pill role-<?= strtolower($u["role"]) ?>"><?= htmlspecialchars($u["role"]) ?></span></div>
                                <div><span class="um-pill st-<?= strtolower($u["status"]) ?>"><?= htmlspecialchars($u["status"]) ?></span></div>
                                <div><?= htmlspecialchars($u["last_active"]) ?></div>
                                <div>
                                    <form method="post" action="toggle_account.php">
                                        <input type="hidden" name="id" value="<?= (int)$u["id"] ?>">
                                        <input type="hidden" name="action" value="<?= $isActive ? "deactivate" : "activate" ?>">
                                        <button type="submit" class="um-btn"
                                            <?= $isActive ? 'onclick="return confirm(\'Deactivate this account?\')"' : '' ?>>
                                            <?= $isActive ? "Deactivate" : "Activate" ?>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        </div>
                        <div class="um-empty" id="umEmpty">No accounts match your search.</div>
                    </div>
                </div>
            </section>
        </div>
    </main>

</div>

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
})();
</script>
</body>
</html>
