<?php
declare(strict_types=1);

ob_start();

function api_log(string $message): void
{
    $endpoint = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'unknown'));
    error_log(sprintf('[CodeQuest API][%s] %s', $endpoint !== '' ? $endpoint : 'unknown', $message));
}

function safe_api_error(string $message): string
{
    foreach (['GEMINI_API_KEY', 'ONLINECOMPILER_API_KEY', 'SUPABASE_ANON_KEY', 'SUPABASE_SERVICE_ROLE_KEY'] as $name) {
        $secret = config_value($name);
        if ($secret !== '') {
            $message = str_replace($secret, '[redacted]', $message);
            $message = str_replace(rawurlencode($secret), '[redacted]', $message);
            $message = str_replace(urlencode($secret), '[redacted]', $message);
        }
    }
    $message = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $message) ?? '';
    return substr(trim($message), 0, 500);
}

function respond(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (array_key_exists('error', $body)) {
        $payload = ['success' => false, 'error' => (string) $body['error']];
    } else {
        $payload = ['success' => true, 'data' => $body];
    }
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        http_response_code(500);
        $json = '{"success":false,"error":"The server could not encode its response."}';
    }
    echo $json;
    exit;
}

ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    api_log(sprintf('PHP warning [%d] at %s:%d', $severity, basename($file), $line));
    throw new ErrorException('An unexpected server error occurred.', 0, $severity, $file, $line);
});
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error === null || !in_array($error['type'], [
        E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR,
    ], true)) {
        return;
    }
    api_log(sprintf('Fatal PHP error [%d] at %s:%d', $error['type'], basename($error['file']), $error['line']));
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo '{"success":false,"error":"The server encountered an unexpected error. Check the PHP server logs."}';
});
set_exception_handler(static function (Throwable $error): void {
    api_log(sprintf('Uncaught %s at %s:%d', get_class($error), basename($error->getFile()), $error->getLine()));
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo '{"success":false,"error":"The server encountered an unexpected error. Check the PHP server logs."}';
});

function start_api_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string) (30 * 86400));
        session_set_cookie_params([
            'path' => '/',
            'httponly' => true,
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function config_value(string $key, string $default = ''): string
{
    $value = getenv($key);
    if ($value !== false && $value !== '') {
        return $value;
    }

    static $fileValues = null;
    if ($fileValues === null) {
        $fileValues = [];
        $file = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
        if (is_file($file) && !is_readable($file)) {
            api_log('Project .env file exists but is not readable by PHP.');
        } elseif (is_file($file)) {
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines === false) {
                api_log('Could not read the project .env file.');
            }
            foreach ($lines ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$name, $content] = explode('=', $line, 2);
                $content = trim($content);
                if (strlen($content) >= 2
                    && (($content[0] === '"' && $content[strlen($content) - 1] === '"')
                        || ($content[0] === "'" && $content[strlen($content) - 1] === "'"))) {
                    $content = substr($content, 1, -1);
                }
                $fileValues[trim($name)] = $content;
            }
        }
    }

    return $fileValues[$key] ?? $default;
}

