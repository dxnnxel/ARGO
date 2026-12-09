<?php
/* ==========================================================================
   grading.php - the ONE place for ARGO's grading rules.
   Included by list.php, approval.php, grades.php, groups.php and index.php
   (always AFTER require_once 'db.php').
   ========================================================================== */

const PASSING = 75;
const GRADE_SCALE = [97 => 1.00, 95 => 1.25, 92 => 1.50, 89 => 1.75, 85 => 2.00,
                     82 => 2.25, 77 => 2.50, 75 => 2.75, 70 => 3.00];

/* subject "case": [LEC %, LAB %]   (0 = lecture-only subject) */
const CASES = [0 => [100, 0], 1 => [60, 40], 2 => [40, 60], 3 => [30, 70], 4 => [50, 50]];
const CASE_TEXT = [0 => 'Lecture only (100% LEC)', 1 => 'Case 1 - 60% LEC / 40% LAB', 2 => 'Case 2 - 40% LEC / 60% LAB',
                   3 => 'Case 3 - 30% LEC / 70% LAB', 4 => 'Case 4 - 50% LEC / 50% LAB'];

/* LECTURE (100%): midterm exam 20, final exam 20, outputs 25, quizzes + long exams 15, participation 10, attendance 10 */
const LEC_W = ['midterm_exam' => 20, 'final_exam' => 20, 'activity' => 25, 'quiz' => 15, 'participation' => 10, 'attendance' => 10];
/* LABORATORY (100%): exercises/activities/reports 50, practical exam 30, attendance + class participation 20 */
const LAB_W = ['activity' => 50, 'practical_exam' => 30, 'attendance' => 20];

/* column order in the tables */
const CAT_ORDER = ['quiz', 'long_exam', 'activity', 'group', 'midterm_exam', 'final_exam', 'practical_exam'];
/* what can be added from the Add Activities dialog ('group' comes from groups.php) */
const ADDABLE = ['quiz', 'long_exam', 'activity', 'midterm_exam', 'final_exam', 'practical_exam'];
const CAT_SHORT = ['quiz' => 'QUIZ', 'long_exam' => 'LONG EXAM', 'activity' => 'ACTIVITY', 'group' => 'GROUP ACT',
                   'midterm_exam' => 'MIDTERM EXAM', 'final_exam' => 'FINAL EXAM', 'practical_exam' => 'PRACTICAL EXAM'];
const CAT_NAME  = ['quiz' => 'Quiz', 'long_exam' => 'Long Exam', 'activity' => 'Activity', 'group' => 'Group Activity',
                   'midterm_exam' => 'Midterm Exam', 'final_exam' => 'Final Exam', 'practical_exam' => 'Practical Exam'];
const CAT_PLURAL = ['quiz' => 'Quizzes', 'long_exam' => 'Long Exams', 'activity' => 'Activities', 'group' => 'Group Activities',
                    'midterm_exam' => 'Midterm Exam', 'final_exam' => 'Final Exam', 'practical_exam' => 'Practical Exam'];

/* ---------- one-time, safe-to-repeat database upgrade ---------- */
function argo_migrate(mysqli $c): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (!$c->query("SHOW COLUMNS FROM activities LIKE 'is_group'")->num_rows)
        $c->query('ALTER TABLE activities ADD COLUMN is_group TINYINT(1) NOT NULL DEFAULT 0');
    if (!$c->query("SHOW COLUMNS FROM subjects LIKE 'grading_case'")->num_rows)
        $c->query('ALTER TABLE subjects ADD COLUMN grading_case TINYINT NOT NULL DEFAULT 1');
    if (!$c->query("SHOW COLUMNS FROM activities LIKE 'component'")->num_rows)
        $c->query("ALTER TABLE activities ADD COLUMN component ENUM('lec','lab') NOT NULL DEFAULT 'lec'");
    if (!$c->query("SHOW COLUMNS FROM enrollments LIKE 'participation'")->num_rows)
        $c->query('ALTER TABLE enrollments ADD COLUMN participation DECIMAL(5,2) NULL');
    $cat = $c->query("SHOW COLUMNS FROM activities LIKE 'category'")->fetch_assoc();
    if ($cat && stripos((string) $cat['Type'], 'enum') !== false)      // ENUM -> VARCHAR so new types fit
        $c->query('ALTER TABLE activities MODIFY category VARCHAR(20) NOT NULL');
    argo_migrate_group_sets($c);
    /* old single "exam" rows -> midterm exam / final exam (does nothing when there are none) */
    $c->query("UPDATE activities SET category = 'midterm_exam' WHERE category = 'exam' AND term = 'midterm'");
    $c->query("UPDATE activities SET category = 'final_exam'   WHERE category = 'exam' AND term = 'finals'");
}
/* Group sets: every group belongs to a "set" (one arrangement of groups), and every group activity uses one set.
   A student can be in one group PER SET instead of one group per subject.
   Safe to repeat; old classes get a "Set 1" that holds their existing groups and group activities. */
