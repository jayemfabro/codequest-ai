<?php
declare(strict_types=1);
require dirname(__DIR__) . '/common.php';
require dirname(__DIR__) . '/supabase.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(['error' => 'Use GET to inspect the current session.'], 405);
}
start_api_session();
$student = current_student();
if ($student !== null) {
    refresh_student_session();
    $student = current_student();
}
respond([
    'authenticated' => $student !== null,
    'csrfToken' => csrf_token(),
    'user' => $student,
]);
