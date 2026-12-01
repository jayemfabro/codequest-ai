create extension if not exists pgcrypto;

create table public.profiles (
  id uuid primary key references auth.users(id) on delete cascade,
  display_name text,
  avatar_url text,
  created_at timestamptz not null default now()
);

create table public.user_stats (
  user_id uuid primary key references auth.users(id) on delete cascade,
  total_xp integer not null default 0 check (total_xp >= 0),
  current_level integer not null default 1 check (current_level >= 1),
  challenges_attempted integer not null default 0 check (challenges_attempted >= 0),
  challenges_completed integer not null default 0 check (challenges_completed >= 0),
  updated_at timestamptz not null default now()
);

create table public.challenges (
  id uuid primary key default gen_random_uuid(),
  title text not null,
  difficulty text not null check (difficulty in ('Beginner', 'Intermediate', 'Expert')),
  topic text not null,
  language text not null,
  description text not null,
  public_examples jsonb not null default '[]'::jsonb,
  created_at timestamptz not null default now()
);

create table public.challenge_test_cases (
  id uuid primary key default gen_random_uuid(),
  challenge_id uuid not null references public.challenges(id) on delete cascade,
  input text not null,
  expected_output text not null,
  is_hidden boolean not null default true,
  created_at timestamptz not null default now()
);

create table public.submissions (
  id uuid primary key default gen_random_uuid(),
  user_id uuid not null references auth.users(id) on delete cascade,
  challenge_id uuid not null references public.challenges(id) on delete cascade,
  language text not null,
  source_code text not null,
  status text not null check (status in ('queued', 'passed', 'failed', 'error')),
  passed_count integer not null default 0 check (passed_count >= 0),
  total_count integer not null default 0 check (total_count >= 0),
  runtime_ms integer check (runtime_ms is null or runtime_ms >= 0),
  created_at timestamptz not null default now()
);

create table public.challenge_attempts (
  id uuid primary key default gen_random_uuid(),
  user_id uuid not null references auth.users(id) on delete cascade,
  challenge_id uuid not null references public.challenges(id) on delete cascade,
  submission_id uuid references public.submissions(id) on delete set null,
  hints_used integer not null default 0 check (hints_used >= 0),
  elapsed_seconds integer check (elapsed_seconds is null or elapsed_seconds >= 0),
  completed boolean not null default false,
  created_at timestamptz not null default now()
);

create table public.achievements (
  id text primary key,
  title text not null,
  description text not null,
  criteria jsonb not null default '{}'::jsonb
);

create table public.user_achievements (
  user_id uuid not null references auth.users(id) on delete cascade,
  achievement_id text not null references public.achievements(id) on delete cascade,
  earned_at timestamptz not null default now(),
  primary key (user_id, achievement_id)
);

create table public.user_streaks (
  user_id uuid primary key references auth.users(id) on delete cascade,
  current_streak integer not null default 0 check (current_streak >= 0),
  longest_streak integer not null default 0 check (longest_streak >= 0),
  last_practice_date date,
  updated_at timestamptz not null default now()
);

create table public.daily_challenges (
  challenge_date date primary key,
  challenge_id uuid not null references public.challenges(id) on delete cascade
);

create index submissions_user_created_idx on public.submissions (user_id, created_at desc);
create index attempts_user_created_idx on public.challenge_attempts (user_id, created_at desc);
create index challenges_topic_difficulty_idx on public.challenges (topic, difficulty);
create index challenge_test_cases_challenge_idx on public.challenge_test_cases (challenge_id);

alter table public.profiles enable row level security;
alter table public.user_stats enable row level security;
alter table public.challenges enable row level security;
alter table public.challenge_test_cases enable row level security;
alter table public.submissions enable row level security;
alter table public.challenge_attempts enable row level security;
alter table public.achievements enable row level security;
alter table public.user_achievements enable row level security;
alter table public.user_streaks enable row level security;
alter table public.daily_challenges enable row level security;

create policy "Users read own profile" on public.profiles
  for select using (auth.uid() = id);
create policy "Users read own stats" on public.user_stats
  for select using (auth.uid() = user_id);
create policy "Authenticated users read challenge metadata" on public.challenges
  for select to authenticated using (true);
create policy "Users read own submissions" on public.submissions
  for select using (auth.uid() = user_id);
create policy "Users read own attempts" on public.challenge_attempts
  for select using (auth.uid() = user_id);
create policy "Authenticated users read achievement definitions" on public.achievements
  for select to authenticated using (true);
create policy "Users read own achievements" on public.user_achievements
  for select using (auth.uid() = user_id);
create policy "Users read own streaks" on public.user_streaks
  for select using (auth.uid() = user_id);
create policy "Authenticated users read daily challenges" on public.daily_challenges
  for select to authenticated using (true);

revoke all on public.challenge_test_cases from anon, authenticated;
revoke insert, update, delete on public.user_stats from anon, authenticated;
revoke insert, update, delete on public.user_achievements from anon, authenticated;
revoke insert, update, delete on public.user_streaks from anon, authenticated;
