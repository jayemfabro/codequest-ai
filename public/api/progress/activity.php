<?php
declare(strict_types=1);
require dirname(__DIR__) . '/progress_common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(['error' => 'Use GET to load coding activity.'], 405);
}
start_api_session();
$student = require_student();
respond(['activity' => student_progress_data($student)['activity']]);