function argo_migrate_group_sets(mysqli $c): void {
    try {
        $c->query('CREATE TABLE IF NOT EXISTS group_sets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            subject_id INT NOT NULL,
            name VARCHAR(80) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_group_sets_subject (subject_id)
        ) ENGINE=InnoDB');
        if (!$c->query("SHOW COLUMNS FROM class_groups LIKE 'set_id'")->num_rows)
            $c->query('ALTER TABLE class_groups ADD COLUMN set_id INT NOT NULL DEFAULT 0');
        if (!$c->query("SHOW COLUMNS FROM group_members LIKE 'set_id'")->num_rows)
            $c->query('ALTER TABLE group_members ADD COLUMN set_id INT NOT NULL DEFAULT 0');
        if (!$c->query("SHOW COLUMNS FROM activities LIKE 'group_set_id'")->num_rows)
            $c->query('ALTER TABLE activities ADD COLUMN group_set_id INT NOT NULL DEFAULT 0');

        /* old data -> "Set 1" of its subject */
        $subs = $c->query('SELECT DISTINCT subject_id FROM class_groups WHERE set_id = 0
                           UNION SELECT DISTINCT subject_id FROM activities WHERE is_group = 1 AND group_set_id = 0');
        foreach ($subs->fetch_all(MYSQLI_ASSOC) as $r) {
            $sid = (int) $r['subject_id'];
            $c->query("INSERT INTO group_sets (subject_id, name) VALUES ($sid, 'Set 1')");
            $set = (int) $c->insert_id;
            $c->query("UPDATE class_groups SET set_id = $set WHERE subject_id = $sid AND set_id = 0");
            $c->query("UPDATE activities SET group_set_id = $set WHERE subject_id = $sid AND is_group = 1 AND group_set_id = 0");
        }
        $c->query('UPDATE group_members gm JOIN class_groups g ON g.id = gm.group_id SET gm.set_id = g.set_id WHERE gm.set_id = 0');

        /* one group per subject  ->  one group per set */
        $idx = [];
        foreach ($c->query('SHOW INDEX FROM group_members')->fetch_all(MYSQLI_ASSOC) as $i) $idx[$i['Key_name']] = true;
        if (!isset($idx['one_group_per_set'])) {
            if (!isset($idx['idx_gm_subject'])) $c->query('ALTER TABLE group_members ADD INDEX idx_gm_subject (subject_id)');  // keeps any foreign key on subject_id happy
            if (isset($idx['one_group_per_subject'])) $c->query('ALTER TABLE group_members DROP INDEX one_group_per_subject');
            $c->query('ALTER TABLE group_members ADD UNIQUE one_group_per_set (set_id, user_id)');
        }
    } catch (Throwable $e) {
        error_log('ARGO group-set upgrade: ' . $e->getMessage());   // see migration.sql to run these steps by hand
    }
}
if (isset($conn) && $conn instanceof mysqli) argo_migrate($conn);

/* ---------- subject case helpers ---------- */
function subjectCase(array $subject): int {
    $k = (int) ($subject['grading_case'] ?? 1);
    return isset(CASES[$k]) ? $k : 1;
}
function hasLab(int $case): bool { return CASES[$case][1] > 0; }

/* ---------- columns ---------- */
function effCat(array $a): string {
    return ($a['category'] === 'activity' && !empty($a['is_group'])) ? 'group' : $a['category'];
}
function effComp(array $a): string {          // lecture or laboratory
    if ($a['category'] === 'practical_exam') return 'lab';
    if ($a['category'] === 'activity') return (($a['component'] ?? 'lec') === 'lab') ? 'lab' : 'lec';
    return 'lec';
}
/* Same column order and numbering everywhere (list.php, approval.php, grades.php, groups.php).
   Rows must come from: SELECT id, term, category, max_score, is_group, component FROM activities ... ORDER BY id */
function termColumns(array $acts, string $term): array {
    $cols = [];
    foreach (CAT_ORDER as $cat) {
        foreach (['lec', 'lab'] as $comp) {
            $n = 0;
            foreach ($acts as $a) {
                if ($a['term'] !== $term || effCat($a) !== $cat || effComp($a) !== $comp) continue;
                $n++;
                $cols[] = ['id' => (int) $a['id'], 'category' => $cat, 'comp' => $comp, 'group' => $cat === 'group',
                           'number' => $n, 'max' => (float) $a['max_score']];
            }
        }
    }
    return $cols;
}
/* "Lab " / "Lec " is only shown for activities of a subject that has a lab */
function colPrefix(array $c, bool $lab): string {
    return ($lab && in_array($c['category'], ['activity', 'group'], true)) ? ($c['comp'] === 'lab' ? 'LAB ' : 'LEC ') : '';
}
function colHead(array $c, bool $lab): string {            // table header, e.g. "LAB ACTIVITY 2"
    return colPrefix($c, $lab) . CAT_SHORT[$c['category']] . ' ' . $c['number'];
}
function colName(array $c, bool $lab): string {            // normal text, e.g. "Lab Activity 2"
    return ucfirst(strtolower(colPrefix($c, $lab))) . CAT_NAME[$c['category']] . ' ' . $c['number'];
}
function colGroupTitle(array $c, bool $lab): string {      // "Lab Activities"
    return ucfirst(strtolower(colPrefix($c, $lab))) . CAT_PLURAL[$c['category']];
}

/* ---------- computation ---------- */
function bucketAvg(array $cols, array $sc, callable $match): ?float {
    $t = 0; $n = 0;
    foreach ($cols as $c) {
        if (!$match($c) || !isset($sc[$c['id']])) continue;
        $t += $sc[$c['id']] / $c['max'] * 100; $n++;
    }
    return $n ? $t / $n : null;
}
function weighted(array $parts): ?float {     // [[value, weight], ...]  null values are left out
    $s = 0; $w = 0;
    foreach ($parts as [$v, $wt]) if ($v !== null) { $s += $v * $wt; $w += $wt; }
    return $w ? $s / $w : null;
}
function numOrNull($v): ?float { return ($v === null || $v === '') ? null : (float) $v; }

function hasCols(array $cols, callable $match): bool {     // did the instructor add at least one such activity?
    foreach ($cols as $c) if ($match($c)) return true;
    return false;
}

/* Only what the instructor added is computed: a missing exam / quiz / lab bucket is simply left out and the
   remaining weights are re-balanced by weighted(). $final = true is the whole-semester grade. */
function lecScore(array $cols, array $sc, $att, $part, bool $final = false): ?float {
    if ($final && !hasCols($cols, fn($c) => $c['comp'] === 'lec')) return null;   // no lecture items added -> no lecture part
    $mid = bucketAvg($cols, $sc, fn($c) => $c['category'] === 'midterm_exam');
    $fin = bucketAvg($cols, $sc, fn($c) => $c['category'] === 'final_exam');
    return weighted([
        [$mid, LEC_W['midterm_exam']],
        [$fin, LEC_W['final_exam']],
        [bucketAvg($cols, $sc, fn($c) => in_array($c['category'], ['activity', 'group'], true) && $c['comp'] === 'lec'), LEC_W['activity']],
        [bucketAvg($cols, $sc, fn($c) => in_array($c['category'], ['quiz', 'long_exam'], true)), LEC_W['quiz']],
        [numOrNull($part), LEC_W['participation']],
        [numOrNull($att),  LEC_W['attendance']],
    ]);
}
function labScore(array $cols, array $sc, $att, $part, bool $final = false): ?float {
    if ($final && !hasCols($cols, fn($c) => $c['comp'] === 'lab')) return null;   // no lab items added -> no lab part
    $prac = bucketAvg($cols, $sc, fn($c) => $c['category'] === 'practical_exam');
    $ap = array_filter([numOrNull($att), numOrNull($part)], fn($x) => $x !== null);
    return weighted([
        [bucketAvg($cols, $sc, fn($c) => in_array($c['category'], ['activity', 'group'], true) && $c['comp'] === 'lab'), LAB_W['activity']],
        [$prac, LAB_W['practical_exam']],
        [$ap ? array_sum($ap) / count($ap) : null, LAB_W['attendance']],
    ]);
}
/* percentage for the given columns.
   $final = true  -> the whole-semester grade. It is complete once EVERY activity / quiz / exam the instructor
                     added has a score for the student. Anything never added (or deleted) is not required and
                     is left out of the computation. Nothing added yet -> null.
   $final = false -> a partial / initial grade from whatever is recorded (used for the midterm column). */
function gradePercent(int $case, array $cols, array $sc, $att, $part, bool $final): ?float {
    [$lecP, $labP] = CASES[$case];
    if ($final) {
        if (!$cols) return null;
        foreach ($cols as $c) if (!isset($sc[$c['id']])) return null;   // an added item still has no score
    }
    $lec = $lecP ? lecScore($cols, $sc, $att, $part, $final) : null;
    $lab = $labP ? labScore($cols, $sc, $att, $part, $final) : null;
    return weighted([[$lec, $lecP], [$lab, $labP]]);
}
/* true when the instructor added at least one activity/exam and this student has no score on one of them yet */
function isIncomplete(array $cols, array $sc): bool {
    foreach ($cols as $c) if (!isset($sc[$c['id']])) return true;
    return false;
}
function gradeEq(?float $pct): ?float {
    if ($pct === null) return null;
    foreach (GRADE_SCALE as $min => $eq) if ($pct >= $min) return $eq;
    return 5.00;
}
