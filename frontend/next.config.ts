import type { NextConfig } from "next";

const isDevelopment = process.env.NODE_ENV === "development";
const configuredApiUrl = process.env.NEXT_PUBLIC_API_URL;
const configuredApiOrigin = (() => {
  if (!configuredApiUrl) {
    if (!isDevelopment) {
      throw new Error(
        "NEXT_PUBLIC_API_URL is required for production builds."
      );
    }

    return "";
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
})();

const developmentConnectSources = isDevelopment
  ? " http://localhost:8000 http://127.0.0.1:8000 ws: wss:"
  : "";

const contentSecurityPolicy = [
  "default-src 'self'",
  "base-uri 'self'",
  "object-src 'none'",
  "frame-ancestors 'none'",
  "form-action 'self'",
  "script-src 'self' 'unsafe-inline'" + (isDevelopment ? " 'unsafe-eval'" : ""),
  "style-src 'self' 'unsafe-inline'",
  "img-src 'self' data: blob:",
  "font-src 'self' data:",
  `connect-src 'self'${configuredApiOrigin ? ` ${configuredApiOrigin}` : ""}${developmentConnectSources}`,
  "manifest-src 'self'",
  ...(isDevelopment ? [] : ["upgrade-insecure-requests"]),
].join("; ");

const nextConfig: NextConfig = {
  allowedDevOrigins: ["192.168.1.8"],

  cacheComponents: true,
  partialPrefetching: true,

  async headers() {
    return [
      {
        source: "/:path*",
        headers: [
          { key: "Content-Security-Policy", value: contentSecurityPolicy },
          { key: "X-Content-Type-Options", value: "nosniff" },
          { key: "X-Frame-Options", value: "DENY" },
          {
            key: "Referrer-Policy",
            value: "strict-origin-when-cross-origin",
          },
          {
            key: "Permissions-Policy",
            value: "camera=(), geolocation=(), microphone=()",
          },
          {
            key: "Strict-Transport-Security",
            value: "max-age=31536000",
          },
        ],
      },
    ];
  },

  turbopack: {
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
};

export default nextConfig;
