<?php
declare(strict_types=1);
require dirname(__DIR__) . '/common.php';
require dirname(__DIR__) . '/supabase.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'Use POST to log out.'], 405);
}
start_api_session();
require_csrf_token();
if (isset($_SESSION['access_token']) && is_string($_SESSION['access_token'])) {
    try {
        supabase_auth('/logout', 'POST', null, $_SESSION['access_token']);
    } catch (SupabaseException $error) {
        api_log('Supabase sign-out failed (HTTP ' . $error->status() . ').');
    }
}
clear_student_session();
respond(['loggedOut' => true]);
