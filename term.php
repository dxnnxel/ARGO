<?php
/* ==========================================================================
   term.php - the CURRENT semester / school year.
   The administrator sets it in Admin Dashboard > Academic term (stored in the
   database table app_settings), so nobody edits code. Every class whose
   semester or school year differs from it is ARCHIVED automatically.
   Include AFTER db.php. Until an administrator saves a term, the defaults below are used.
   ========================================================================== */
const TERM_DEFAULT_SEMESTER    = '2nd Semester';
const TERM_DEFAULT_SCHOOL_YEAR = '2025-2026';

const SEMESTER_RANK = ['1st Semester' => 1, '2nd Semester' => 2, 'Summer' => 3];

function termEnsureTable(mysqli $c): void {
    $c->query("CREATE TABLE IF NOT EXISTS app_settings (
        setting_key   VARCHAR(50) PRIMARY KEY,
        setting_value VARCHAR(100) NOT NULL,
        updated_at    DATETIME NOT NULL,
        updated_by    INT NULL
    )");
}
function saveTerm(mysqli $c, string $semester, string $schoolYear, int $by): void {
    termEnsureTable($c);
    $now = date('Y-m-d H:i:s');
    $st = $c->prepare('INSERT INTO app_settings (setting_key, setting_value, updated_at, updated_by) VALUES (?,?,?,?)
                       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)');
    foreach (['current_semester' => $semester, 'current_school_year' => $schoolYear] as $k => $v) {
        $st->bind_param('sssi', $k, $v, $now, $by);
        $st->execute();
    }
}

$__sem = TERM_DEFAULT_SEMESTER;
$__sy  = TERM_DEFAULT_SCHOOL_YEAR;
if (isset($conn) && $conn instanceof mysqli) {
    try {
        termEnsureTable($conn);
        $res = $conn->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('current_semester','current_school_year')");
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $r) {
            if ($r['setting_key'] === 'current_semester' && isset(SEMESTER_RANK[$r['setting_value']])) $__sem = $r['setting_value'];
            if ($r['setting_key'] === 'current_school_year' && preg_match('/^\d{4}-\d{4}$/', $r['setting_value'])) $__sy = $r['setting_value'];
        }
    } catch (Throwable $e) { error_log('ARGO term settings: ' . $e->getMessage()); }
}
define('CURRENT_SEMESTER', $__sem);
define('CURRENT_SCHOOL_YEAR', $__sy);
unset($__sem, $__sy);

/* SQL condition that is true for a subject of an earlier / other term. $a = alias of the subjects table.
   Old rows with no semester or school year saved are never archived. */
function archivedCond(string $a = 's'): string {
    $sem = "'" . addslashes(CURRENT_SEMESTER) . "'";
    $sy  = "'" . addslashes(CURRENT_SCHOOL_YEAR) . "'";
    return "(TRIM(COALESCE($a.semester,'')) <> '' AND TRIM(COALESCE($a.school_year,'')) <> ''"
         . " AND (TRIM($a.semester) <> $sem OR TRIM($a.school_year) <> $sy))";
}
/* Same rule for a subject row that is already loaded */
function isArchivedRow(array $s): bool {
    $sem = trim((string) ($s['semester'] ?? ''));
    $sy  = trim((string) ($s['school_year'] ?? ''));
    return $sem !== '' && $sy !== '' && ($sem !== CURRENT_SEMESTER || $sy !== CURRENT_SCHOOL_YEAR);
}
function termLabel(string $sem, string $sy): string { return trim($sem) . ' · ' . trim($sy); }
