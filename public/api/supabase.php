<?php
declare(strict_types=1);

final class SupabaseException extends RuntimeException
{
    public function __construct(string $message, private int $status = 502, private string $providerCode = '')
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function providerCode(): string
    {
        return $this->providerCode;
    }
}

function supabase_settings(): array
{
    $url = rtrim(trim(config_value('SUPABASE_URL')), '/');
    $anonKey = trim(config_value('SUPABASE_ANON_KEY'));
    $serviceKey = trim(config_value('SUPABASE_SERVICE_ROLE_KEY'));
    if ($url === '' || $anonKey === '' || $serviceKey === '') {
        throw new SupabaseException(
            'Authentication is not configured. Set SUPABASE_URL, SUPABASE_ANON_KEY, and SUPABASE_SERVICE_ROLE_KEY for PHP.',
            503
        );
    }
    if (filter_var($url, FILTER_VALIDATE_URL) === false
        || !in_array((string) parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
        throw new SupabaseException('The Supabase URL is invalid.', 503);
    }
    return ['url' => $url, 'anon' => $anonKey, 'service' => $serviceKey];
}

function supabase_http(
    string $path,
    string $method,
    ?array $payload = null,
    ?string $apiKey = null,
    ?string $bearer = null,
    ?string $prefer = null
): mixed {
    $settings = supabase_settings();

    if (!function_exists('curl_init')) {
        throw new SupabaseException('The PHP cURL extension is required for authentication and progress.', 503);
    }

    $requestApiKey = $apiKey ?? $settings['anon'];

    if ($requestApiKey === '') {
        throw new SupabaseException('The Supabase API key is missing.', 503);
    }

    $handle = curl_init($settings['url'] . $path);

    if ($handle === false) {
        throw new SupabaseException('Could not initialize the Supabase request.', 500);
    }

    // Supabase publishable and secret keys belong in the apikey header.
    $headers = [
        'Accept: application/json',
        'apikey: ' . $requestApiKey,
    ];

    // Only actual user access tokens belong in Authorization.
    if ($bearer !== null && $bearer !== '') {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }

    if ($payload !== null) {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($body === false) {
            curl_close($handle);
            throw new SupabaseException('Could not encode the Supabase request.', 500);
        }

        $headers[] = 'Content-Type: application/json';
    } else {
        $body = null;
    }

    if ($prefer !== null) {
        $headers[] = 'Prefer: ' . $prefer;
    }

    $configured = curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
    ]);

    if ($body !== null) {
        $configured = $configured && curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
    }

    if (!$configured) {
        curl_close($handle);
        throw new SupabaseException('Could not configure the Supabase request.', 500);
    }

    $responseBody = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($handle);
    curl_close($handle);

    if ($responseBody === false) {
        api_log('Supabase transport failure (cURL error ' . $curlError . ').');
        throw new SupabaseException('Could not reach Supabase. Check the server configuration and network.', 502);
    }

    if ($status === 204 || trim($responseBody) === '') {
        if ($status >= 200 && $status < 300) {
            return null;
        }

        throw new SupabaseException('Supabase returned an empty error response (HTTP ' . $status . ').', 502);
    }

    $decoded = json_decode($responseBody, true);

    if ($status < 200 || $status >= 300) {
        $providerCode = is_array($decoded) && is_string($decoded['code'] ?? null)
            ? $decoded['code']
            : '';

        $providerMessage = '';

        if (is_array($decoded)) {
            foreach (['msg', 'message', 'error_description', 'error'] as $field) {
                if (is_string($decoded[$field] ?? null)) {
                    $providerMessage = $decoded[$field];
                    break;
                }
            }
        }

        $safeMessage = safe_api_error(
            $providerMessage !== '' ? $providerMessage : 'Supabase request failed.'
        );

        api_log(sprintf(
            'Supabase HTTP failure: method=%s path=%s status=%d provider_code=%s message=%s',
            $method,
            $path,
            $status,
            $providerCode !== '' ? $providerCode : 'none',
            $safeMessage
        ));

        throw new SupabaseException($safeMessage, $status, $providerCode);
    }

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new SupabaseException('Supabase returned an invalid response.', 502);
    }

    return $decoded;
}

function supabase_auth(
    string $path,
    string $method,
    ?array $payload = null,
    ?string $accessToken = null
): mixed {
    $settings = supabase_settings();

    return supabase_http(
        '/auth/v1' . $path,
        $method,
        $payload,
        $settings['anon'],
        $accessToken
    );
}

