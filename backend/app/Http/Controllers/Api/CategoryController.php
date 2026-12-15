<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    /**
     * Menampilkan daftar kategori.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeCategoryAccess($request);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive,all'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $categories = Category::query()
            ->withCount('products')
            ->when(
                !empty($validated['search']),
                function ($query) use ($validated) {
                    $search = $validated['search'];

                    $pattern = '%' . mb_strtolower($search) . '%';

                    $query->where(function ($subQuery) use ($pattern) {
                        $subQuery
                            ->whereRaw('LOWER(name) LIKE ?', [$pattern])
                            ->orWhereRaw('LOWER(slug) LIKE ?', [$pattern]);
                    });
                }
            )
            ->when(
                ($validated['status'] ?? 'all') !== 'all',
                function ($query) use ($validated) {
                    $query->where(
                        'is_active',
                        ($validated['status'] ?? 'all') === 'active'
                    );
                }
            )
            ->orderBy('name')
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

        return response()->json([
            'message' => 'Daftar kategori berhasil diambil.',
            'data' => $categories,
        ]);
    }

    /**
     * Menampilkan detail kategori.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $this->authorizeCategoryAccess($request);

        $category = Category::withCount('products')
            ->findOrFail($id);

        return response()->json([
            'message' => 'Detail kategori berhasil diambil.',
            'data' => $category,
        ]);
    }

    /**
     * Menambahkan kategori baru.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeCategoryAccess($request);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                'unique:categories,name',
            ],
            'description' => [
                'nullable',
                'string',
                'max:5000',
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        $category = DB::transaction(function () use ($validated, $request) {
            $this->lockAuthorizedActor($request);

            $category = Category::create([
                'name' => $validated['name'],
                'slug' => $this->generateCategorySlug(
                    $validated['name']
                ),
                'description' => $validated['description'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
            ]);

            $this->writeAuditLog(
                $request,
                'CREATE_CATEGORY',
                $category,
                [
                    'name' => $category->name,
                    'slug' => $category->slug,
                ]
            );

            return $category;
        });

        return response()->json([
            'message' => 'Kategori berhasil ditambahkan.',
            'data' => $category,
        ], 201);
    }

    /**
     * Memperbarui kategori.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorizeCategoryAccess($request);

        $category = Category::findOrFail($id);

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:100',
                Rule::unique('categories', 'name')
                    ->ignore($category->id),
            ],
            'description' => [
                'sometimes',
                'nullable',
                'string',
                'max:5000',
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        $updatedCategory = DB::transaction(
            function () use ($id, $validated, $request) {
                $this->lockAuthorizedActor($request);

                $category = Category::query()
                    ->lockForUpdate()
                    ->findOrFail($id);

                $before = $category->toArray();

                $categoryData = $validated;

                if (isset($categoryData['name'])) {
                    $categoryData['slug'] =
                        $this->generateCategorySlug(
                            $categoryData['name'],
                            $category->id
                        );
                }

                $category->update($categoryData);

                $this->writeAuditLog(
                    $request,
                    'UPDATE_CATEGORY',
                    $category,
                    [
                        'before' => $before,
                        'after' => $category->fresh()->toArray(),
                    ]
                );

                return $category->fresh()
                    ->loadCount('products');
            }
        );

        return response()->json([
            'message' => 'Kategori berhasil diperbarui.',
            'data' => $updatedCategory,
        ]);
    }

    /**
     * Menghapus kategori jika belum memiliki relasi produk.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->authorizeCategoryAccess($request);

        DB::transaction(function () use ($id, $request) {
            $this->lockAuthorizedActor($request);

            $category = Category::query()
                ->lockForUpdate()
                ->findOrFail($id);

            // Produk soft-deleted tetap memiliki relasi ke kategori.
            // Lock kategori membuat proses ini serial terhadap penetapan
            // kategori pada produk yang juga mengunci row kategori.
            if ($category->products()->withTrashed()->exists()) {
                abort(
                    422,
                    'Kategori tidak dapat dihapus karena masih memiliki produk. Nonaktifkan kategori jika sudah tidak digunakan.'
                );
            }

            $categoryData = [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
            ];

            $this->writeAuditLog(
                $request,
                'DELETE_CATEGORY',
                $category,
                $categoryData
            );

            $category->delete();
        });

        return response()->json([
            'message' => 'Kategori berhasil dihapus.',
        ]);
    }

    /**
     * Check the persisted actor before validation or category lookup.
     * Mutations retain the in-transaction lock and permission recheck.
     */
    private function authorizeCategoryAccess(Request $request): void
    {
        $authorized = DB::transaction(function () use ($request): bool {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail((int) $request->user()->id);

            return $actor->hasPermission('category.manage');
        });

        if (!$authorized) {
            abort(403, 'Kamu tidak memiliki izin untuk mengelola kategori.');
        }
    }

    /**
     * Lock aktor dan recheck permission di dalam transaksi mutasi.
     */
    private function lockAuthorizedActor(Request $request): User
    {
        $actor = User::query()
            ->with('role')
            ->lockForUpdate()
            ->findOrFail($request->user()->id);

        if (!$actor->hasPermission('category.manage')) {
            abort(403, 'Kamu tidak memiliki izin untuk mengelola kategori.');
        }

        return $actor;
    }

    /**
     * Membuat slug kategori yang unik.
     */
    private function generateCategorySlug(
        string $name,
        ?int $ignoreId = null
    ): string {
        $baseSlug = Str::slug($name);

        if ($baseSlug === '') {
            $baseSlug = 'kategori';
        }

        $slug = $baseSlug;
        $counter = 1;

        while (
            Category::query()
                ->where('slug', $slug)
                ->when(
                    $ignoreId,
                    fn ($query) => $query->where(
                        'id',
                        '!=',
                        $ignoreId
                    )
                )
                ->exists()
        ) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    /**
     * Mencatat aktivitas ke audit log.
     */
    private function writeAuditLog(
        Request $request,
        string $action,
        Category $category,
        array $metadata = []
    ): void {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'entity_type' => 'CATEGORY',
            'entity_id' => $category->id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}