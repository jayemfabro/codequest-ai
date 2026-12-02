type ApiEnvelope<T> = {
  success: true;
  data: T;
};

let csrfToken = "";

export function setCsrfToken(token: string): void {
  csrfToken = token;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

export async function apiRequest<T>(path: string, init: RequestInit): Promise<T> {
  const method = init.method ?? "GET";
  let response: Response;
  const headers = new Headers(init.headers);
  headers.set("Accept", "application/json");
  if (["POST", "PUT", "PATCH", "DELETE"].includes(method.toUpperCase()) && csrfToken) {
    headers.set("X-CSRF-Token", csrfToken);
  }

  try {
    response = await fetch(path, {
      ...init,
      credentials: "same-origin",
      headers,
    });
  } catch {
    console.error("[CodeQuest API] Network request failed", { path, method });
    throw new Error("Could not reach the API. Check that the PHP server is running and the Vite API proxy is configured.");
  }

  const contentType = response.headers.get("content-type") ?? "";
  let body: string;
  try {
    body = await response.text();
  } catch {
    console.error("[CodeQuest API] Could not read response body", { path, status: response.status });
    throw new Error(`Could not read the API response (HTTP ${response.status}). Check the PHP server logs.`);
  }

  if (!body.trim()) {
    console.error("[CodeQuest API] Empty response body", { path, status: response.status, contentType });
    throw new Error(`The API returned an empty response (HTTP ${response.status}). Check the PHP server logs.`);
  }

  let payload: unknown;
  try {
    payload = JSON.parse(body);
  } catch {
    console.error("[CodeQuest API] Invalid JSON response", { path, status: response.status, contentType });
    if (contentType.toLowerCase().includes("text/html") || /^\s*<!doctype html|^\s*<html/i.test(body)) {
      throw new Error(`The API returned an HTML error page (HTTP ${response.status}). Check the endpoint URL and PHP server configuration.`);
    }
    throw new Error(`The API returned malformed JSON (HTTP ${response.status}). Check the PHP server logs.`);
  }

  if (!response.ok) {
    const message = isRecord(payload) && typeof payload.error === "string"
      ? payload.error
      : `The API request failed (HTTP ${response.status}).`;
    console.error("[CodeQuest API] Request failed", { path, status: response.status, contentType });
    throw new Error(message);
  }

  if (!isRecord(payload) || payload.success !== true || !("data" in payload)) {
    const apiError = isRecord(payload) && typeof payload.error === "string" ? payload.error : null;
    console.error("[CodeQuest API] Unexpected response envelope", { path, status: response.status, contentType });
    throw new Error(apiError ?? "The API returned an unexpected response. Check the PHP server logs.");
  }

  return (payload as ApiEnvelope<T>).data;
}