function supabase_rest(
    string $path,
    string $method = 'GET',
    ?array $payload = null,
    ?string $prefer = null
): mixed {
    $settings = supabase_settings();

    return supabase_http(
        '/rest/v1/' . ltrim($path, '/'),
        $method,
        $payload,
        $settings['service'],
        null,
        $prefer
    );
}
function supabase_rpc(string $name, array $payload): mixed
{
    return supabase_rest('rpc/' . rawurlencode($name), 'POST', $payload);
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function require_csrf_token(): void
{
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($provided) || !is_string($expected) || $expected === '' || !hash_equals($expected, $provided)) {
        respond(['error' => 'Your session token expired. Refresh the page and try again.'], 403);
    }
}

function current_student(): ?array
{
    $student = $_SESSION['student'] ?? null;
    return is_array($student) && is_string($student['id'] ?? null) ? $student : null;
}

function require_student(): array
{
    $student = current_student();
    if ($student === null) {
        respond(['error' => 'Please log in to continue.'], 401);
    }
    refresh_student_session();
    return current_student() ?? respond(['error' => 'Please log in again.'], 401);
}

function refresh_student_session(): void
{
    $student = current_student();
    if ($student === null || !isset($_SESSION['refresh_token'], $_SESSION['expires_at'])
        || (int) $_SESSION['expires_at'] > time() + 60) {
        return;
    }
    try {
        $result = supabase_auth('/token?grant_type=refresh_token', 'POST', [
            'refresh_token' => $_SESSION['refresh_token'],
        ]);
        if (!is_array($result) || !is_string($result['access_token'] ?? null)
            || !is_string($result['refresh_token'] ?? null)) {
            throw new SupabaseException('Supabase could not refresh this session.', 401);
        }
        $_SESSION['access_token'] = $result['access_token'];
        $_SESSION['refresh_token'] = $result['refresh_token'];
        $_SESSION['expires_at'] = time() + max(60, (int) ($result['expires_in'] ?? 3600));
    } catch (SupabaseException $error) {
        api_log('Supabase session refresh failed (HTTP ' . $error->status() . ').');
        clear_student_session();
        respond(['error' => 'Your session expired. Please log in again.'], 401);
    }
}

function clear_student_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'] ?: '/',
            'domain' => $params['domain'],
            'secure' => (bool) $params['secure'],
            'httponly' => (bool) $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}

function save_student_session(array $authResult, array $profile): void
{
    $user = $authResult['user'] ?? null;
    if (!is_array($user) || !is_string($user['id'] ?? null)) {
        throw new SupabaseException('Supabase did not return a valid user.', 502);
    }
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Could not secure the authenticated session.');
    }
    $metadata = is_array($user['user_metadata'] ?? null) ? $user['user_metadata'] : [];
    $_SESSION['student'] = [
        'id' => $user['id'],
        'email' => is_string($user['email'] ?? null) ? $user['email'] : '',
        'fullName' => is_string($profile['display_name'] ?? null)
            ? $profile['display_name']
            : (string) ($metadata['full_name'] ?? ''),
        'username' => is_string($profile['username'] ?? null)
            ? $profile['username']
            : (string) ($metadata['username'] ?? ''),
    ];
    if (is_string($authResult['access_token'] ?? null) && is_string($authResult['refresh_token'] ?? null)) {
        $_SESSION['access_token'] = $authResult['access_token'];
        $_SESSION['refresh_token'] = $authResult['refresh_token'];
        $_SESSION['expires_at'] = time() + max(60, (int) ($authResult['expires_in'] ?? 3600));
    }
    csrf_token();
}

function set_remember_cookie(bool $remember): void
{
    $params = session_get_cookie_params();
    setcookie(session_name(), session_id(), [
        'expires' => $remember ? time() + 30 * 86400 : 0,
        'path' => $params['path'] ?: '/',
        'domain' => $params['domain'],
        'secure' => (bool) $params['secure'],
        'httponly' => (bool) $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
}

function check_login_rate_limit(bool $failed = false, bool $clear = false): void
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'codequest-login-' . hash('sha256', $ip) . '.json';
    $handle = @fopen($path, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Login rate limiting is unavailable.');
    }
    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Login rate limiting is unavailable.');
        }
        $raw = stream_get_contents($handle);
        $attempts = json_decode($raw === false ? '[]' : $raw, true);
        $attempts = is_array($attempts) ? $attempts : [];
        $attempts = array_values(array_filter(
            $attempts,
            static fn (mixed $timestamp): bool => is_int($timestamp) && $timestamp > time() - 900
        ));
        if (count($attempts) >= 20) {
            respond(['error' => 'Too many login attempts. Please wait 15 minutes and try again.'], 429);
        }
        if ($clear) {
            $attempts = [];
        } elseif ($failed) {
            $attempts[] = time();
        }
        rewind($handle);
        ftruncate($handle, 0);
        $written = fwrite($handle, json_encode($attempts));
        if ($written === false || !fflush($handle)) {
            throw new RuntimeException('Login rate limiting could not be saved.');
        }
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function profile_for_student(string $userId): array
{
    $rows = supabase_rest(
        'profiles?select=id,display_name,username&id=eq.' . rawurlencode($userId) . '&limit=1'
    );
    if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
        throw new SupabaseException('Student profile was not found.', 404);
    }
    return $rows[0];
}

