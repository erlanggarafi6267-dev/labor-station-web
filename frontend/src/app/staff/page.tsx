"use client";

import { useEffect, useMemo, useState } from "react";
import Link from "next/link";

type SessionUser = {
  id: number;
  name: string;
  email: string;
  role: string;
  permissions: string[];
};

const API_URL = (
  process.env.NEXT_PUBLIC_API_URL || "http://localhost:8000/api"
).replace(/\/$/, "");

function getCookie(name: string): string | null {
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
    const csrfUrl = API_URL.replace(/\\/api$/, "");
    const response = await fetch(`${csrfUrl}/sanctum/csrf-cookie`, {
      method: "GET",
      credentials: "include",
      headers: { Accept: "application/json" },
    });

    if (!response.ok) {
      throw new Error("Gagal menginisialisasi keamanan logout.");
    }

    token = getCookie("XSRF-TOKEN");
  }

  if (!token) throw new Error("CSRF token tidak ditemukan.");
  return token;
}

const permissionLabels: Record<string, string> = {
  "product.view": "Melihat katalog produk",
  "product.update": "Mengubah informasi produk",
  "transaction.view": "Melihat riwayat transaksi",
  "transaction.create": "Membuat transaksi",
  "transaction.payment": "Memproses pembayaran",
  "transaction.refund": "Memproses refund",
  "transaction.status.update": "Mengubah status pesanan",
  "expense.view": "Melihat pengeluaran",
  "expense.create": "Menambah pengeluaran",
  "inventory.view": "Melihat inventaris",
};

