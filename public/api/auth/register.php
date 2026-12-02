<?php
declare(strict_types=1);
require dirname(__DIR__) . '/common.php';
require dirname(__DIR__) . '/supabase.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'Use POST to register.'], 405);
}
start_api_session();
require_csrf_token();
$request = request_json();
$fullNameInput = $request['fullName'] ?? null;
$usernameInput = $request['username'] ?? null;
$emailInput = $request['email'] ?? null;
$password = $request['password'] ?? null;
$confirmPassword = $request['confirmPassword'] ?? null;
if (!is_string($fullNameInput) || !is_string($usernameInput) || !is_string($emailInput)) {
    respond(['error' => 'Enter a valid name, username, and email address.'], 422);
}
$fullName = trim($fullNameInput);
$username = trim($usernameInput);
$email = strtolower(trim($emailInput));

if ($fullName === '' || strlen($fullName) > 120 || preg_match('/[\x00-\x1F\x7F]/', $fullName)) {
    respond(['error' => 'Enter a full name of up to 120 characters.'], 422);
}
if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $username)) {
    respond(['error' => 'Username must be 3â€“30 characters using letters, numbers, or underscores.'], 422);
}
if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    respond(['error' => 'Enter a valid email address.'], 422);
}
if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
    respond(['error' => 'Password must be between 12 and 72 characters.'], 422);
}
if (!is_string($confirmPassword) || !hash_equals($password, $confirmPassword)) {
    respond(['error' => 'Passwords do not match.'], 422);
}

$existing = supabase_rest(
    'profiles?select=id&username=eq.' . rawurlencode(strtolower($username)) . '&limit=1'
);
if (is_array($existing) && count($existing) > 0) {
    respond(['error' => 'That username is already taken.'], 409);
}
$existingEmail = supabase_rest(
    'profiles?select=id&email=eq.' . rawurlencode($email) . '&limit=1'
);
if (is_array($existingEmail) && count($existingEmail) > 0) {
    respond(['error' => 'An account with that email already exists.'], 409);
}

try {
    $authResult = supabase_auth('/signup', 'POST', [
        'email' => $email,
        'password' => $password,
        'data' => ['full_name' => $fullName, 'username' => strtolower($username)],
    ]);
} catch (SupabaseException $error) {
    if (in_array($error->status(), [400, 409, 422], true)) {
        respond(['error' => 'Could not create the account. Check the email and password requirements.'], 422);
    }
    throw $error;
}
// Supabase Auth can return a nested user or a top-level user object.
$user = null;

if (is_array($authResult)) {
    if (is_array($authResult['user'] ?? null)) {
        $user = $authResult['user'];
    } elseif (is_string($authResult['id'] ?? null)) {
        $user = $authResult;
    }
}

if (!is_array($user) || !is_string($user['id'] ?? null)) {
    api_log('Supabase signup returned an unexpected response structure.');
    respond(['error' => 'Could not create the account. Please try again.'], 400);
}

if (array_key_exists('identities', $user) && is_array($user['identities']) && count($user['identities']) === 0) {
    respond(['error' => 'An account with that email may already exist. Try logging in instead.'], 409);
}

try {
    initialize_student_profile($user['id'], $fullName, strtolower($username), $email);
} catch (Throwable $error) {
    try {
        $settings = supabase_settings();
        supabase_http(
            '/auth/v1/admin/users/' . rawurlencode($user['id']),
            'DELETE',
            null,
            $settings['service']
        );
    } catch (Throwable $cleanupError) {
        api_log('Could not roll back a partially registered Supabase user.');
    }
    if ($error instanceof SupabaseException && $error->providerCode() === 'username_taken') {
        respond(['error' => 'That username is already taken.'], 409);
    }
    if ($error instanceof SupabaseException && $error->providerCode() === 'email_taken') {
        respond(['error' => 'An account with that email already exists.'], 409);
    }
    throw $error;
}

$emailConfirmationRequired = !is_string($authResult['access_token'] ?? null)
    || !is_string($authResult['refresh_token'] ?? null);
if (!$emailConfirmationRequired) {
    save_student_session($authResult, [
        'display_name' => $fullName,
        'username' => strtolower($username),
    ]);
    set_remember_cookie(false);
}

respond([
    'authenticated' => !$emailConfirmationRequired,
    'emailConfirmationRequired' => $emailConfirmationRequired,
    'csrfToken' => csrf_token(),
    'user' => [
        'id' => $user['id'],
        'fullName' => $fullName,
        'username' => strtolower($username),
        'email' => $email,
    ],
]);