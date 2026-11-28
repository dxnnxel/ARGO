<?php
session_start();

if (!isset($_SESSION["user_id"]) || ($_SESSION["user_role"] ?? "") !== "administrator") {
    header("Location: login.php");
    exit;
}

$adminName = $_SESSION["user_name"] ?? "Admin";
$initials = "";
foreach (preg_split('/\s+/', trim($adminName)) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}
$initials = substr($initials, 0, 2);

/* Placeholder data - replace with database query (e.g. SELECT ... FROM activity_logs ORDER BY created_at DESC) */
$activity = [
    ["icon" => "fa-file-alt",   "tone" => "green",  "title" => "Grade submission approved",     "desc" => "Harvey Leen approved grades for BSCS-2B · DCIT 25",   "time" => "12 minutes ago"],
    ["icon" => "fa-user",       "tone" => "blue",   "title" => "New instructor account created", "desc" => "Admin created an account for Prof. Elena Flores",    "time" => "1 hour ago"],
    ["icon" => "fa-file-alt",   "tone" => "green",  "title" => "Final grades submitted",         "desc" => "Prof. Miguel Hugo submitted 38 student records",      "time" => "3 hours ago"],
    ["icon" => "fa-shield-alt", "tone" => "amber",  "title" => "Account access restored",        "desc" => "Student account 240100118 was reactivated",           "time" => "Yesterday, 4:15 PM"],
    ["icon" => "fa-heartbeat",  "tone" => "purple", "title" => "System backup completed",        "desc" => "Automated academic records backup finished successfully", "time" => "Yesterday, 2:00 AM"],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Activity Logs</title>
    <link rel="stylesheet" href="argo.css?v=2"/>
    <link rel="stylesheet" href="responsive.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        /* argo.css makes <body> a flex container, so make the shell fill the width */
        .admin-shell { width:100%; flex:1 1 auto; }
        .admin-main { flex:1 1 0; min-width:0; }

        #activity-logs { background:#fff; border:1px solid #dcebe3; border-radius:16px; overflow:hidden; width:100%; }
        #activity-logs * { box-sizing:border-box; }
        #activity-logs .al-head { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; padding:22px 24px; border-bottom:1px solid #e6efe9; }
        #activity-logs .al-head h3 { margin:0; font-size:16px; color:#1b2e25; }
        #activity-logs .al-head p { margin:4px 0 0; font-size:12px; color:#6b8076; }
        #activity-logs .al-export { display:inline-flex; align-items:center; gap:10px; padding:10px 16px; background:#fff; border:1px solid #cfe0d6; border-radius:8px; font-size:12px; font-weight:500; color:#1f5d3f; text-decoration:none; }
        #activity-logs .al-export:hover { background:#edf5f0; }
        #activity-logs .al-export:focus-visible { outline:2px solid #2a6b4c; outline-offset:2px; }

        #activity-logs .al-list { list-style:none; margin:0; padding:0 24px; }
        #activity-logs .al-item { display:flex; align-items:center; gap:16px; padding:20px 0; border-bottom:1px solid #e6efe9; }
        #activity-logs .al-item:last-child { border-bottom:0; }
        #activity-logs .al-icon { width:34px; height:34px; flex:0 0 34px; display:grid; place-items:center; border-radius:8px; font-size:13px; }
        #activity-logs .tone-green  { background:#e3f1e9; color:#246b4d; }
        #activity-logs .tone-blue   { background:#e8eefb; color:#3b62b5; }
        #activity-logs .tone-amber  { background:#fdf0dc; color:#c07a12; }
        #activity-logs .tone-purple { background:#efe8fa; color:#6b4bb0; }
        #activity-logs .al-text { flex:1; min-width:0; }
        #activity-logs .al-title { font-size:12px; font-weight:600; color:#1b2e25; }
        #activity-logs .al-desc { font-size:11px; color:#6b8076; margin-top:4px; }
        #activity-logs .al-time { font-size:11px; color:#7b8f85; white-space:nowrap; }

        @media (max-width:600px) {
            #activity-logs .al-item { align-items:flex-start; flex-wrap:wrap; }
            #activity-logs .al-time { width:100%; padding-left:50px; }
        }
    </style>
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
                <a href="admin_dashboard.php">
                    <i class="fas fa-users"></i>
                    <span>User Management</span>
                </a>
            </li>
            <li>
                <a href="activity_logs.php" class="active">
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
                    <h2>Activity Logs</h2>
                    <p>Review important actions and system events.</p>
                </div>
                <a href="add_account.php" class="btn-primary"><i class="fas fa-plus"></i> Add account</a>
            </header>

            <section id="activity-logs">
                <div class="al-head">
                    <div>
                        <h3>System activity</h3>
                        <p>Audit trail for user and academic record actions</p>
                    </div>
                    <a href="export_logs.php" class="al-export"><i class="fas fa-download"></i> Export log</a>
                </div>

                <ul class="al-list">
                    <?php foreach ($activity as $a): ?>
                        <li class="al-item">
                            <div class="al-icon tone-<?= htmlspecialchars($a["tone"]) ?>"><i class="fas <?= htmlspecialchars($a["icon"]) ?>"></i></div>
                            <div class="al-text">
                                <div class="al-title"><?= htmlspecialchars($a["title"]) ?></div>
                                <div class="al-desc"><?= htmlspecialchars($a["desc"]) ?></div>
                            </div>
                            <div class="al-time"><?= htmlspecialchars($a["time"]) ?></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        </div>
    </main>

</div>
</body>
</html>
