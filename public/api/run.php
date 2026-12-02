<?php
declare(strict_types=1);
require __DIR__ . '/common.php';
require __DIR__ . '/supabase.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'Use POST to run code.'], 405);
}
start_api_session();
require_csrf_token();
$student = require_student();
$request = request_json();
$challengeId = $request['challengeId'] ?? '';
$code = $request['code'] ?? null;
$language = selected_option($request['language'] ?? null, array_keys(online_compiler_ids()), 'language');
$submit = $request['submit'] ?? false;
if (!is_bool($submit)) {
    respond(['error' => 'Choose whether to submit this solution.'], 422);
}
$submissionId = $request['submissionId'] ?? null;
if ($submit && (!is_string($submissionId)
    || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $submissionId))) {
    respond(['error' => 'Refresh the page before submitting this solution.'], 422);
}
if (!is_string($challengeId) || !preg_match('/^[a-f0-9]{24}$/', $challengeId)) {
    respond(['error' => 'Invalid challenge identifier. Generate a new challenge and try again.'], 404);
}
if (!isset($_SESSION['challenges'][$challengeId])) {
    $recovered = recover_challenge_from_file($challengeId);
    if ($recovered === null) {
        respond(['error' => 'Challenge session expired. Generate a new challenge and try again.'], 404);
    }
    $_SESSION['challenges'][$challengeId] = $recovered;
}
if (!is_string($code) || trim($code) === '' || strlen($code) > 50000) {
    respond(['error' => 'Enter code under 50 KB before running it.'], 422);
}
$_SESSION['run_times'] = array_values(array_filter(
    $_SESSION['run_times'] ?? [],
    static fn (int $time): bool => $time > time() - 60
));
$challenge = $_SESSION['challenges'][$challengeId];
if (!isset($challenge['testCases']) || !is_array($challenge['testCases'])
    || count($challenge['testCases']) < 1 || count($challenge['testCases']) > 32) {
    respond(['error' => 'This challenge has an invalid number of test cases. Generate a new challenge and try again.'], 422);
}
$tests = [];
$testDataBytes = 0;
foreach ($challenge['testCases'] as $test) {
    if (!is_array($test) || !is_string($test['input'] ?? null)
        || !is_string($test['expectedOutput'] ?? null) || !is_bool($test['hidden'] ?? null)) {
        respond(['error' => 'This challenge contains an invalid test case. Generate a new challenge and try again.'], 422);
    }
    if (strlen($test['input']) > 5 * 1024 * 1024 || strlen($test['expectedOutput']) > 64 * 1024) {
        respond(['error' => 'A challenge test case exceeds OnlineCompiler.io size limits. Generate a new challenge and try again.'], 422);
    }
    $testDataBytes += strlen($test['input']) + strlen($test['expectedOutput']);
    $tests[] = [
        'input' => $test['input'],
        'expected_output' => $test['expectedOutput'],
        'hidden' => $test['hidden'],
    ];
}
if ($testDataBytes > 32 * 1024 * 1024) {
    respond(['error' => 'The challenge test data exceeds OnlineCompiler.io size limits. Generate a new challenge and try again.'], 422);
}
try {
    $settings = online_compiler_settings();
    if (count($_SESSION['run_times']) + count($tests) > 60) {
        respond(['error' => 'Code execution is temporarily rate-limited. Try again in a minute.'], 429);
    }
    array_push($_SESSION['run_times'], ...array_fill(0, count($tests), time()));

    $providerResult = call_online_compiler([
        'compiler' => online_compiler_ids()[$language],
        'code' => $code,
        'tests' => $tests,
        'time_limit' => 2,
        'memory_limit' => 512,
        'checker' => 'trim',
        'scoring' => 'percent',
        'stop_on_failure' => false,
    ], $settings);
    $providerTests = $providerResult['tests'] ?? null;
    if (!is_array($providerTests) || count($providerTests) !== count($challenge['testCases'])
        || !is_string($providerResult['verdict'] ?? null)) {
        api_log('OnlineCompiler.io returned an incomplete test result.');
        throw new OnlineCompilerException('OnlineCompiler.io returned an incomplete test result. Try again.', 502);
    }

    $results = [];
    $passedCount = 0;
    $totalRuntime = 0.0;
    $compileError = is_string($providerResult['compile_error'] ?? null) ? $providerResult['compile_error'] : '';
    $statusLabels = [
        'accepted' => 'Accepted',
        'wrong_answer' => 'Wrong Answer',
        'compilation_error' => 'Compilation Error',
        'time_limit_exceeded' => 'Time Limit Exceeded',
        'memory_limit_exceeded' => 'Memory Limit Exceeded',
        'output_limit_exceeded' => 'Output Limit Exceeded',
        'runtime_error' => 'Runtime Error',
        'internal_error' => 'Execution Service Error',
    ];
    foreach ($challenge['testCases'] as $index => $test) {
        $providerTest = $providerTests[$index] ?? null;
        if (!is_array($providerTest) || !is_string($providerTest['verdict'] ?? null)) {
            api_log('OnlineCompiler.io returned an invalid per-test verdict.');
            throw new OnlineCompilerException('OnlineCompiler.io returned an invalid test result. Try again.', 502);
        }

        $verdict = $providerTest['verdict'];
        $status = $statusLabels[$verdict] ?? 'Execution Failed';
        if ($verdict === 'skipped') {
            $status = $compileError !== ''
                ? 'Not Run (compilation failed)'
                : (($providerResult['verdict'] ?? '') === 'incomplete' ? 'Not Run (service busy)' : 'Not Run');
        }
        $passed = $verdict === 'accepted';
        if ($passed) {
            $passedCount++;
        }
        $runtime = is_string($providerTest['time'] ?? null) || is_numeric($providerTest['time'] ?? null)
            ? (string) $providerTest['time']
            : null;
        if ($runtime !== null && !($test['hidden'] ?? false)) {
            $totalRuntime += (float) $runtime;
        }
        $public = !($test['hidden'] ?? false);
        $actual = is_string($providerTest['output'] ?? null) ? $providerTest['output'] : '';
        $errorOutput = is_string($providerTest['error'] ?? null) ? $providerTest['error'] : '';
        if ($errorOutput === '' && ($verdict === 'compilation_error' || $status === 'Not Run (compilation failed)')) {
            $errorOutput = $compileError;
        }
        $results[] = [
            'number' => $index + 1,
            'hidden' => !$public,
            'passed' => $passed,
            'status' => $status,
            'input' => $public ? $test['input'] : null,
            'expectedOutput' => $public ? $test['expectedOutput'] : null,
            'actualOutput' => $public ? $actual : null,
            'error' => $public && $errorOutput !== '' ? $errorOutput : null,
            'runtimeSeconds' => $public ? $runtime : null,
        ];
    }
    $allPassed = $providerResult['verdict'] === 'accepted'
        && $passedCount === count($results)
        && count($results) === count($challenge['testCases']);
    $_SESSION['last_run'][$challengeId] = [
        'passed' => $passedCount,
        'total' => count($results),
        'allPassed' => $allPassed,
        'runtimeSeconds' => round($totalRuntime, 3),
        'publicFailures' => array_values(array_map(
            static fn (array $result): array => [
                'number' => $result['number'],
                'status' => $result['status'],
                'input' => $result['input'],
                'expectedOutput' => $result['expectedOutput'],
                'actualOutput' => $result['actualOutput'],
                'error' => $result['error'],
            ],
            array_filter($results, static fn (array $result): bool => !$result['hidden'] && !$result['passed'])
        )),
    ];
    $submission = $submit
        ? record_student_submission($student, $challenge, $language, $code, $_SESSION['last_run'][$challengeId], $submissionId)
        : null;
    $response = [
        'passed' => $passedCount,
        'total' => count($results),
        'allPassed' => $allPassed,
        'runtimeSeconds' => round($totalRuntime, 3),
        'results' => $results,
    ];
    if ($submission !== null) {
        $response['xpEarned'] = (int) ($submission['xpEarned'] ?? 0);
        $response['newCompletion'] = ($submission['newCompletion'] ?? false) === true;
        $response['currentLevel'] = (int) ($submission['currentLevel'] ?? 1);
    }
    respond($response);
} catch (OnlineCompilerException $error) {
    api_log('Code execution failed (HTTP ' . $error->httpStatus() . ').');
    respond(['error' => safe_api_error($error->getMessage())], $error->httpStatus());
} catch (SupabaseException $error) {
    api_log('Supabase error during submission (HTTP ' . $error->status() . ').');
    respond(['error' => safe_api_error($error->getMessage())], $error->status());
} catch (Throwable $error) {
    api_log(sprintf('Code execution failed (%s at %s:%d).', get_class($error), basename($error->getFile()), $error->getLine()));
    respond(['error' => 'Code execution failed unexpectedly. Check the PHP server logs and try again.'], 500);
}
