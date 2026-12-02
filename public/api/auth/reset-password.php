<?php
declare(strict_types=1);
require dirname(__DIR__) . '/common.php';
require dirname(__DIR__) . '/supabase.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'Use POST to reset the password.'], 405);
}
start_api_session();
require_csrf_token();
$request = request_json();
$tokenHash = $request['tokenHash'] ?? null;
$accessToken = $request['accessToken'] ?? null;
$refreshToken = $request['refreshToken'] ?? null;
$password = $request['password'] ?? null;
$confirmPassword = $request['confirmPassword'] ?? null;
if ((!is_string($tokenHash) || trim($tokenHash) === '')
    && (!is_string($accessToken) || trim($accessToken) === ''
        || !is_string($refreshToken) || trim($refreshToken) === '')) {
    respond(['error' => 'The reset link is invalid or has expired. Request a new one.'], 422);
}
if ((is_string($tokenHash) && strlen($tokenHash) > 2048)
    || (is_string($accessToken) && strlen($accessToken) > 4096)
    || (is_string($refreshToken) && strlen($refreshToken) > 4096)) {
    respond(['error' => 'The reset link is invalid or has expired. Request a new one.'], 422);
}
if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
    respond(['error' => 'Password must be between 12 and 72 characters.'], 422);
}
if (!is_string($confirmPassword) || !hash_equals($password, $confirmPassword)) {
    respond(['error' => 'Passwords do not match.'], 422);
}

if (is_string($tokenHash) && trim($tokenHash) !== '') {
    try {
        $verified = supabase_auth('/verify', 'POST', [
            'token_hash' => $tokenHash,
            'type' => 'recovery',
        ]);
    } catch (SupabaseException $error) {
        if (in_array($error->status(), [400, 401, 422], true)) {
            respond(['error' => 'The reset link is invalid or has expired. Request a new one.'], 422);
        }
        throw $error;
    }
} else {
    $verified = [
        'access_token' => $accessToken,
        'refresh_token' => $refreshToken,
        'expires_in' => 3600,
    ];
}
if (!is_array($verified) || !is_string($verified['access_token'] ?? null)
    || (isset($verified['user']) && !is_array($verified['user']))) {
    respond(['error' => 'The reset link is invalid or has expired. Request a new one.'], 422);
}
$updated = supabase_auth('/user', 'PUT', ['password' => $password], $verified['access_token']);
$userId = (string) ($updated['id'] ?? $verified['user']['id'] ?? '');
if ($userId === '') {
    throw new SupabaseException('Supabase did not confirm the password update.', 502);
}
$profile = profile_for_student($userId);
$verified['user'] = $updated;
save_student_session($verified, $profile);
set_remember_cookie(false);
respond([
    'authenticated' => true,
    'csrfToken' => csrf_token(),
    'user' => current_student(),
]);