function initialize_student_profile(string $userId, string $fullName, string $username, string $email): void
{
    try {
        supabase_rpc('initialize_student_profile', [
            'p_user_id' => $userId,
            'p_full_name' => $fullName,
            'p_username' => $username,
            'p_email' => $email,
        ]);
    } catch (SupabaseException $error) {
        if ($error->providerCode() === '23505'
            && str_contains(strtolower($error->getMessage()), 'profiles_username_lower_uidx')) {
            throw new SupabaseException('That username is already taken.', 409, 'username_taken');
        }
        if ($error->providerCode() === '23505'
            && str_contains(strtolower($error->getMessage()), 'profiles_email_lower_uidx')) {
            throw new SupabaseException('An account with that email already exists.', 409, 'email_taken');
        }
        throw $error;
    }
}

function store_challenge(array $challenge): string
{
    $difficulty = (string) ($challenge['difficulty'] ?? '');
    $databaseDifficulty = [
        'Easy' => 'Easy',
        'Medium' => 'Medium',
        'Hard' => 'Hard',
        'Beginner' => 'Beginner',
        'Intermediate' => 'Intermediate',
        'Expert' => 'Expert',
    ][$difficulty] ?? 'Easy';
    $examples = is_array($challenge['examples'] ?? null) ? $challenge['examples'] : [];
    $rows = supabase_rest('challenges', 'POST', [[
        'title' => (string) ($challenge['title'] ?? 'Coding challenge'),
        'difficulty' => $databaseDifficulty,
        'topic' => (string) ($challenge['topic'] ?? 'General'),
        'language' => (string) ($challenge['language'] ?? 'JavaScript'),
        'description' => (string) ($challenge['description'] ?? ''),
        'public_examples' => $examples,
        'award_key' => (string) ($challenge['awardKey'] ?? ''),
    ]], 'return=representation');
    if (!is_array($rows) || !isset($rows[0]['id']) || !is_string($rows[0]['id'])) {
        throw new SupabaseException('Could not save the challenge.', 502);
    }
    $challengeId = $rows[0]['id'];
    $testCases = $challenge['testCases'] ?? null;
    if (!is_array($testCases) || count($testCases) < 1) {
        throw new SupabaseException('The challenge does not contain valid tests.', 422);
    }
    $testRows = [];
    foreach ($testCases as $test) {
        if (!is_array($test) || !is_string($test['input'] ?? null)
            || !is_string($test['expectedOutput'] ?? null) || !is_bool($test['hidden'] ?? null)) {
            throw new SupabaseException('The challenge contains an invalid test case.', 422);
        }
        $testRows[] = [
            'challenge_id' => $challengeId,
            'input' => $test['input'],
            'expected_output' => $test['expectedOutput'],
            'is_hidden' => $test['hidden'],
        ];
    }
    supabase_rest('challenge_test_cases', 'POST', $testRows, 'return=minimal');
    return $challengeId;
}

function record_student_submission(
    array $student,
    array $challenge,
    string $language,
    string $code,
    array $run,
    string $submissionId
): array {
    if (!is_string($challenge['databaseId'] ?? null)) {
        throw new SupabaseException('This challenge is not saved. Generate a new challenge and try again.', 409);
    }
    $isPassed = ($run['allPassed'] ?? false) === true;
    $result = supabase_rpc('record_student_submission', [
        'p_user_id' => $student['id'],
        'p_challenge_id' => $challenge['databaseId'],
        'p_language' => $language,
        'p_submitted_code' => $code,
        'p_verdict' => $isPassed ? 'passed' : 'failed',
        'p_passed_tests' => (int) ($run['passed'] ?? 0),
        'p_total_tests' => (int) ($run['total'] ?? 0),
        'p_runtime_ms' => (int) round(((float) ($run['runtimeSeconds'] ?? 0)) * 1000),
        'p_client_submission_id' => $submissionId,
    ]);
    if (!is_array($result)) {
        throw new SupabaseException('Could not save the submission.', 502);
    }
    return $result;
}