final class GeminiApiException extends RuntimeException
{
    public function __construct(string $message, private int $httpStatus = 502)
    {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
}

function gemini_request_definition(array $payload, string $model): array
{
    $requestBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($requestBody === false) {
        throw new GeminiApiException('The Gemini request could not be encoded.', 500);
    }

    return [
        'url' => 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode(trim($model)) . ':generateContent',
        'body' => $requestBody,
    ];
}

function gemini_api_request(array $payload, int $timeout): array
{
    $apiKey = trim(config_value('GEMINI_API_KEY'));
    if ($apiKey === '') {
        throw new GeminiApiException('Gemini is not configured. Set GEMINI_API_KEY in the PHP environment or .env file.', 503);
    }
    if (str_contains($apiKey, "\r") || str_contains($apiKey, "\n")) {
        throw new GeminiApiException('GEMINI_API_KEY contains invalid characters.', 503);
    }
    if (!function_exists('curl_init')) {
        throw new GeminiApiException('The PHP cURL extension is required for Gemini requests.', 503);
    }

    $model = trim(config_value('GEMINI_MODEL'));
    if ($model === '') {
        $model = 'gemini-3.1-flash-lite';
    }
    $request = gemini_request_definition($payload, $model);
    $handle = curl_init($request['url']);
    if ($handle === false) {
        throw new GeminiApiException('Could not initialize the Gemini request.', 500);
    }
    $configured = curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $request['body'],
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'x-goog-api-key: ' . $apiKey,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => max(1, min($timeout, 55)),
    ]);
    if (!$configured) {
        curl_close($handle);
        throw new GeminiApiException('Could not configure the Gemini request.', 500);
    }

    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $curlErrorNumber = curl_errno($handle);
    curl_close($handle);
    if ($body === false) {
        api_log('Gemini transport failure (cURL error ' . $curlErrorNumber . ').');
        $timedOut = $curlErrorNumber === CURLE_OPERATION_TIMEDOUT;
        throw new GeminiApiException(
            $timedOut ? 'Gemini took too long to respond. Try again.' : 'Could not reach Gemini. Check the network and try again.',
            $timedOut ? 504 : 502
        );
    }

    $response = json_decode($body, true);
    if ($status < 200 || $status >= 300) {
        $providerMessage = is_array($response) && is_array($response['error'] ?? null)
            && is_string($response['error']['message'] ?? null)
                ? safe_api_error($response['error']['message'])
                : '';
        api_log('Gemini returned HTTP ' . $status
            . ($providerMessage !== '' ? ': ' . $providerMessage : ' without a readable provider error.'));
        $detail = $providerMessage !== '' ? ' Details: ' . $providerMessage : '';
        if ($status === 401 || $status === 403) {
            throw new GeminiApiException('Gemini rejected the configured API key or project access. Verify GEMINI_API_KEY.' . $detail, 502);
        }
        if ($status === 404) {
            throw new GeminiApiException('Gemini model "' . $model . '" was not found or is unavailable. Verify GEMINI_MODEL.' . $detail, 502);
        }
        if ($status === 429) {
            throw new GeminiApiException('Gemini is rate-limiting requests. Try again shortly.' . $detail, 503);
        }
        if ($status >= 500) {
            throw new GeminiApiException('Gemini is temporarily unavailable. Try again shortly.' . $detail, 503);
        }
        throw new GeminiApiException('Gemini rejected the request (HTTP ' . $status . '). Check the model and request format.' . $detail, 502);
    }
    if (!is_array($response)) {
        api_log('Gemini returned an empty or invalid JSON response.');
        throw new GeminiApiException('Gemini returned an invalid response. Try again.', 502);
    }
    return $response;
}

function request_json(): array
{
    $maxBytes = 1024 * 1024;
    $contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
    if ($contentLength !== false && $contentLength !== null && $contentLength > $maxBytes) {
        respond(['error' => 'Request body is too large.'], 413);
    }
    $body = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($body === false) {
        respond(['error' => 'Could not read the request body.'], 400);
    }
    if (strlen($body) > $maxBytes) {
        respond(['error' => 'Request body is too large.'], 413);
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
        respond(['error' => 'Request body must be valid JSON.'], 400);
    }
    return $decoded;
}

function selected_option(mixed $value, array $allowed, string $label): string
{
    if (!is_string($value) || !in_array($value, $allowed, true)) {
        respond(['error' => "Choose a valid {$label}."], 422);
    }
    return $value;
}

function online_compiler_ids(): array
{
    return [
        'JavaScript' => 'nodejs-24',
        'TypeScript' => 'typescript-deno',
        'Python' => 'python-3.14',
        'Java' => 'openjdk-25',
        'C++' => 'g++-15',
        'C' => 'gcc-15',
        'C#' => 'dotnet-csharp-10',
        'Go' => 'go-1.26',
        'Rust' => 'rust-1.93',
        'PHP' => 'php-8.5',
        'Ruby' => 'ruby-4.0',
        'Kotlin' => 'kotlin-2.4',
        'Swift' => 'swift-6.4',
        'SQL' => 'sqlite-3',
        'Bash' => 'bash-5.2',
        'Dart' => 'dart-3.13',
        'R' => 'r-4.6',
    ];
}

