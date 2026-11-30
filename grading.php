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
    /* old single "exam" rows -> midterm exam / final exam (does nothing when there are none) */
    $c->query("UPDATE activities SET category = 'midterm_exam' WHERE category = 'exam' AND term = 'midterm'");
    $c->query("UPDATE activities SET category = 'final_exam'   WHERE category = 'exam' AND term = 'finals'");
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

function lecScore(array $cols, array $sc, $att, $part, bool $needExams): ?float {
    $mid = bucketAvg($cols, $sc, fn($c) => $c['category'] === 'midterm_exam');
    $fin = bucketAvg($cols, $sc, fn($c) => $c['category'] === 'final_exam');
    if ($needExams && ($mid === null || $fin === null)) return null;
    return weighted([
        [$mid, LEC_W['midterm_exam']],
        [$fin, LEC_W['final_exam']],
        [bucketAvg($cols, $sc, fn($c) => in_array($c['category'], ['activity', 'group'], true) && $c['comp'] === 'lec'), LEC_W['activity']],
        [bucketAvg($cols, $sc, fn($c) => in_array($c['category'], ['quiz', 'long_exam'], true)), LEC_W['quiz']],
        [numOrNull($part), LEC_W['participation']],
        [numOrNull($att),  LEC_W['attendance']],
    ]);
}
function labScore(array $cols, array $sc, $att, $part, bool $needExams): ?float {
    $prac = bucketAvg($cols, $sc, fn($c) => $c['category'] === 'practical_exam');
    if ($needExams && $prac === null) return null;
    $ap = array_filter([numOrNull($att), numOrNull($part)], fn($x) => $x !== null);
    return weighted([
        [bucketAvg($cols, $sc, fn($c) => in_array($c['category'], ['activity', 'group'], true) && $c['comp'] === 'lab'), LAB_W['activity']],
        [$prac, LAB_W['practical_exam']],
        [$ap ? array_sum($ap) / count($ap) : null, LAB_W['attendance']],
    ]);
}
/* percentage for the given columns.
   $final = true  -> the whole-semester grade: every exam that the subject needs must have a score,
                     otherwise null (not complete yet).
   $final = false -> a partial / initial grade from whatever is recorded (used for the midterm column). */
function gradePercent(int $case, array $cols, array $sc, $att, $part, bool $final): ?float {
    [$lecP, $labP] = CASES[$case];
    $lec = $lecP ? lecScore($cols, $sc, $att, $part, $final) : null;
    $lab = $labP ? labScore($cols, $sc, $att, $part, $final) : null;
    if ($final) {
        if (($lecP && $lec === null) || ($labP && $lab === null)) return null;
    }
    return weighted([[$lec, $lecP], [$lab, $labP]]);
}
function gradeEq(?float $pct): ?float {
    if ($pct === null) return null;
    foreach (GRADE_SCALE as $min => $eq) if ($pct >= $min) return $eq;
    return 5.00;
}
