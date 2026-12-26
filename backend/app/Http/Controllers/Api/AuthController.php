<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    // Bcrypt hash of a discarded random value; used only to equalize failed-login work.
    private const DUMMY_PASSWORD_HASH = '$2y$12$UHq56Tibba0MIoiTZ9Yu/uZaPOBMtsCAP1LMLTB.O9KzU2UuwFRbm';
    /**
     * Menyimpan catatan aktivitas autentikasi.
     */
    private function writeAuditLog(
        Request $request,
        ?int $userId,
        string $action,
        array $metadata = []
    ): void {
        AuditLog::create([
            'user_id' => $userId,
            'action' => $action,
            'entity_type' => 'AUTH',
            'entity_id' => null,
            'metadata' => array_merge($metadata, [
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]),
            'created_at' => now(),
        ]);
    }

    /**
     * Login menggunakan session Laravel.
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            // Bound input size before performing an expensive password hash check.
            'password' => ['required', 'string', 'max:1024'],
        ]);

        $user = User::with('role')
            ->where('email', $credentials['email'])
            ->first();

        // Always perform one password verification, including for unknown emails,
        // to reduce account-enumeration timing differences.
        $storedPasswordHash = $user?->password
            ?? self::DUMMY_PASSWORD_HASH;

        $passwordMatches = Hash::check(
            $credentials['password'],
            $storedPasswordHash
        );

        // bcrypt only considers the first 72 bytes of its input. Reject longer
        // login strings even if the first 72 bytes match. Argon2 is unaffected.
        $passwordExceedsBcryptLimit = $user
            && (Hash::info($user->password)['algoName'] ?? null) === 'bcrypt'
            && strlen($credentials['password']) > 72;

        // LOGIN GAGAL
        if (
            !$user ||
            $passwordExceedsBcryptLimit ||
            !$passwordMatches
        ) {
            $this->writeAuditLog(
                $request,
                $user?->id,
                'LOGIN_FAILED',
                [
                    'email' => $credentials['email'],
                    'reason' => 'Invalid credentials',
                ]
            );

            throw ValidationException::withMessages([
                'email' => ['Email atau password tidak valid.'],
            ]);
        }

        // BLOKIR AKUN TANPA ROLE
        if (!$user->role) {
            $this->writeAuditLog(
                $request,
                $user->id,
                'LOGIN_BLOCKED',
                [
                    'email' => $user->email,
                    'reason' => 'Account has no assigned role',
                ]
            );

            return response()->json([
                'message' => 'Akun belum memiliki role.',
            ], 403);
        }

        // LOGIN MENGGUNAKAN SESSION WEB
        Auth::guard('web')->login($user);

        // Regenerasi session untuk mencegah session fixation.
        $request->session()->regenerate();

        // CATAT LOGIN BERHASIL
        $this->writeAuditLog(
            $request,
            $user->id,
            'LOGIN_SUCCESS',
            [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->slug,
            ]
        );

        return response()->json([
            'message' => 'Login berhasil.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->slug,
            ],
        ], 200);
    }

    /**
     * Logout pengguna dan mengakhiri session.
     */
    public function logout(Request $request)
    {
        $user = $request->user()->load('role');

        // CATAT LOGOUT SEBELUM SESSION DIHAPUS
        $this->writeAuditLog(
            $request,
            $user->id,
            'LOGOUT',
            [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role?->slug,
            ]
        );

        $currentToken = $user->currentAccessToken();

        // Jika menggunakan Personal Access Token, hapus token aktif.
        if ($currentToken instanceof PersonalAccessToken) {
            $currentToken->delete();
        } else {
            // Jika menggunakan session SPA, akhiri session.
            Auth::guard('web')->logout();

            $request->session()->invalidate();

            $request->session()->regenerateToken();
        }

        return response()->json([
            'message' => 'Logout berhasil.',
        ]);
    }

    /**
     * Informasi pengguna yang sedang login.
     */
    public function me(Request $request)
    {
        $user = $request->user()->load('role');

        // This is display metadata only. Every protected API route and
        // sensitive mutation continues to enforce authorization server-side.
        $permissions = $user->role?->slug === 'owner'
            ? Permission::query()->orderBy('slug')->pluck('slug')->all()
            : $user->permissions()->orderBy('slug')->pluck('slug')->all();

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role?->slug,
                'permissions' => $permissions,
            ],
        ]);
    }
}