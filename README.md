# CodeQuest AI

CodeQuest AI is a responsive coding-practice app with a React/Monaco workspace, local progress tracking, optional Gemini challenge generation, and server-side code execution through OnlineCompiler.io. It starts in demo mode with three curated challenges; it does not simulate code execution.

## Requirements

- Node.js 18+
- PHP 8.1+ with the cURL, JSON, and Session extensions (the XAMPP PHP installation works)
- An OnlineCompiler.io API key for code execution
- Optional: a Gemini API key for AI-generated challenges

## Configure OnlineCompiler.io

1. Create a free API key at [OnlineCompiler.io API keys](https://api.onlinecompiler.io/compilers/api-keys/). The provider currently lists 100,000 runs per month on its free tier; check its [documentation](https://onlinecompiler.io/docs) for current quotas and limits.
2. Copy `.env.example` to `.env` in the project root and set:

   ```dotenv
   ONLINECOMPILER_API_KEY=your_api_key
   ONLINECOMPILER_API_URL=https://api.onlinecompiler.io
   ```

   These settings are read by PHP only. Do not use `VITE_*` variables or expose the API key in frontend code. The optional `GEMINI_API_KEY` can also be set in this file.

3. Start the PHP API and Vite together from the project root:

   ```powershell
   npm install
   npm run dev
   ```

   The development launcher starts PHP on `127.0.0.1:8000` and Vite together, and stops the PHP process when Vite exits. On systems where PHP is not at `C:\xampp\php\php.exe` or on `PATH`, set `PHP_CLI_PATH` to the PHP executable. Open the local URL printed by Vite; its `/api` requests are proxied to PHP.

OnlineCompiler.io runs the code in its isolated service; this application never executes submitted code locally. Run Code sends the challenge's test cases through the provider's synchronous test endpoint. The PHP API retains the existing JSON envelope and only awards completion when the provider reports every test accepted.

## Supported languages

The editor and provider integration support JavaScript, TypeScript, Python, Java, C++, and C. The backend maps these languages to OnlineCompiler.io's documented compiler identifiers.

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

The demo profile, completion history, XP, streak, achievements, and editor contents are saved in the current browser's local storage. PHP sessions retain generated challenge definitions and hidden tests server-side for that session. This demo does not include sign-in or sync progress across devices.

`database/schema.sql` provides a Supabase schema foundation with row-level security; Supabase authentication and persistence are not connected in this demo.

For code execution privacy, submitted source and challenge test data are sent to OnlineCompiler.io for isolated execution. Production deployments should additionally configure HTTPS and service-side rate limits. See the provider's [API documentation](https://onlinecompiler.io/docs) for current quotas and limitations.
