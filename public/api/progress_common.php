<?php
declare(strict_types=1);

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/supabase.php';

function student_progress_data(array $student): array
{
    $userId = (string) $student['id'];
    $statsRows = supabase_rest(
        'user_stats?select=total_xp,current_level,challenges_attempted,challenges_completed,longest_streak,last_activity_date'
            . '&user_id=eq.' . rawurlencode($userId) . '&limit=1'
    );
    $streakRows = supabase_rest(
        'user_streaks?select=current_streak,longest_streak,last_practice_date'
            . '&user_id=eq.' . rawurlencode($userId) . '&limit=1'
    );
    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
    $fromDate = $today->modify('-6 days')->format('Y-m-d');
    $activityRows = supabase_rest(
        'user_daily_activity?select=activity_date,challenges_attempted,challenges_completed,xp_earned'
            . '&user_id=eq.' . rawurlencode($userId)
            . '&activity_date=gte.' . rawurlencode($fromDate)
            . '&order=activity_date.asc'
    );
    $masteryRows = supabase_rest(
        'user_topic_mastery?select=topic,challenges_attempted,challenges_completed,mastery_percentage'
            . '&user_id=eq.' . rawurlencode($userId) . '&order=topic.asc'
    );
    $submissionRows = supabase_rest(
        'submissions?select=id,challenge_id,language,source_code,status,passed_count,total_count,runtime_ms,challenge_title,topic,xp_earned,first_try,created_at,challenge:challenges(title,difficulty)'
            . '&user_id=eq.' . rawurlencode($userId)
            . '&order=created_at.desc&limit=5'
    );
    $stats = is_array($statsRows) && is_array($statsRows[0] ?? null) ? $statsRows[0] : [];
    $streak = is_array($streakRows) && is_array($streakRows[0] ?? null) ? $streakRows[0] : [];
    $attempted = (int) ($stats['challenges_attempted'] ?? 0);
    $completed = (int) ($stats['challenges_completed'] ?? 0);
    $xp = (int) ($stats['total_xp'] ?? 0);
    $level = (int) ($stats['current_level'] ?? (intdiv($xp, 500) + 1));
    $history = [];
    foreach (is_array($submissionRows) ? $submissionRows : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $challenge = is_array($row['challenge'] ?? null) ? $row['challenge'] : [];
        $passedTests = (int) ($row['passed_count'] ?? 0);
        $totalTests = (int) ($row['total_count'] ?? 0);
        $history[] = [
            'id' => (string) ($row['id'] ?? ''),
            'challengeId' => (string) ($row['challenge_id'] ?? ''),
            'title' => (string) ($row['challenge_title'] ?? $challenge['title'] ?? 'Coding challenge'),
            'difficulty' => (string) ($challenge['difficulty'] ?? 'Easy'),
            'language' => (string) ($row['language'] ?? ''),
            'completedAt' => (string) ($row['created_at'] ?? ''),
            'score' => $totalTests > 0 ? (int) round($passedTests / $totalTests * 100) : 0,
            'passedTests' => $passedTests,
            'totalTests' => $totalTests,
            'runtimeSeconds' => round(((int) ($row['runtime_ms'] ?? 0)) / 1000, 3),
            'topic' => (string) ($row['topic'] ?? ''),
            'verdict' => (string) ($row['status'] ?? 'failed'),
            'xpEarned' => (int) ($row['xp_earned'] ?? 0),
            'firstTry' => ($row['first_try'] ?? false) === true,
            'code' => (string) ($row['source_code'] ?? ''),
        ];
    }

    return [
        'user' => $student,
        'xp' => $xp,
        'level' => $level,
        'attempted' => $attempted,
        'completed' => $completed,
        'successRate' => $attempted > 0 ? (int) round($completed / $attempted * 100) : 0,
        'streak' => (int) ($streak['current_streak'] ?? 0),
        'bestStreak' => max(
            (int) ($streak['longest_streak'] ?? 0),
            (int) ($stats['longest_streak'] ?? 0)
        ),
        'lastPracticeDate' => $streak['last_practice_date'] ?? null,
        'xpToNextLevel' => 500 - ($xp % 500),
        'activity' => is_array($activityRows) ? $activityRows : [],
        'mastery' => is_array($masteryRows) ? $masteryRows : [],
        'history' => $history,
    ];
}
