<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PermissionWriteLockMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    private function staffWithPermission(string $slug): User
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Permission Middleware Staff',
            'email' => 'permission-middleware@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);

        $permission = Permission::create([
            'name' => $slug,
            'slug' => $slug,
        ]);

        $user->permissions()->attach($permission->id, [
            'granted_by' => $user->id,
        ]);

        return $user;
    }

    public function test_mutating_permission_middleware_holds_transaction_during_the_protected_action(): void
    {
        $user = $this->staffWithPermission('expense.create');
        $request = Request::create('/api/expenses', 'POST');
        $request->setUserResolver(fn () => $user);

        $baselineTransactionLevel = DB::transactionLevel();
        $wasInsideTransaction = false;

        $response = (new EnsureUserHasPermission())->handle(
            $request,
            function (Request $request) use (&$wasInsideTransaction, $baselineTransactionLevel) {
                $wasInsideTransaction = DB::transactionLevel() > $baselineTransactionLevel;

                return response()->json(['ok' => true]);
            },
            'expense.create'
        );

        $this->assertTrue($wasInsideTransaction);
        $this->assertSame($baselineTransactionLevel, DB::transactionLevel());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_read_permission_middleware_does_not_hold_a_write_transaction(): void
    {
        $user = $this->staffWithPermission('expense.view');
        $request = Request::create('/api/expenses', 'GET');
        $request->setUserResolver(fn () => $user);

        $baselineTransactionLevel = DB::transactionLevel();
        $wasInsideTransaction = true;

        $response = (new EnsureUserHasPermission())->handle(
            $request,
            function (Request $request) use (&$wasInsideTransaction, $baselineTransactionLevel) {
                $wasInsideTransaction = DB::transactionLevel() > $baselineTransactionLevel;

                return response()->json(['ok' => true]);
            },
            'expense.view'
        );

        $this->assertFalse($wasInsideTransaction);
        $this->assertSame($baselineTransactionLevel, DB::transactionLevel());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_revoked_permission_is_rejected_before_mutating_action_runs(): void
    {
        $user = $this->staffWithPermission('expense.create');
        $user->permissions()->detach();

        $request = Request::create('/api/expenses', 'POST');
        $request->setUserResolver(fn () => $user);

        $baselineTransactionLevel = DB::transactionLevel();
        $actionRan = false;

        $response = (new EnsureUserHasPermission())->handle(
            $request,
            function (Request $request) use (&$actionRan) {
                $actionRan = true;

                return response()->json(['ok' => true]);
            },
            'expense.create'
        );

        $this->assertFalse($actionRan);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame($baselineTransactionLevel, DB::transactionLevel());
    }
}