function starter_code(string $challengeKey): array
{
    $bodies = [
        'sum' => [
            'JavaScript' => "const fs = require('fs');\nconst values = fs.readFileSync(0, 'utf8').trim().split(/\\s+/).map(Number);\nconst [a, b] = values;\n// Print the sum of a and b.\n",
            'TypeScript' => "import * as fs from 'fs';\nconst values = fs.readFileSync(0, 'utf8').trim().split(/\\s+/).map(Number);\nconst [a, b] = values;\n// Print the sum of a and b.\n",
            'Python' => "import sys\nvalues = list(map(int, sys.stdin.read().split()))\na, b = values\n# Print the sum of a and b.\n",
            'Java' => "import java.util.*;\npublic class Main {\n  public static void main(String[] args) {\n    Scanner in = new Scanner(System.in);\n    long a = in.nextLong();\n    long b = in.nextLong();\n    // Print the sum of a and b.\n  }\n}\n",
            'C++' => "#include <iostream>\nusing namespace std;\nint main() {\n  long long a, b;\n  cin >> a >> b;\n  // Print the sum of a and b.\n  return 0;\n}\n",
            'C' => "#include <stdio.h>\nint main(void) {\n  long long a, b;\n  scanf(\"%lld %lld\", &a, &b);\n  // Print the sum of a and b.\n  return 0;\n}\n",
        ],
        'reverse' => [
            'JavaScript' => "const fs = require('fs');\nconst text = fs.readFileSync(0, 'utf8').replace(/[\\r\\n]+$/, '');\n// Print the characters of text in reverse order.\n",
            'TypeScript' => "import * as fs from 'fs';\nconst text = fs.readFileSync(0, 'utf8').replace(/[\\r\\n]+$/, '');\n// Print the characters of text in reverse order.\n",
            'Python' => "import sys\ntext = sys.stdin.read().rstrip('\\r\\n')\n# Print the characters of text in reverse order.\n",
            'Java' => "import java.io.*;\npublic class Main {\n  public static void main(String[] args) throws Exception {\n    String text = new BufferedReader(new InputStreamReader(System.in)).readLine();\n    if (text == null) text = \"\";\n    // Print the characters of text in reverse order.\n  }\n}\n",
            'C++' => "#include <iostream>\n#include <string>\n#include <algorithm>\nusing namespace std;\nint main() {\n  string text; getline(cin, text);\n  // Reverse text and print it.\n  return 0;\n}\n",
            'C' => "#include <stdio.h>\n#include <string.h>\nint main(void) {\n  char text[10001];\n  if (!fgets(text, sizeof(text), stdin)) text[0] = '\\0';\n  text[strcspn(text, \"\\r\\n\")] = '\\0';\n  // Print text in reverse order.\n  return 0;\n}\n",
        ],
        'vowels' => [
            'JavaScript' => "const fs = require('fs');\nconst text = fs.readFileSync(0, 'utf8').replace(/[\\r\\n]+$/, '');\n// Count a, e, i, o, and u (case-insensitive), then print the count.\n",
            'TypeScript' => "import * as fs from 'fs';\nconst text = fs.readFileSync(0, 'utf8').replace(/[\\r\\n]+$/, '');\n// Count a, e, i, o, and u (case-insensitive), then print the count.\n",
            'Python' => "import sys\ntext = sys.stdin.read().rstrip('\\r\\n')\n# Count a, e, i, o, and u (case-insensitive), then print the count.\n",
            'Java' => "import java.io.*;\npublic class Main {\n  public static void main(String[] args) throws Exception {\n    String text = new BufferedReader(new InputStreamReader(System.in)).readLine();\n    if (text == null) text = \"\";\n    // Count a, e, i, o, and u (case-insensitive), then print the count.\n  }\n}\n",
            'C++' => "#include <iostream>\n#include <string>\nusing namespace std;\nint main() {\n  string text; getline(cin, text);\n  // Count a, e, i, o, and u (case-insensitive), then print the count.\n  return 0;\n}\n",
            'C' => "#include <stdio.h>\n#include <ctype.h>\nint main(void) {\n  char text[10001];\n  if (!fgets(text, sizeof(text), stdin)) text[0] = '\\0';\n  // Count a, e, i, o, and u (case-insensitive), then print the count.\n  return 0;\n}\n",
        ],
    ];
    return array_replace(blank_starter_code(), $bodies[$challengeKey] ?? []);
}

