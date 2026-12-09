<?php
/* Recent-activity log for the instructor dashboard.
   Usage from any page that already has $conn:
       require_once 'activity_log.php';
       log_activity($conn, $subjectId, 'Quiz 2 scores updated', $_SESSION['user_id']);
*/
function ensure_activity_log(mysqli $conn): void {
    static $done = false;
    if ($done) return;
    $conn->query("CREATE TABLE IF NOT EXISTS activity_log (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        subject_id BIGINT NOT NULL,
        user_id    INT NULL,
        message    VARCHAR(255) NOT NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_subject_time (subject_id, created_at)
    )");
    $done = true;
}

function log_activity(mysqli $conn, int $subjectId, string $message, ?int $userId = null): void {
    ensure_activity_log($conn);
    $now = date('Y-m-d H:i:s');   // PHP time, so it matches timeAgo() on the dashboard
    $msg = mb_substr($message, 0, 255);
    $st  = $conn->prepare('INSERT INTO activity_log (subject_id, user_id, message, created_at) VALUES (?,?,?,?)');
    $st->bind_param('iiss', $subjectId, $userId, $msg, $now);
    $st->execute();
}

if (isset($conn) && $conn instanceof mysqli) ensure_activity_log($conn);
