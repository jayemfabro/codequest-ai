<?php
declare(strict_types=1);
require dirname(__DIR__) . '/common.php';
require dirname(__DIR__) . '/supabase.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'Use POST to log in.'], 405);
}
start_api_session();
require_csrf_token();
$request = request_json();
$emailInput = $request['email'] ?? null;
$password = $request['password'] ?? null;
$remember = ($request['rememberMe'] ?? false) === true;
if (!is_string($emailInput) || !is_string($password)) {
    respond(['error' => 'Enter a valid email and password.'], 422);
}
$email = strtolower(trim($emailInput));
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || $password === '') {
    respond(['error' => 'Enter a valid email and password.'], 422);
}
check_login_rate_limit();

try {
    $authResult = supabase_auth('/token?grant_type=password', 'POST', [
        'email' => $email,
        'password' => $password,
    ]);
} catch (SupabaseException $error) {
    if (in_array($error->status(), [400, 401, 422], true)) {
        check_login_rate_limit(true);
        respond(['error' => 'Email or password is incorrect.'], 401);
    }
    throw $error;
}
if (!is_array($authResult) || !is_string($authResult['access_token'] ?? null)
    || !is_string($authResult['refresh_token'] ?? null) || !is_array($authResult['user'] ?? null)) {
    check_login_rate_limit(true);
    respond(['error' => 'Email or password is incorrect.'], 401);
}

$profile = profile_for_student((string) $authResult['user']['id']);
save_student_session($authResult, $profile);
set_remember_cookie($remember);
check_login_rate_limit(false, true);
respond([
    'authenticated' => true,
    'csrfToken' => csrf_token(),
    'user' => current_student(),
]);