function blank_starter_code(): array
{
    return [
        'JavaScript' => "const fs = require('fs');\nconst input = fs.readFileSync(0, 'utf8');\n// TODO: Parse input, solve the problem, and print the result.\n",
        'TypeScript' => "import * as fs from 'fs';\nconst input = fs.readFileSync(0, 'utf8');\n// TODO: Parse input, solve the problem, and print the result.\n",
        'Python' => "import sys\ninput_data = sys.stdin.read()\n# TODO: Parse input, solve the problem, and print the result.\n",
        'Java' => "import java.util.Scanner;\npublic class Main {\n  public static void main(String[] args) {\n    Scanner scanner = new Scanner(System.in);\n    // TODO: Parse input, solve the problem, and print the result.\n  }\n}\n",
        'C++' => "#include <iostream>\nint main() {\n  // TODO: Parse input, solve the problem, and print the result.\n  return 0;\n}\n",
        'C' => "#include <stdio.h>\nint main(void) {\n  // TODO: Parse input, solve the problem, and print the result.\n  return 0;\n}\n",
        'C#' => "using System;\nclass Program {\n    static void Main() {\n        string input = Console.In.ReadToEnd();\n        // TODO: Parse input, solve the problem, and print the result.\n    }\n}\n",
        'Go' => "package main\nimport \"fmt\"\nfunc main() {\n    var input string\n    fmt.Scan(&input)\n    // TODO: Solve the problem and print the result.\n}\n",
        'Rust' => "use std::io::{self, Read};\nfn main() {\n    let mut input = String::new();\n    io::stdin().read_to_string(&mut input).unwrap();\n    // TODO: Solve the problem and print the result.\n}\n",
        'PHP' => "<?php\n\$input = trim(stream_get_contents(STDIN));\n// TODO: Parse input, solve the problem, and print the result.\n",
        'Ruby' => "input = STDIN.read\n# TODO: Parse input, solve the problem, and print the result.\n",
        'Kotlin' => "fun main() {\n    val input = System.`in`.bufferedReader().readText()\n    // TODO: Parse input, solve the problem, and print the result.\n}\n",
        'Swift' => "import Foundation\nlet input = String(data: FileHandle.standardInput.readDataToEndOfFile(), encoding: .utf8) ?? \"\"\n// TODO: Parse input, solve the problem, and print the result.\n",
        'SQL' => "-- SQLite 3\n-- TODO: Write your SQL query here.\n",
        'Bash' => "#!/usr/bin/env bash\ninput=$(cat)\n# TODO: Parse input, solve the problem, and print the result.\n",
        'Dart' => "import 'dart:io';\nvoid main() {\n  final input = stdin.readAsStringSync();\n  // TODO: Parse input, solve the problem, and print the result.\n}\n",
        'R' => "input <- readLines(file('stdin'), warn = FALSE)\n# TODO: Parse input, solve the problem, and print the result.\n",
    ];
}

