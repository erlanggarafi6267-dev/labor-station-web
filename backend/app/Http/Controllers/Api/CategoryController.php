<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    /**
     * Revalidasi izin di controller sebagai defense-in-depth.
     */
    private function authorizeCategoryManagement(Request $request): void
    {
        $actorId = (int) $request->user()->id;

        $authorized = DB::transaction(function () use ($actorId): bool {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            return $actor->hasPermission('category.manage');
        });

        if (!$authorized) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengelola kategori.'
            );
        }
    }

    /**
     * Menampilkan daftar kategori.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeCategoryManagement($request);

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

                    $query->where(function ($subQuery) use ($search) {
                        $subQuery
                            ->whereRaw('LOWER(name) LIKE ?', ['%' . mb_strtolower($search) . '%'])
                            ->orWhereRaw('LOWER(slug) LIKE ?', ['%' . mb_strtolower($search) . '%']);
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

        $categories->setCollection(
            $categories->getCollection()->map(
                fn (Category $category) => $this->categoryPayload($category)
            )
        );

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
        $this->authorizeCategoryManagement($request);

        $category = Category::withCount('products')
            ->findOrFail($id);

        return response()->json([
            'message' => 'Detail kategori berhasil diambil.',
            'data' => $this->categoryPayload($category),
        ]);
    }

    /**
     * Menambahkan kategori baru.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeCategoryManagement($request);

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
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        $category = DB::transaction(function () use ($validated, $request) {
            $this->assertCategoryManagementInTransaction($request);

            $category = Category::create([
                'name' => $validated['name'],
                'slug' => $this->generateCategorySlug($validated['name']),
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
            'data' => $this->categoryPayload($category),
        ], 201);
    }

    /**
     * Memperbarui kategori.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorizeCategoryManagement($request);

        $category = Category::findOrFail($id);

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:100',
                Rule::unique('categories', 'name')->ignore($category->id),
            ],
            'description' => [
                'sometimes',
                'nullable',
                'string',
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        $updatedCategory = DB::transaction(
            function () use ($id, $validated, $request) {
                $this->assertCategoryManagementInTransaction($request);

                $category = Category::query()
                    ->lockForUpdate()
                    ->findOrFail($id);

                $before = $category->toArray();
                $categoryData = $validated;

                if (isset($categoryData['name'])) {
                    $categoryData['slug'] = $this->generateCategorySlug(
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

                return $category->fresh()->loadCount('products');
            }
        );

        return response()->json([
            'message' => 'Kategori berhasil diperbarui.',
            'data' => $this->categoryPayload($updatedCategory),
        ]);
    }

    /**
     * Menghapus kategori jika belum memiliki relasi produk.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->authorizeCategoryManagement($request);

        $category = Category::findOrFail($id);

        $hasProducts = $category->products()
            ->withTrashed()
            ->exists();

        if ($hasProducts) {
            return response()->json([
                'message' => 'Kategori tidak dapat dihapus karena masih memiliki produk. Nonaktifkan kategori jika sudah tidak digunakan.',
            ], 422);
        }

        DB::transaction(function () use ($id, $request) {
            $this->assertCategoryManagementInTransaction($request);

            $category = Category::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if ($category->products()->withTrashed()->exists()) {
                abort(422, 'Kategori tidak dapat dihapus karena masih memiliki produk.');
            }

            $this->writeAuditLog(
                $request,
                'DELETE_CATEGORY',
                $category,
                [
                    'id' => $category->id,
                    'name' => $category->name,
                    'slug' => $category->slug,
                ]
            );

            $category->delete();
        });

        return response()->json([
            'message' => 'Kategori berhasil dihapus.',
        ]);
    }

    /**
     * Memastikan izin kategori tetap berlaku sampai operasi tulis selesai.
     * Pemanggil wajib berada di dalam DB::transaction().
     */
    private function assertCategoryManagementInTransaction(Request $request): void
    {
        $actor = User::query()
            ->with('role')
            ->lockForUpdate()
            ->findOrFail($request->user()->id);

        if (!$actor->hasPermission('category.manage')) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengelola kategori.'
            );
        }
    }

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
                    fn ($query) => $query->where('id', '!=', $ignoreId)
                )
                ->exists()
        ) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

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

    /**
     * Explicit API response contract; never serialize the Eloquent model directly.
     */
    private function categoryPayload(Category $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'description' => $category->description,
            'is_active' => (bool) $category->is_active,
            'products_count' => $category->products_count,
            'created_at' => $category->created_at,
            'updated_at' => $category->updated_at,
        ];
    }


}
