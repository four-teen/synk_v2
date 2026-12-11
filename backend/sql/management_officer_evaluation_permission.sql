-- Run in the Management database after Student Officers has been installed.
SET @synk_officer_evaluation_ddl = IF(
  NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='tbl_management_officers' AND COLUMN_NAME='can_check_evaluations'),
  'ALTER TABLE tbl_management_officers ADD COLUMN can_check_evaluations TINYINT(1) NOT NULL DEFAULT 0 AFTER can_manage_exemptions',
  'DO 0');
PREPARE synk_officer_evaluation_stmt FROM @synk_officer_evaluation_ddl;
EXECUTE synk_officer_evaluation_stmt;
DEALLOCATE PREPARE synk_officer_evaluation_stmt;