function challenge_templates(): array
{
    return [
        [
            'key' => 'sum',
            'title' => 'Add Two Integers',
            'difficulty' => 'Easy',
            'topic' => 'Math and Logic',
            'description' => 'Read two integers and print their sum. The integers may be negative, zero, or positive.',
            'instructions' => 'Read exactly two integers from standard input, separated by whitespace. Print their sum as one integer.',
            'inputFormat' => 'Two integers a and b, separated by whitespace.',
            'outputFormat' => 'One integer: a + b.',
            'constraints' => ['-1,000,000,000 <= a, b <= 1,000,000,000'],
            'examples' => [['input' => "8 -3\n", 'output' => "5\n", 'explanation' => '8 + (-3) = 5.']],
            'hints' => ['How can you read two values from standard input?', 'Store both values using a type that can represent negative numbers.', 'Add the two values and print the result.'],
            'testCases' => [
                ['input' => "8 -3\n", 'expectedOutput' => "5\n", 'hidden' => false],
                ['input' => "0 0\n", 'expectedOutput' => "0\n", 'hidden' => false],
                ['input' => "-12 -9\n", 'expectedOutput' => "-21\n", 'hidden' => true],
                ['input' => "1000000000 1000000000\n", 'expectedOutput' => "2000000000\n", 'hidden' => true],
                ['input' => "47 53\n", 'expectedOutput' => "100\n", 'hidden' => true],
            ],
        ],
        [
            'key' => 'reverse',
            'title' => 'Reverse the Text',
            'difficulty' => 'Easy',
            'topic' => 'Strings',
            'description' => 'Given one line of text, print its characters in reverse order. Spaces are part of the text.',
            'instructions' => 'Read the entire first line (which may be empty) and print its characters from last to first.',
            'inputFormat' => 'One line of text.',
            'outputFormat' => 'The input line in reverse order.',
            'constraints' => ['The line contains at most 10,000 ASCII characters.'],
            'examples' => [['input' => "code quest\n", 'output' => "tseuq edoc\n", 'explanation' => 'The order of every character, including the space, is reversed.']],
            'hints' => ['Think about what it means to read characters from the end.', 'A loop can start at the last index and move toward zero.', 'Build or print a new string using the characters in reverse index order.'],
            'testCases' => [
                ['input' => "code quest\n", 'expectedOutput' => "tseuq edoc\n", 'hidden' => false],
                ['input' => "a\n", 'expectedOutput' => "a\n", 'hidden' => false],
                ['input' => "\n", 'expectedOutput' => "\n", 'hidden' => true],
                ['input' => "racecar\n", 'expectedOutput' => "racecar\n", 'hidden' => true],
                ['input' => "two  spaces\n", 'expectedOutput' => "secaps  owt\n", 'hidden' => true],
            ],
        ],
        [
            'key' => 'vowels',
            'title' => 'Count the Vowels',
            'difficulty' => 'Easy',
            'topic' => 'Strings',
            'description' => 'Count the English vowels in a line of text. Treat uppercase and lowercase letters equally.',
            'instructions' => 'Read one full line. Count occurrences of a, e, i, o, and u (case-insensitive), then print the count.',
            'inputFormat' => 'One line of ASCII text.',
            'outputFormat' => 'One integer: the number of vowels.',
            'constraints' => ['The line contains at most 10,000 ASCII characters.'],
            'examples' => [['input' => "CodeQuest AI\n", 'output' => "6\n", 'explanation' => 'The vowels are o, e, u, e, A, and I (6).']],
            'hints' => ['Which five letters should count as vowels?', 'Convert each letter to one case before comparing.', 'Scan each character once and increment a counter when it matches a, e, i, o, or u.'],
            'testCases' => [
                ['input' => "CodeQuest AI\n", 'expectedOutput' => "6\n", 'hidden' => false],
                ['input' => "rhythm\n", 'expectedOutput' => "0\n", 'hidden' => false],
                ['input' => "AEIOU\n", 'expectedOutput' => "5\n", 'hidden' => true],
                ['input' => "\n", 'expectedOutput' => "0\n", 'hidden' => true],
                ['input' => "a quick brown fox\n", 'expectedOutput' => "5\n", 'hidden' => true],
            ],
        ],
    ];
}

