<?php
/* Tables for submitting grades. Included by list.php, coordinator.php and approval.php.
   Every statement skips itself if the table or column is already there. */
$conn->query('CREATE TABLE IF NOT EXISTS submissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    subject_id INT NOT NULL,
    instructor_id INT NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT "pending",      -- pending | approved | returned
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    remarks TEXT NULL
) ENGINE=InnoDB AUTO_INCREMENT=100001');

/* type: "full" = the whole class list, "late" = one or more students sent after the class was approved */
if (!$conn->query("SHOW COLUMNS FROM submissions LIKE 'type'")->num_rows)
    $conn->query('ALTER TABLE submissions ADD COLUMN type VARCHAR(10) NOT NULL DEFAULT "full"');

/* which students a late submission is about */
$conn->query('CREATE TABLE IF NOT EXISTS submission_students (
    submission_id INT NOT NULL,
    user_id INT NOT NULL,
    PRIMARY KEY (submission_id, user_id)
) ENGINE=InnoDB');
