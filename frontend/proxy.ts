import { NextRequest, NextResponse } from "next/server";

const isDevelopment = process.env.NODE_ENV === "development";

function getApiOrigin(): string {
  const configuredApiUrl = process.env.NEXT_PUBLIC_API_URL;

  if (!configuredApiUrl) {
    if (isDevelopment) {
      return "";
    }

    throw new Error("NEXT_PUBLIC_API_URL is required for production requests.");
  }

  const apiUrl = new URL(configuredApiUrl);
  const allowedProtocols = isDevelopment ? ["http:", "https:"] : ["https:"];

  if (
    !allowedProtocols.includes(apiUrl.protocol) ||
    apiUrl.username !== "" ||
    apiUrl.password !== ""
  ) {
    throw new Error(
      "NEXT_PUBLIC_API_URL must be an HTTP(S) URL without embedded credentials; production requires HTTPS."
    );
  }

  return apiUrl.origin;
}

export function proxy(request: NextRequest) {
  // Proxy is invoked for matched document routes; the request header context
  // is forwarded below so Next.js can nonce its own generated scripts.
  void request;
  const nonce = Buffer.from(crypto.randomUUID()).toString("base64");
  const apiOrigin = getApiOrigin();
  const developmentConnectSources = isDevelopment
    ? " http://localhost:8000 http://127.0.0.1:8000 ws: wss:"
    : "";

  const contentSecurityPolicy = [
    "default-src 'self'",
    `script-src 'self' 'nonce-${nonce}' 'strict-dynamic'${isDevelopment ? " 'unsafe-eval'" : ""}`,
    // Keep inline styles temporarily for the current font and receipt/PDF DOM
    // rendering implementation. Inline scripts are never allowed in production.
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data: blob:",
    "font-src 'self' data:",
    `connect-src 'self'${apiOrigin ? ` ${apiOrigin}` : ""}${developmentConnectSources}`,
    "manifest-src 'self'",
    "object-src 'none'",
    "base-uri 'self'",
    "form-action 'self'",
    "frame-ancestors 'none'",
    ...(isDevelopment ? [] : ["upgrade-insecure-requests"]),
  ].join("; ");

  const requestHeaders = new Headers(request.headers);
  requestHeaders.set("x-nonce", nonce);
  requestHeaders.set("Content-Security-Policy", contentSecurityPolicy);

  const response = NextResponse.next({
    request: {
      headers: requestHeaders,
    },
  });

  response.headers.set("Content-Security-Policy", contentSecurityPolicy);
  // Prevent intermediary caches from reusing HTML with a per-request nonce.
  response.headers.set("Cache-Control", "private, no-store");

  return response;
}

export const config = {
  matcher: [
    {
      source: "/((?!api|_next/static|_next/image|favicon.ico).*)",
      missing: [
        { type: "header", key: "next-router-prefetch" },
        { type: "header", key: "purpose", value: "prefetch" },
      ],
    },
  ],
};