function challenge_data_dir(): string
{
    $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'challenges';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function persist_challenge_to_file(array $challenge): void
{
    $id = (string) ($challenge['id'] ?? '');
    if (!preg_match('/^[a-f0-9]{24}$/', $id)) {
        return;
    }
    $dir = challenge_data_dir();
    $file = $dir . DIRECTORY_SEPARATOR . $id . '.json';
    $data = [
        'id' => $challenge['id'],
        'language' => $challenge['language'] ?? '',
        'databaseId' => $challenge['databaseId'] ?? null,
        'xpReward' => (int) ($challenge['xpReward'] ?? 0),
        'awardKey' => $challenge['awardKey'] ?? '',
        'demoFallback' => (bool) ($challenge['demoFallback'] ?? false),
        'key' => $challenge['key'] ?? null,
        'title' => $challenge['title'] ?? '',
        'description' => $challenge['description'] ?? '',
        'instructions' => $challenge['instructions'] ?? '',
        'inputFormat' => $challenge['inputFormat'] ?? '',
        'outputFormat' => $challenge['outputFormat'] ?? '',
        'constraints' => is_array($challenge['constraints'] ?? null) ? $challenge['constraints'] : [],
        'examples' => is_array($challenge['examples'] ?? null) ? $challenge['examples'] : [],
        'starterCodeByLanguage' => is_array($challenge['starterCodeByLanguage'] ?? null) ? $challenge['starterCodeByLanguage'] : [],
        'starterCode' => $challenge['starterCode'] ?? '',
        'testCases' => is_array($challenge['testCases'] ?? null) ? $challenge['testCases'] : [],
        'hints' => is_array($challenge['hints'] ?? null) ? $challenge['hints'] : [],
        'topic' => $challenge['topic'] ?? '',
        'difficulty' => $challenge['difficulty'] ?? '',
        'saved_at' => time(),
    ];
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json !== false) {
        @file_put_contents($file, $json);
    }
}

function recover_challenge_from_file(string $challengeId): ?array
{
    if (!preg_match('/^[a-f0-9]{24}$/', $challengeId)) {
        return null;
    }
    $dir = challenge_data_dir();
    $file = $dir . DIRECTORY_SEPARATOR . $challengeId . '.json';
    if (!is_file($file)) {
        return null;
    }
    $json = @file_get_contents($file);
    if ($json === false) {
        return null;
    }
    $data = json_decode($json, true);
    if (!is_array($data)) {
        return null;
    }
    if (!is_string($data['language'] ?? null) || !array_key_exists('testCases', $data)) {
        return null;
    }
    if (!is_array($data['testCases']) || count($data['testCases']) < 1 || count($data['testCases']) > 32) {
        return null;
    }
    foreach ($data['testCases'] as $test) {
        if (!is_array($test) || !is_string($test['input'] ?? null)
            || !is_string($test['expectedOutput'] ?? null) || !is_bool($test['hidden'] ?? null)) {
            return null;
        }
    }
    return $data;
}

function cleanup_old_challenge_files(): void
{
    $dir = challenge_data_dir();
    if (!is_dir($dir)) {
        return;
    }
    $cutoff = time() - (7 * 86400);
    $files = glob($dir . DIRECTORY_SEPARATOR . '*.json');
    if ($files === false) {
        return;
    }
    foreach ($files as $file) {
        if (is_file($file) && filemtime($file) < $cutoff) {
            @unlink($file);
        }
    }
}

