<?php
declare(strict_types=1);
require __DIR__ . '/common.php';
require __DIR__ . '/supabase.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'Use POST to generate a challenge.'], 405);
}
start_api_session();
require_csrf_token();
require_student();
$request = request_json();
$difficulty = selected_option($request['difficulty'] ?? null, ['Easy', 'Medium', 'Hard'], 'difficulty');
$language = selected_option($request['language'] ?? null, array_keys(online_compiler_ids()), 'language');
$topic = selected_option($request['topic'] ?? null, [
    'Random', 'Variables', 'Conditions', 'Loops', 'Functions', 'Arrays', 'Strings', 'Objects',
    'Recursion', 'Sorting', 'Searching', 'Data Structures', 'Algorithms', 'Math and Logic',
], 'topic');
$type = selected_option($request['type'] ?? null, ['Logic Problems', 'Algorithm Problems', 'Debugging', 'Code Optimization'], 'challenge type');

$_SESSION['generation_times'] = array_values(array_filter(
    $_SESSION['generation_times'] ?? [],
    static fn (int $time): bool => $time > time() - 3600
));
if (count($_SESSION['generation_times']) >= 12) {
    respond(['error' => 'Challenge generation is temporarily rate-limited. Try again in an hour.'], 429);
}
$_SESSION['generation_times'][] = time();

function validate_generated_challenge(array $data, string $difficulty, string $language, string $topic): array
{
    $requiredStrings = ['title', 'description', 'instructions', 'inputFormat', 'outputFormat'];
    foreach ($requiredStrings as $key) {
        if (!isset($data[$key]) || !is_string($data[$key]) || trim($data[$key]) === '' || strlen($data[$key]) > 12000) {
            throw new RuntimeException('AI response is missing valid challenge text.');
        }
    }
    if (!isset($data['constraints'], $data['examples'], $data['hints'], $data['testCases'])
        || !is_array($data['constraints']) || !is_array($data['examples']) || !is_array($data['hints'])
        || !is_array($data['testCases'])) {
        throw new RuntimeException('AI response does not match the required challenge structure.');
    }
    if (count($data['testCases']) < 5 || count($data['testCases']) > 20
        || count($data['examples']) < 1 || count($data['examples']) > 5
        || count($data['hints']) < 3) {
        throw new RuntimeException('AI response did not include enough test cases, examples, or hints.');
    }
    $validHints = array_values(array_filter(
        $data['hints'],
        static fn (mixed $hint): bool => is_string($hint) && trim($hint) !== '' && strlen($hint) <= 1200
    ));
    if (count($validHints) < 3) {
        throw new RuntimeException('AI response did not include three valid progressive hints.');
    }
    $publicCount = 0;
    $hiddenCount = 0;
    foreach ($data['testCases'] as $test) {
        if (!is_array($test) || !isset($test['input'], $test['expectedOutput'])
            || !is_string($test['input']) || !is_string($test['expectedOutput'])
            || !isset($test['hidden']) || !is_bool($test['hidden'])
            || strlen($test['input']) > 10000 || strlen($test['expectedOutput']) > 10000) {
            throw new RuntimeException('AI response contains an invalid test case.');
        }
        $test['hidden'] ? $hiddenCount++ : $publicCount++;
    }
    if ($publicCount < 2 || $hiddenCount < 3) {
        throw new RuntimeException('AI response must include at least two public and three hidden test cases.');
    }
    foreach ($data['examples'] as $example) {
        if (!is_array($example) || !isset($example['input'], $example['output'], $example['explanation'])
            || !is_string($example['input']) || !is_string($example['output']) || !is_string($example['explanation'])) {
            throw new RuntimeException('AI response contains an invalid example.');
        }
    }
    $data['difficulty'] = $difficulty;
    $data['topic'] = $topic === 'Random' ? (is_string($data['topic'] ?? null) ? $data['topic'] : 'Logic') : $topic;
    $data['language'] = $language;
    $data['constraints'] = array_values(array_filter($data['constraints'], 'is_string'));
    $data['hints'] = array_slice($validHints, 0, 3);
    $data['testCases'] = array_values($data['testCases']);
    $data['examples'] = array_values($data['examples']);
    return $data;
}

