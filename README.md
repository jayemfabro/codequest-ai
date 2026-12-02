# CodeQuest AI

CodeQuest AI is a responsive coding-practice app with a React/Monaco workspace, Supabase authentication and persistent student progress, optional Gemini challenge generation, and server-side code execution through OnlineCompiler.io. It starts in demo mode with three curated challenges; it does not simulate code execution.

## Requirements

- Node.js 18+
- PHP 8.1+ with the cURL, JSON, and Session extensions (the XAMPP PHP installation works)
- A Supabase project using the PostgreSQL schema in `database/schema.sql`
- An OnlineCompiler.io API key for code execution
- Optional: a Gemini API key for AI-generated challenges

## Configure services

1. Create a free API key at [OnlineCompiler.io API keys](https://api.onlinecompiler.io/compilers/api-keys/). The provider currently lists 100,000 runs per month on its free tier; check its [documentation](https://onlinecompiler.io/docs) for current quotas and limits.
2. Copy `.env.example` to `.env` in the project root and set:

   ```dotenv
   ONLINECOMPILER_API_KEY=your_api_key
   ONLINECOMPILER_API_URL=https://api.onlinecompiler.io
   ```

   These settings are read by PHP only. Do not use `VITE_*` variables or expose API keys in frontend code. The optional `GEMINI_API_KEY` can also be set in this file.

## Supabase setup

1. Create a Supabase project in your account and wait for provisioning to finish.
2. Copy `.env.example` to `.env`. From the project settings, set `SUPABASE_URL`, `SUPABASE_ANON_KEY`, and `SUPABASE_SERVICE_ROLE_KEY`. The service-role key is server-only and must never be exposed to Vite or committed. Set `SUPABASE_PASSWORD_RESET_REDIRECT` to the exact app URL (for local development, `http://127.0.0.1:5173/`) and add it to Supabase Auth's allowed redirect URLs. Never send these values in chat.
3. In the Supabase SQL Editor, initialize the database and then apply the progress migration:
   - For a **new, blank project**, run `database/schema.sql` once, followed by `database/migrations/20261202_auth_progress.sql`.
   - For a project that **already has the schema in `database/schema.sql`**, run only `database/migrations/20261202_auth_progress.sql`. Do not rerun the base schema or recreate existing tables.

   The migration extends `profiles`, `user_stats`, `submissions`, and `challenge_attempts`, and adds daily activity and topic mastery tables. Existing user IDs remain attached to Supabase `auth.users`.
4. Configure Supabase Auth email confirmation and password recovery email templates for the app. For the recovery email link, use `{{ .RedirectTo }}?token_hash={{ .TokenHash }}&type=recovery`, then test delivery with the project's configured mail provider.

PHP calls Supabase Auth and PostgREST over HTTPS; it does not require the PostgreSQL PHP driver. Passwords are handled and securely hashed by Supabase Auth and are never stored or returned by this application. The PHP session stores the authenticated identity server-side and exposes only an HttpOnly, SameSite cookie to the browser.

## Start the application

Start the PHP API and Vite together from the project root:

   ```powershell
   npm install
   npm run dev
   ```

   The development launcher starts PHP on `127.0.0.1:8000` and Vite together, and stops the PHP process when Vite exits. On systems where PHP is not at `C:\xampp\php\php.exe` or on `PATH`, set `PHP_CLI_PATH` to the PHP executable. Open the local URL printed by Vite; its `/api` requests are proxied to PHP.

OnlineCompiler.io runs the code in its isolated service; this application never executes submitted code locally. Run Code checks a solution without recording it. Submit runs the same tests and records every attempt; completion XP is awarded only when the provider reports every test accepted.

## Supported languages

The editor and provider integration support JavaScript, TypeScript, Python, Java, C++, C, C#, Go, Rust, PHP, Ruby, Kotlin, Swift, SQL, Bash, Dart, and R. The backend maps these languages to OnlineCompiler.io compiler identifiers.

## Free-tier limits and execution details

- The provider currently documents up to 32 tests in one free-tier request, four tests running at once, and a 60-submission-per-minute account limit. Each test case counts as one run.
- Execution uses a 2-second per-test time limit and the provider's 512 MB memory limit. Service availability, account quotas, test count, and request time budget may prevent a run; API errors are reported to the user rather than treated as success.
- Test outputs are compared using the provider's `trim` checker. Hidden test inputs, expected outputs, program output, and errors are never returned to the browser. The provider omits timing for hidden tests, so the displayed runtime totals visible-test time only.
- Actual execution requires a configured API key. Without it, Run and Submit return a clear configuration error; no successful result is fabricated.

## Gemini features

Gemini uses the `GEMINI_MODEL` PHP environment setting, defaulting to `gemini-3.1-flash-lite`. Challenges use Easy, Medium, and Hard levels. With Gemini unconfigured, or if it is unavailable, challenge generation uses a curated exercise so practice remains available. Hints are requested one at a time, use the current editor code when Gemini is available, and fall back to saved progressive clues if needed. Mentor feedback is opt-in and sends the submitted code plus public failure details; hidden test data is not included.

## Production build

Run `npm run build`, then configure Apache (or another PHP-capable web server) to use the generated `dist` directory as its document root. Vite copies the `public/api` PHP endpoints into that directory. Set PHP environment variables in the web server process or use a non-public `.env` file at the project root. Do not expose `.env` or use `VITE_` variables for secrets.

## What persists

Supabase Auth stores accounts; the existing `user_stats`, `submissions`, `challenge_attempts`, and `user_streaks` tables plus the migration's daily activity and topic mastery tables store server-calculated progress. Every authenticated submission is saved, including failed attempts. XP is awarded once per challenge only after all test cases pass. The frontend fetches dashboard values from authenticated PHP endpoints; local storage is used only for the in-progress editor buffer, not account progress.

For code execution privacy, submitted source and challenge test data are sent to OnlineCompiler.io for isolated execution. Production deployments should additionally configure HTTPS and service-side rate limits. See the provider's [API documentation](https://onlinecompiler.io/docs) for current quotas and limitations.