final class OnlineCompilerException extends RuntimeException
{
    public function __construct(string $message, private int $httpStatus = 502)
    {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
}

function online_compiler_settings(): array
{
    $apiKey = trim(config_value('ONLINECOMPILER_API_KEY'));
    $baseUrl = rtrim(trim(config_value('ONLINECOMPILER_API_URL')), '/');
    if ($apiKey === '' || $baseUrl === '') {
        throw new OnlineCompilerException(
            'Code execution is not configured. Set ONLINECOMPILER_API_KEY and ONLINECOMPILER_API_URL in the PHP environment or project .env file.',
            503
        );
    }
    if (str_contains($apiKey, "\r") || str_contains($apiKey, "\n")) {
        throw new OnlineCompilerException('ONLINECOMPILER_API_KEY contains invalid characters.', 503);
    }

    $urlParts = parse_url($baseUrl);
    if (!is_array($urlParts)
        || ($urlParts['scheme'] ?? '') !== 'https'
        || ($urlParts['host'] ?? '') !== 'api.onlinecompiler.io'
        || isset($urlParts['user'])
        || isset($urlParts['pass'])
        || isset($urlParts['query'])
        || isset($urlParts['fragment'])
        || (isset($urlParts['path']) && $urlParts['path'] !== '')) {
        throw new OnlineCompilerException(
            'ONLINECOMPILER_API_URL must be the documented HTTPS base URL: https://api.onlinecompiler.io.',
            503
        );
    }

    return ['apiKey' => $apiKey, 'baseUrl' => $baseUrl];
}

function online_compiler_error_message(int $status, ?array $providerResponse, string $apiKey): string
{
    if ($status === 400) {
        $detail = $providerResponse['error'] ?? null;
        if (is_string($detail) && trim($detail) !== '') {
            $detail = str_replace($apiKey, '[redacted]', trim($detail));
            $detail = trim(preg_replace('/[\x00-\x1F\x7F]/', ' ', strip_tags($detail)) ?? '');
            return 'OnlineCompiler.io rejected the execution request: ' . substr($detail, 0, 300);
        }
        return 'OnlineCompiler.io rejected the execution request. Check the code and test-case limits.';
    }
    if ($status === 403 || $status === 404) {
        return 'OnlineCompiler.io rejected the API key. Verify ONLINECOMPILER_API_KEY is active and correct.';
    }
    if ($status === 429) {
        return 'OnlineCompiler.io is rate-limiting requests or the account has reached a usage limit. Try again shortly.';
    }
    if ($status >= 500) {
        return 'OnlineCompiler.io is temporarily unavailable. Try again shortly.';
    }
    return 'OnlineCompiler.io returned an unexpected response (HTTP ' . $status . ').';
}

function call_online_compiler(array $payload, array $settings): array
{
    if (!function_exists('curl_init')) {
        throw new OnlineCompilerException('The PHP cURL extension is required for code execution.', 503);
    }

    $requestBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($requestBody === false) {
        throw new OnlineCompilerException('The execution request could not be encoded.', 500);
    }

    $handle = curl_init($settings['baseUrl'] . '/api/run-tests/');
    if ($handle === false) {
        throw new OnlineCompilerException('Could not initialize the OnlineCompiler.io request.', 500);
    }
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $requestBody,
        CURLOPT_HTTPHEADER => [
            'Authorization: ' . $settings['apiKey'],
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 55,
    ]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $curlErrorNumber = curl_errno($handle);
    curl_close($handle);
    if ($body === false) {
        api_log('OnlineCompiler.io request failed (cURL error ' . $curlErrorNumber . ').');
        $httpStatus = $curlErrorNumber === CURLE_OPERATION_TIMEDOUT ? 504 : 502;
        $message = $httpStatus === 504
            ? 'OnlineCompiler.io took too long to respond. Try again.'
            : 'Could not reach OnlineCompiler.io. Check the network connection and try again.';
        throw new OnlineCompilerException($message, $httpStatus);
    }

    $result = json_decode($body, true);
    if ($status !== 200) {
        api_log('OnlineCompiler.io returned HTTP ' . $status . '.');
        $providerResponse = is_array($result) ? $result : null;
        $httpStatus = in_array($status, [400, 403, 404, 429], true) ? $status : ($status >= 500 ? 503 : 502);
        throw new OnlineCompilerException(
            online_compiler_error_message($status, $providerResponse, $settings['apiKey']),
            $httpStatus
        );
    }
    if (!is_array($result)) {
        api_log('OnlineCompiler.io returned an empty or invalid JSON response.');
        throw new OnlineCompilerException('OnlineCompiler.io returned an invalid response. Try again later.', 502);
    }
    return $result;
}