export default function StaffWorkspacePage() {
  const [user, setUser] = useState<SessionUser | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [loggingOut, setLoggingOut] = useState(false);
  const [logoutError, setLogoutError] = useState("");

  useEffect(() => {
    let active = true;

    async function loadSession() {
      try {
        const response = await fetch(`${API_URL}/me`, {
          method: "GET",
          credentials: "include",
          headers: { Accept: "application/json" },
          cache: "no-store",
        });

        if (response.status === 401) {
          window.location.replace("/");
          return;
        }

        const payload = await response.json().catch(() => ({}));
        if (!response.ok || !payload.user) {
          throw new Error(payload.message || "Sesi pengguna tidak dapat diverifikasi.");
        }

        if (!active) return;

        const currentUser = payload.user as SessionUser;
        if (currentUser.role === "owner") {
          window.location.replace("/dashboard");
          return;
        }

        if (!["admin", "staff"].includes(currentUser.role)) {
          throw new Error("Role akun tidak memiliki akses ke workspace ini.");
        }

        setUser(currentUser);
      } catch (err) {
        if (active) {
          setError(
            err instanceof Error
              ? err.message
              : "Gagal memverifikasi sesi. Coba muat ulang halaman."
          );
        }
      } finally {
        if (active) setLoading(false);
      }
    }

    void loadSession();
    return () => {
      active = false;
    };
  }, []);

  const permissions = useMemo(
    () => new Set(user?.permissions || []),
    [user]
  );

  const canUsePos =
    permissions.has("product.view") &&
    permissions.has("transaction.create") &&
    permissions.has("transaction.payment");
  const canViewHistory = permissions.has("transaction.view");

  async function handleLogout() {
    if (loggingOut) return;

    setLoggingOut(true);
    setLogoutError("");

    try {
      const csrfToken = await getCsrfToken();
      const response = await fetch(`${API_URL}/logout`, {
        method: "POST",
        credentials: "include",
        headers: {
          Accept: "application/json",
          "X-XSRF-TOKEN": csrfToken,
        },
      });

      const payload = await response.json().catch(() => ({}));
      if (!response.ok) {
        throw new Error(payload.message || "Logout gagal. Coba lagi.");
      }

      window.location.replace("/");
    } catch (err) {
      setLogoutError(
        err instanceof Error ? err.message : "Logout gagal. Coba lagi."
      );
      setLoggingOut(false);
    }
  }

  if (loading) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f5eee5] px-5 text-[#543923]">
        <div className="rounded-2xl border border-[#ead9c8] bg-white px-6 py-5 text-sm shadow-sm">
          Memverifikasi sesi dan hak akses...
        </div>
      </main>
    );
  }

  if (error || !user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f5eee5] px-5 text-[#543923]">
        <section className="w-full max-w-md rounded-2xl border border-[#ead9c8] bg-white p-6 shadow-sm">
          <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#a47b5d]">
            LABOR_STATION
          </p>
          <h1 className="mt-3 text-xl font-bold">Workspace tidak tersedia</h1>
          <p role="alert" className="mt-2 text-sm text-[#80664e]">
            {error || "Sesi pengguna belum dapat diverifikasi."}
          </p>
          <button
            type="button"
            onClick={() => window.location.reload()}
            className="mt-5 rounded-xl bg-[#4b2d1c] px-4 py-3 text-sm font-bold text-white"
          >
            Coba lagi
          </button>
        </section>
      </main>
    );
  }

  return (
    <main className="min-h-screen bg-[#f5eee5] text-[#382315]">
      <header className="border-b border-[#ead9c8] bg-[#fffaf5]">
        <div className="mx-auto flex max-w-6xl flex-col gap-4 px-5 py-6 sm:flex-row sm:items-center sm:justify-between md:px-8">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.22em] text-[#a47b5d]">
              LABOR_STATION · TEAM WORKSPACE
            </p>
            <h1 className="mt-2 text-2xl font-extrabold">Ruang Kerja</h1>
            <p className="mt-1 text-sm text-[#92745d]">
              Akses operasional sesuai izin akun yang diberikan.
            </p>
          </div>
          <div className="flex flex-wrap items-center gap-3">
            <div className="rounded-2xl border border-[#ead9c8] bg-white px-4 py-3">
              <p className="text-sm font-bold">{user.name}</p>
              <p className="mt-0.5 text-xs capitalize text-[#92745d]">
                {user.role} · {user.email}
              </p>
            </div>
            <button
              type="button"
              onClick={handleLogout}
              disabled={loggingOut}
              className="rounded-xl border border-[#d9c1aa] bg-white px-4 py-3 text-sm font-bold text-[#694329] transition hover:bg-[#faf4ed] disabled:cursor-not-allowed disabled:opacity-60"
            >
              {loggingOut ? "Keluar..." : "Keluar"}
            </button>
          </div>
        </div>
      </header>

      {logoutError && (
        <p role="alert" className="mx-auto mt-4 max-w-6xl px-5 text-sm font-medium text-red-700 md:px-8">
          {logoutError}
        </p>
      )}
      <div className="mx-auto grid max-w-6xl gap-6 px-5 py-8 md:grid-cols-[1.2fr_0.8fr] md:px-8">
        <section>
          <div className="mb-4">
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#a47b5d]">
              Operasional
            </p>
            <h2 className="mt-1 text-xl font-bold">Menu kerja</h2>
          </div>

          <div className="grid gap-4 sm:grid-cols-2">
            {canUsePos ? (
              <Link
                href="/dashboard/transactions"
                className="group rounded-2xl border border-[#d9c1aa] bg-[#4b2d1c] p-5 text-white shadow-sm transition hover:-translate-y-0.5 hover:bg-[#5b3824] focus:outline-none focus:ring-2 focus:ring-[#9b7655] focus:ring-offset-2"
              >
                <span className="text-2xl" aria-hidden="true">☕</span>
                <h3 className="mt-4 font-bold">Kasir & Transaksi</h3>
                <p className="mt-1 text-sm text-[#f0dfcf]">
                  Buat pesanan, pilih kanal penjualan, dan proses pembayaran.
                </p>
                <span className="mt-5 inline-block text-xs font-bold text-[#f3c99e]">
                  Buka kasir →
                </span>
              </Link>
            ) : (
              <div className="rounded-2xl border border-dashed border-[#d9c1aa] bg-white p-5">
                <span className="text-2xl" aria-hidden="true">☕</span>
                <h3 className="mt-4 font-bold">Kasir & Transaksi</h3>
                <p className="mt-1 text-sm text-[#80664e]">
                  Belum dapat dibuka. Kasir membutuhkan izin katalog, membuat transaksi, dan pembayaran.
                </p>
                <p className="mt-4 text-xs font-semibold text-[#a05b2b]">
                  Menunggu permission dari Owner
                </p>
              </div>
            )}

            {canViewHistory ? (
              <Link
                href="/dashboard/history"
                className="rounded-2xl border border-[#ead9c8] bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:border-[#c7a98d] focus:outline-none focus:ring-2 focus:ring-[#9b7655] focus:ring-offset-2"
              >
                <span className="text-2xl" aria-hidden="true">▤</span>
                <h3 className="mt-4 font-bold">Riwayat Transaksi</h3>
                <p className="mt-1 text-sm text-[#80664e]">
                  Lihat daftar transaksi yang dapat diakses akun.
                </p>
                <span className="mt-5 inline-block text-xs font-bold text-[#805638]">
                  Buka riwayat →
                </span>
              </Link>
            ) : (
              <div className="rounded-2xl border border-dashed border-[#d9c1aa] bg-white p-5">
                <span className="text-2xl" aria-hidden="true">▤</span>
                <h3 className="mt-4 font-bold">Riwayat Transaksi</h3>
                <p className="mt-1 text-sm text-[#80664e]">
                  Akun ini belum memiliki izin untuk melihat transaksi.
                </p>
              </div>
            )}
          </div>
        </section>

        <aside className="rounded-2xl border border-[#ead9c8] bg-white p-5 shadow-sm">
          <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#a47b5d]">
            Akses akun
          </p>
          <h2 className="mt-1 text-lg font-bold">Permission aktif</h2>
          <p className="mt-1 text-sm text-[#80664e]">
            Daftar ini berasal dari sesi server, bukan input dari browser.
          </p>

          {user.permissions.length > 0 ? (
            <ul className="mt-5 space-y-3">
              {user.permissions.map((permission) => (
                <li key={permission} className="flex items-start gap-2 text-sm">
                  <span className="mt-0.5 text-green-700" aria-hidden="true">✓</span>
                  <span>
                    <span className="block font-semibold text-[#543923]">
                      {permissionLabels[permission] || permission}
                    </span>
                    <span className="text-xs text-[#98785e]">{permission}</span>
                  </span>
                </li>
              ))}
            </ul>
          ) : (
            <p className="mt-5 rounded-xl bg-[#faf4ed] p-3 text-sm text-[#80664e]">
              Belum ada permission khusus yang diberikan kepada akun ini.
            </p>
          )}

          <div className="mt-6 rounded-xl bg-[#faf4ed] p-3 text-xs leading-5 text-[#80664e]">
            Butuh akses tambahan? Hubungi Owner untuk mengatur permission akun.
            Workspace ini tidak dapat menaikkan hak akses sendiri.
          </div>
        </aside>
      </div>
    </main>
  );
}
