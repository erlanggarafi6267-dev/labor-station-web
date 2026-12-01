const configuredApiUrl = process.env.NEXT_PUBLIC_API_URL?.trim();
const isProduction = process.env.NODE_ENV === "production";

if (isProduction && !configuredApiUrl) {
  throw new Error("NEXT_PUBLIC_API_URL must be configured for production builds.");
}

const API_URL = (
  configuredApiUrl || "http://localhost:8000/api"
).replace(/\/$/, "");

if (isProduction) {
  let parsedApiUrl: URL;

  try {
    parsedApiUrl = new URL(API_URL);
  } catch {
    throw new Error("NEXT_PUBLIC_API_URL must be a valid absolute URL.");
  }

  if (parsedApiUrl.protocol !== "https:") {
    throw new Error("NEXT_PUBLIC_API_URL must use HTTPS in production.");
  }

  if (
    parsedApiUrl.username ||
    parsedApiUrl.password ||
    parsedApiUrl.search ||
    parsedApiUrl.hash ||
    !parsedApiUrl.pathname.replace(/\/$/, "").endsWith("/api")
  ) {
    throw new Error(
      "NEXT_PUBLIC_API_URL must be an HTTPS API base URL ending in /api without credentials, query, or fragment."
    );
  }
}

function getCookie(name: string): string | null {
  if (typeof document === "undefined" || !name) {
    return null;
  }

  const prefix = `${name}=`;
  const cookie = document.cookie
    .split(";")
    .map((item) => item.trim())
    .find((item) => item.startsWith(prefix));

  if (!cookie) {
    return null;
  }

  try {
    return decodeURIComponent(cookie.slice(prefix.length));
  } catch {
    // A malformed cookie must not crash every API request. Treat it as
    // unavailable so the CSRF bootstrap can refresh the session cookie.
    return null;
  }
}

async function getCsrfToken(): Promise<string> {
  let token = getCookie("XSRF-TOKEN");

  if (!token) {
    const csrfUrl = API_URL.replace(/\/api$/, "");

    const response = await fetch(
      `${csrfUrl}/sanctum/csrf-cookie`,
      {
        method: "GET",
        credentials: "include",
        headers: {
          Accept: "application/json",
        },
      }
    );

    if (!response.ok) {
      throw new Error("Gagal menginisialisasi keamanan sesi.");
    }

    token = getCookie("XSRF-TOKEN");
  }

  if (!token) {
    throw new Error("CSRF token tidak ditemukan.");
  }

  return token;
}

export async function apiRequest(
  path: string,
  options: RequestInit = {}
): Promise<Response> {
  const method = (options.method || "GET").toUpperCase();
  const headers = new Headers(options.headers);

  headers.set("Accept", "application/json");

  if (options.body && !(options.body instanceof FormData)) {
    headers.set("Content-Type", "application/json");
  }

  if (!["GET", "HEAD", "OPTIONS"].includes(method)) {
    const csrfToken = await getCsrfToken();
    headers.set("X-XSRF-TOKEN", csrfToken);
  }

  return fetch(`${API_URL}${path}`, {
    ...options,
    method,
    headers,
    credentials: "include",
    cache: "no-store",
  });
}