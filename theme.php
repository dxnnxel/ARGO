<?php
/* ==========================================================================
   theme.php - each user's own theme (light / dark), saved in their account.
   Include AFTER session_start() and db.php, then print the head script:
       <?php require_once 'theme.php'; echo themeHead($conn); ?>
   The users.theme column is created automatically the first time.
   ========================================================================== */
function themeEnsureColumn(mysqli $c): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!$c->query("SHOW COLUMNS FROM users LIKE 'theme'")->num_rows)
            $c->query("ALTER TABLE users ADD COLUMN theme VARCHAR(5) NOT NULL DEFAULT 'light'");
    } catch (Throwable $e) { error_log('ARGO theme column: ' . $e->getMessage()); }
}
/* 'dark' | 'light' for the logged-in user, or null when nobody is logged in */
function userTheme(mysqli $c): ?string {
    if (empty($_SESSION['user_id'])) return null;
    if (isset($_SESSION['theme'])) return $_SESSION['theme'];          // remembered for this login
    themeEnsureColumn($c);
    $t = 'light';
    try {
        $st = $c->prepare('SELECT theme FROM users WHERE id = ?');
        $uid = (int) $_SESSION['user_id'];
        $st->bind_param('i', $uid);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        if (($row['theme'] ?? '') === 'dark') $t = 'dark';
    } catch (Throwable $e) { error_log('ARGO theme read: ' . $e->getMessage()); }
    return $_SESSION['theme'] = $t;
}
/* tiny script for <head>: applies the saved theme before the page paints (no white flash) */
function themeHead(mysqli $c): string {
    $t = userTheme($c);
    $js = $t === null
        ? "document.documentElement.classList.toggle('dark', localStorage.getItem('argo_theme') === 'dark');"   // login page: this browser's choice
        : "document.documentElement.classList.toggle('dark', " . ($t === 'dark' ? 'true' : 'false') . ");";
    return '<script>try{' . $js . '}catch(e){}</script>';
}
