<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require __DIR__.'/../db.php';
$sql = file_get_contents(__DIR__.'/../sql/management_student_permits.sql');
if ($sql === false) throw new RuntimeException('The Management permit setup is unavailable.');
$conn->query($sql);
echo "Management permit tracking is ready.\n";
