<?php
/* Saves the logged-in user's theme. Called by settings.js when the dark-mode switch is clicked. */
session_start();
require_once 'db.php';
require_once 'theme.php';

if (empty($_SESSION['user_id']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    exit('forbidden');
}
$theme = ($_POST['theme'] ?? '') === 'dark' ? 'dark' : 'light';
themeEnsureColumn($conn);
$uid = (int) $_SESSION['user_id'];
$st = $conn->prepare('UPDATE users SET theme = ? WHERE id = ?');
$st->bind_param('si', $theme, $uid);
$st->execute();
$_SESSION['theme'] = $theme;
echo 'ok';
