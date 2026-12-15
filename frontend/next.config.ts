import type { NextConfig } from "next";

const isDevelopment = process.env.NODE_ENV === "development";
const configuredApiUrl = process.env.NEXT_PUBLIC_API_URL;

if (!configuredApiUrl) {
  if (!isDevelopment) {
    throw new Error(
      "NEXT_PUBLIC_API_URL is required for production builds."
    );
  }
} else {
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
}

const nextConfig: NextConfig = {
  allowedDevOrigins: ["192.168.1.8"],

  // Nonce-based CSP requires request-time rendering. PPR/cacheComponents
  // would create static shells whose scripts cannot share the request nonce.
  turbopack: {
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },

  async headers() {
    return [
      {
        source: "/:path*",
        headers: [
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
};

export default nextConfig;
