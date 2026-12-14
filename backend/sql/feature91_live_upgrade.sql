-- feature/91 schema update from main at 47add6b.
-- Select the live Synk application database before importing this file.
-- Requires the existing Management officer schema with can_check_evaluations.

CREATE TABLE IF NOT EXISTS tbl_management_student_permits (
    college_id INT UNSIGNED NOT NULL,
    organization_id INT UNSIGNED NOT NULL,
    ay_id INT UNSIGNED NOT NULL,
    semester TINYINT UNSIGNED NOT NULL,
    exam_term ENUM('MIDTERM','FINAL') NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    program_id INT UNSIGNED NOT NULL,
    year_level TINYINT UNSIGNED NOT NULL,
    section_id INT UNSIGNED NOT NULL,
    section_label VARCHAR(255) NOT NULL,
    course_label VARCHAR(255) NOT NULL,
    released_by INT NOT NULL,
    released_by_name VARCHAR(255) NOT NULL,
    released_at DATETIME NOT NULL,
    returned_by INT NULL,
    returned_by_name VARCHAR(255) NULL,
    returned_at DATETIME NULL,
    PRIMARY KEY (college_id,organization_id,ay_id,semester,exam_term,student_id),
    KEY ix_management_permit_section (college_id,organization_id,ay_id,semester,exam_term,section_id),
    KEY ix_management_permit_student (student_id),
    KEY ix_management_permit_ay (ay_id),
    CONSTRAINT fk_management_permit_org FOREIGN KEY (college_id,organization_id)
        REFERENCES tbl_management_organizations (college_id,organization_id) ON DELETE RESTRICT,
    CONSTRAINT fk_management_permit_student FOREIGN KEY (student_id)
        REFERENCES tbl_student_management (student_id) ON DELETE RESTRICT,
    CONSTRAINT fk_management_permit_ay FOREIGN KEY (ay_id)
        REFERENCES tbl_academic_years (ay_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @synk_officer_ddl = IF(
  NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='tbl_management_officers' AND COLUMN_NAME='can_manage_permits'),
  'ALTER TABLE tbl_management_officers ADD COLUMN can_manage_permits TINYINT(1) NOT NULL DEFAULT 0 AFTER can_check_evaluations',
  'DO 0');
PREPARE synk_officer_stmt FROM @synk_officer_ddl;
EXECUTE synk_officer_stmt;
DEALLOCATE PREPARE synk_officer_stmt;
