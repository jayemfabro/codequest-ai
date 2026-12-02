<?php
declare(strict_types=1);
require dirname(__DIR__) . '/common.php';
require dirname(__DIR__) . '/supabase.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'Use POST to request a password reset.'], 405);
}
start_api_session();
require_csrf_token();
$request = request_json();
$emailInput = $request['email'] ?? null;
if (!is_string($emailInput)) {
    respond(['error' => 'Enter a valid email address.'], 422);
}
$email = strtolower(trim($emailInput));
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
    respond(['error' => 'Enter a valid email address.'], 422);
}
$redirect = trim(config_value('SUPABASE_PASSWORD_RESET_REDIRECT'));
if ($redirect === '' || filter_var($redirect, FILTER_VALIDATE_URL) === false) {
    throw new SupabaseException('Set SUPABASE_PASSWORD_RESET_REDIRECT to the approved frontend reset URL.', 503);
}
try {
    supabase_auth('/recover?redirect_to=' . rawurlencode($redirect), 'POST', ['email' => $email]);
} catch (SupabaseException $error) {
    if (!in_array($error->status(), [400, 404, 422], true)) {
        throw $error;
    }
    api_log('Password reset request was rejected by Supabase (HTTP ' . $error->status() . ').');
}
respond([
    'message' => 'If an account exists for that email, a password reset link will be sent.',
]);
