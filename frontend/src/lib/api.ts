function resolveApiUrl(): string {
  const configuredUrl = process.env.NEXT_PUBLIC_API_URL?.trim();

  if (process.env.NODE_ENV === "production") {
    if (!configuredUrl) {
      throw new Error(
        "NEXT_PUBLIC_API_URL wajib diatur saat membangun frontend production."
      );
    }

    let parsedUrl: URL;

    try {
      parsedUrl = new URL(configuredUrl);
    } catch {
      throw new Error("NEXT_PUBLIC_API_URL harus berupa URL absolut yang valid.");
    }

    const apiPath = parsedUrl.pathname.replace(/\/+$/, "");

    if (
      parsedUrl.protocol !== "https:" ||
      parsedUrl.username ||
      parsedUrl.password ||
      parsedUrl.search ||
      parsedUrl.hash ||
      apiPath !== "/api"
    ) {
      throw new Error(
        "NEXT_PUBLIC_API_URL production harus menggunakan HTTPS dan path /api tanpa kredensial atau query."
      );
    }
  }

  return (
    configuredUrl || "http://localhost:8000/api"
  ).replace(/\/+$/, "");
}

export const API_URL = resolveApiUrl();

function getCookie(name: string): string | null {
  if (typeof document === "undefined") {
    return null;
  }

  const cookie = document.cookie
    .split("; ")
    .find((item) => item.startsWith(`${name}=`));

  return cookie
    ? decodeURIComponent(cookie.substring(name.length + 1))
    : null;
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