import { spawn } from "node:child_process";
import { existsSync } from "node:fs";
import { createConnection } from "node:net";
import path from "node:path";
import { fileURLToPath } from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const host = "127.0.0.1";
const apiPort = 8000;
const xamppPhp = "C:\\xampp\\php\\php.exe";
const phpCommand = process.env.PHP_CLI_PATH?.trim()
  || (process.platform === "win32" && existsSync(xamppPhp) ? xamppPhp : "php");
const viteCli = path.join(root, "node_modules", "vite", "bin", "vite.js");

let phpProcess;
let viteProcess;
let stopping = false;

function delay(milliseconds) {
  return new Promise((resolve) => setTimeout(resolve, milliseconds));
}

async function isCodeQuestApiReady() {
  try {
    const response = await fetch(`http://${host}:${apiPort}/api/run.php`, {
      signal: AbortSignal.timeout(1000),
    });
    const payload = await response.json();
    return response.status === 405
      && payload?.success === false
      && typeof payload?.error === "string";
  } catch {
    return false;
  }
}

async function isPortOpen() {
  return new Promise((resolve) => {
    const connection = createConnection({ host, port: apiPort });
    connection.once("connect", () => {
      connection.destroy();
      resolve(true);
    });
    connection.once("error", () => resolve(false));
  });
}

function stopOwnedProcesses() {
  stopping = true;
  if (viteProcess && viteProcess.exitCode === null) viteProcess.kill();
  if (phpProcess && phpProcess.exitCode === null) phpProcess.kill();
}

async function waitForApi() {
  const deadline = Date.now() + 8000;
  while (Date.now() < deadline) {
    if (phpProcess?.exitCode !== null && phpProcess?.exitCode !== undefined) {
      throw new Error(`PHP exited before the API became ready (exit code ${phpProcess.exitCode}).`);
    }
    if (await isCodeQuestApiReady()) return;
    await delay(150);
  }
  throw new Error("PHP did not serve the CodeQuest API on 127.0.0.1:8000 within 8 seconds.");
}

process.on("SIGINT", stopOwnedProcesses);
process.on("SIGTERM", stopOwnedProcesses);

try {
  if (await isCodeQuestApiReady()) {
    console.log("[CodeQuest API] Reusing the PHP API already listening on 127.0.0.1:8000.");
  } else {
    if (await isPortOpen()) {
      throw new Error("Port 8000 is occupied, but it is not serving the CodeQuest PHP API.");
    }
    phpProcess = spawn(phpCommand, ["-S", `${host}:${apiPort}`, "-t", "public"], {
      cwd: root,
      stdio: "inherit",
      windowsHide: true,
    });
    let phpSpawnError;
    phpProcess.once("error", (error) => {
      phpSpawnError = error;
    });
    phpProcess.once("exit", (code) => {
      if (!stopping && viteProcess) {
        console.error(`[CodeQuest API] PHP exited unexpectedly (exit code ${code ?? "unknown"}).`);
        viteProcess.kill();
      }
    });
    try {
      await waitForApi();
    } catch (error) {
      if (phpSpawnError) {
        throw new Error(`Could not start PHP (${phpSpawnError.code ?? phpSpawnError.name}). Set PHP_CLI_PATH to your PHP executable.`);
      }
      throw error;
    }
    console.log("[CodeQuest API] PHP API ready at http://127.0.0.1:8000.");
  }

  if (!existsSync(viteCli)) {
    throw new Error("Vite is not installed. Run npm install before starting development.");
  }
  viteProcess = spawn(process.execPath, [viteCli, ...process.argv.slice(2)], {
    cwd: root,
    stdio: "inherit",
    windowsHide: true,
  });
  viteProcess.once("error", (error) => {
    console.error(`[CodeQuest dev] Could not start Vite (${error.code ?? error.name}).`);
    stopOwnedProcesses();
    process.exitCode = 1;
  });
  viteProcess.once("exit", (code) => {
    stopping = true;
    if (phpProcess && phpProcess.exitCode === null) phpProcess.kill();
    process.exitCode = code ?? 1;
  });
} catch (error) {
  console.error(`[CodeQuest dev] ${error instanceof Error ? error.message : "Development servers could not start."}`);
  stopOwnedProcesses();
  process.exitCode = 1;
}