function generate_with_gemini(string $difficulty, string $language, string $topic, string $type): array
{
    $supportedLanguages = implode(', ', array_keys(online_compiler_ids()));
    $schema = [
        'title' => 'string',
        'description' => 'string',
        'instructions' => 'string',
        'inputFormat' => 'string',
        'outputFormat' => 'string',
        'constraints' => ['string'],
        'examples' => [['input' => 'string', 'output' => 'string', 'explanation' => 'string']],
        'hints' => ['Hint 1: a small conceptual clue', 'Hint 2: an approach to try', 'Hint 3: step-by-step logic without code'],
        'testCases' => [['input' => 'string', 'expectedOutput' => 'string', 'hidden' => 'boolean']],
    ];
    $prompt = 'Create one original, unambiguous programming challenge for a coding practice product. '
        . 'Requested difficulty: ' . $difficulty . '. Topic: ' . $topic . '. Type: ' . $type . '. '
        . 'Supported languages: ' . $supportedLanguages . '. The user selected ' . $language . '. '
        . 'All programs read from stdin and write only the answer to stdout. Make the problem solvable in every supported language. '
        . 'Return JSON matching this shape exactly: ' . json_encode($schema) . '. '
        . 'Include at least 5 logically correct normal, boundary, and edge test cases, with at least 2 public (hidden=false) and 3 hidden=true. '
        . 'Hints must progress from a small conceptual clue, to an approach, to step-by-step logic. Never include a solution in hints. '
        . 'Ensure expectedOutput exactly matches the specified output format.';
    $response = gemini_api_request([
        'contents' => [['parts' => [['text' => $prompt]]]],
        'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.8],
    ], 45);
    $text = $response['candidates'][0]['content']['parts'][0]['text'] ?? null;
    if (!is_string($text) || trim($text) === '') {
        throw new GeminiApiException('Gemini returned an empty challenge response.', 502);
    }
    $challenge = json_decode($text, true);
    if (!is_array($challenge)) {
        throw new GeminiApiException('Gemini returned invalid JSON for the challenge.', 502);
    }
    return $challenge;
}

try {
    $geminiConfigured = trim(config_value('GEMINI_API_KEY')) !== '';
    $demoFallback = !$geminiConfigured;
    $fallbackReason = null;
    if ($geminiConfigured) {
        try {
            $challenge = validate_generated_challenge(
                generate_with_gemini($difficulty, $language, $topic, $type),
                $difficulty,
                $language,
                $topic
            );
            $demoFallback = false;
        } catch (GeminiApiException $error) {
            $fallbackReason = safe_api_error($error->getMessage());
            api_log('Challenge generation failed (HTTP ' . $error->httpStatus() . '): ' . $fallbackReason);
            $demoFallback = true;
        } catch (Throwable $error) {
            $fallbackReason = 'Gemini could not provide a valid challenge. ' . safe_api_error($error->getMessage());
            api_log(sprintf(
                'Challenge generation failed (%s at %s:%d): %s',
                get_class($error),
                basename($error->getFile()),
                $error->getLine(),
                safe_api_error($error->getMessage())
            ));
            $demoFallback = true;
        }
    }
    if ($demoFallback) {
        $templates = challenge_templates();
        $matching = array_values(array_filter($templates, static function (array $candidate) use ($topic): bool {
            return $topic === 'Random' || $candidate['topic'] === $topic;
        }));
        $challenge = $matching[array_rand($matching ?: $templates)];
        $demoFallback = true;
    }
    $challenge['id'] = bin2hex(random_bytes(12));
    $challenge['awardKey'] = hash('sha256', strtolower(trim($challenge['title'] . ' ' . $challenge['description'])));
    $challenge['xpReward'] = ['Easy' => 100, 'Medium' => 250, 'Hard' => 500][$challenge['difficulty']] ?? 100;
    $challenge['demoFallback'] = $demoFallback;
    $challenge['starterCodeByLanguage'] = $demoFallback
        ? starter_code($challenge['key'])
        : blank_starter_code();
    $challenge['databaseId'] = store_challenge($challenge);
    if ($fallbackReason !== null) {
        $challenge['fallbackReason'] = $fallbackReason;
    }
    $_SESSION['challenges'][$challenge['id']] = $challenge;
    if (count($_SESSION['challenges']) > 25) {
        array_shift($_SESSION['challenges']);
    }
    persist_challenge_to_file($challenge);
    cleanup_old_challenge_files();

    $public = $challenge;
    unset($public['testCases'], $public['key'], $public['hints']);
    $public['starterCode'] = $challenge['starterCodeByLanguage'][$language] ?? '';
    respond(['challenge' => $public]);
} catch (Throwable $error) {
    api_log(sprintf(
        'Challenge response failed (%s at %s:%d): %s',
        get_class($error),
        basename($error->getFile()),
        $error->getLine(),
        safe_api_error($error->getMessage())
    ));
    respond(['error' => safe_api_error($error->getMessage())], 502);
}
