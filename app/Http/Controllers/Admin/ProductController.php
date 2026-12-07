<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\AuditLog;
use App\Models\Product;
use App\Services\FileUploadService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Services\VariantService;

class ProductController extends Controller
{
        public function __construct(
        protected FileUploadService $fileUploadService,
        protected VariantService $variants,
    ) {}

    public function index(Request $request)
    {
        $request->validate([
            'search'      => 'nullable|string|max:100',
            'category_id' => 'nullable|integer|exists:categories,id',
            'is_active'   => 'nullable|boolean',
        ]);

        $products = Product::with('category')
            ->withCount('variants')
            ->when($request->search, fn ($q) => $q->where('name', 'like', "%{$request->search}%"))
            ->when($request->category_id, fn ($q) => $q->where('category_id', $request->category_id))
            ->when($request->is_active !== null, fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->latest()
            ->paginate(10);

        return response()->json($products);
    }

        public function store(Request $request)
    {
        $data = $request->validate([
            'category_id'          => 'required|exists:categories,id',
            'brand_id'             => ['nullable', Rule::exists('brands', 'id')->whereNull('deleted_at')],
            'name'                 => 'required|string|max:255',
            'name_en'              => 'nullable|string|max:255',
            'description'          => 'nullable|string',
            'description_en'       => 'nullable|string',
            'short_description'    => 'nullable|string',
            'short_description_en' => 'nullable|string',
            'slug'                 => ['nullable', 'string', 'max:255', 'alpha_dash', Rule::unique('products', 'slug')],
            'price'                => 'required|numeric|min:0.01',
            'discount_price'       => 'nullable|numeric|gt:0',
            'stock'                => 'required_without:variants|nullable|integer|min:0',
            'sku'                  => 'nullable|string|unique:products,sku',
            'images'               => 'nullable|array',
            'images.*'             => 'image|mimes:jpg,jpeg,png,webp|max:2048|dimensions:max_width=4096,max_height=4096',
            'is_featured'          => 'boolean',
            'is_active'            => 'boolean',
            ...$this->variantRules(),
        ]);

        // الخصم لازم يكون أقل من السعر
        if (
            array_key_exists('discount_price', $data)
            && $data['discount_price'] !== null
            && (float) $data['discount_price'] >= (float) $data['price']
        ) {
            throw ValidationException::withMessages([
                'discount_price' => 'سعر الخصم يجب أن يكون أكبر من صفر وأقل من السعر الأساسي.',
            ]);
        }

        $variantRows = $this->extractVariants($data, (float) $data['price']);

        // الـ stock بيتحسب من الـ variants بعد إنشائها
        $data['stock'] = $variantRows !== null ? 0 : ($data['stock'] ?? 0);

        $data['slug'] = !empty($data['slug'])
            ? Str::slug($data['slug'])
            : $this->uniqueSlug($data['name']);

        $uploaded = [];

        try {
            if ($request->hasFile('images')) {
                $uploaded = $this->fileUploadService->uploadMultiple(
                    $request->file('images'),
                    'products'
                );
                $data['images'] = $uploaded;
            }

            $product = DB::transaction(function () use ($data, $variantRows) {
                $product = Product::create($data);

                if (!empty($variantRows)) {
                    $this->syncVariants($product, $variantRows);
                }

                return $product;
            });
        } catch (UniqueConstraintViolationException $e) {
            foreach ($uploaded as $path) {
                $this->fileUploadService->delete($path);
            }

            throw ValidationException::withMessages([
                'slug' => __('الرابط المختصر (slug) مستخدم بالفعل'),
            ]);
        } catch (\Throwable $e) {
            foreach ($uploaded as $path) {
                $this->fileUploadService->delete($path);
            }

            throw $e;
        }

        AuditLog::record('product.created', $product, ['name' => $product->name]);
        HomeController::flush();

        return new ProductResource(
            $product->fresh()->load(['category', 'variants'])->loadCount('variants')
        );
    }

       public function update(Request $request, Product $product)
    {
        // لو المنتج عنده variants، الـ stock بيتحسب من الـ variants، امنع التعديل اليدوي
        // (إلا لو الـ variants نفسها مبعوتة في نفس الريكوست)
        if (
            !$request->has('variants')
            && $request->filled('stock')
            && $product->variants()->exists()
        ) {
            throw ValidationException::withMessages([
                'stock' => __('المنتج عنده variants، عدّل مخزون الـ variant نفسه، الـ stock هنا محسوب تلقائياً'),
            ]);
        }

        $data = $request->validate([
            'category_id'          => 'sometimes|exists:categories,id',
            'brand_id'             => ['nullable', Rule::exists('brands', 'id')->whereNull('deleted_at')],
            'name'                 => 'sometimes|string|max:255',
            'name_en'              => 'nullable|string|max:255',
            'description'          => 'nullable|string',
            'description_en'       => 'nullable|string',
            'short_description'    => 'nullable|string',
            'short_description_en' => 'nullable|string',
            'slug'                 => ['nullable', 'string', 'max:255', 'alpha_dash', Rule::unique('products', 'slug')->ignore($product->id)],
            'price'                => 'sometimes|numeric|min:0.01',
            'discount_price'       => 'nullable|numeric|gt:0',
            'stock'                => 'sometimes|integer|min:0',
            'sku'                  => 'nullable|string|unique:products,sku,' . $product->id,
            'images'               => 'nullable|array',
            'images.*'             => 'image|mimes:jpg,jpeg,png,webp|max:2048|dimensions:max_width=4096,max_height=4096',
            'remove_images'        => 'nullable|array',
            'remove_images.*'      => 'string',
            'is_featured'          => 'boolean',
            'is_active'            => 'boolean',
            ...$this->variantRules(),
        ]);

        // مقارنة الخصم بالسعر الفعّال (الجديد لو اتبعت، أو القديم)
        $effectivePrice = (float) ($data['price'] ?? $product->price);

        if (
            array_key_exists('discount_price', $data)
            && $data['discount_price'] !== null
            && (float) $data['discount_price'] >= $effectivePrice
        ) {
            throw ValidationException::withMessages([
                'discount_price' => 'سعر الخصم يجب أن يكون أكبر من صفر وأقل من السعر الأساسي.',
            ]);
        }

        $variantRows = $this->extractVariants($data, $effectivePrice);

        // مع الـ variants الـ stock محسوب تلقائياً
        if ($variantRows !== null) {
            unset($data['stock']);
        }

        /*
         * الـ slug بيفضل ثابت لو الاسم اتغيّر، عشان روابط SEO ما تتكسرش.
         * تغييره يتم فقط لو الأدمن بعت slug صريح.
         */
        if (!empty($data['slug'])) {
            $data['slug'] = Str::slug($data['slug']);
        } else {
            unset($data['slug']);
        }

        // الصور: مسح المطلوب + رفع الجديد، مع الإبقاء على الباقي
        $current = $product->images ?? [];

        $toRemove = array_values(array_intersect($request->input('remove_images', []), $current));
        $current = array_values(array_diff($current, $toRemove));

        $uploaded = [];

        if ($request->hasFile('images')) {
            $uploaded = $this->fileUploadService->uploadMultiple($request->file('images'), 'products');
            $current = array_merge($current, $uploaded);
        }

        unset($data['images'], $data['remove_images']);

        if ($request->hasFile('images') || !empty($toRemove)) {
            $data['images'] = $current;
        }

        try {
            DB::transaction(function () use ($product, $data, $variantRows) {
                $product->update($data);

                // null = الـ variants ما اتبعتتش، سيبها زي ما هي
                if ($variantRows !== null) {
                    $this->syncVariants($product, $variantRows);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            foreach ($uploaded as $path) {
                $this->fileUploadService->delete($path);
            }

            throw ValidationException::withMessages([
                'slug' => __('الرابط المختصر (slug) مستخدم بالفعل'),
            ]);
        } catch (\Throwable $e) {
            foreach ($uploaded as $path) {
                $this->fileUploadService->delete($path);
            }

            throw $e;
        }

        // الحذف من القرص بعد نجاح التحديث فقط.
        foreach ($toRemove as $path) {
            $this->fileUploadService->delete($path);
        }

        AuditLog::record('product.updated', $product, ['name' => $product->name]);
        HomeController::flush();

        return new ProductResource(
            $product->fresh()->load(['category', 'variants'])->loadCount('variants')
        );
    }

   
public function destroy(Product $product)
{
    $result = DB::transaction(function () use ($product) {
        // قفل المنتج لتجنب تعارض الحذف مع عملية إنشاء طلب
        $product = Product::whereKey($product->id)
            ->lockForUpdate()
            ->firstOrFail();

        $productName = $product->name;

        // لو المنتج مرتبط بطلبات سابقة، نعطّله فقط
        if ($product->orderItems()->exists()) {
            $product->update([
                'is_active' => false,
            ]);

            AuditLog::record(
                'product.deactivated',
                $product,
                [
                    'name' => $productName,
                    'reason' => 'has_previous_orders',
                ]
            );

            return [
                'action' => 'deactivated',
            ];
        }

        // لو مفيش طلبات سابقة، نعمل Soft Delete
        $product->delete();

        AuditLog::record(
            'product.deleted',
            $product,
            ['name' => $productName]
        );

        return [
            'action' => 'deleted',
        ];
    });

    HomeController::flush();

    if ($result['action'] === 'deactivated') {
        return response()->json([
            'message' => 'المنتج مرتبط بطلبات سابقة، لذلك تم تعطيله بدلًا من حذفه.',
            'action' => 'deactivated',
        ]);
    }

    return response()->json([
        'message' => 'تم حذف المنتج بنجاح.',
        'action' => 'deleted',
    ]);
}

    /**
     * slug فريد مع تجاهل السجلات المحذوفة soft-delete.
     */
    protected function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name);

        if ($base === '') {
            $base = 'product-' . Str::random(8);
        }

        $slug = $base;
        $i = 1;

        while (
            Product::withTrashed()
                ->where('slug', $slug)
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }
  
  
      /** قواعد الـ variants المشتركة بين store و update */
    protected function variantRules(): array
    {
        return [
            'variants'                  => 'nullable|array',
            'variants.*.id'             => 'nullable|integer',
            'variants.*.size'           => 'nullable|string|max:50',
            'variants.*.color'          => 'nullable|string|max:50',
            'variants.*.color_hex'      => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'variants.*.quantity'       => 'required|integer|min:0',
            'variants.*.price'          => 'nullable|numeric|min:0.01',
            'variants.*.discount_price' => 'nullable|numeric|gt:0',
            'variants.*.sort_order'     => 'nullable|integer|min:0|max:65535',
        ];
    }

    /**
     * يشيل variants من الـ $data ويتحقق منها.
     * بيرجع null لو الـ variants ما اتبعتتش (يعني: ما تلمسهاش).
     */
    protected function extractVariants(array &$data, float $productPrice): ?array
    {
        if (!array_key_exists('variants', $data) || !is_array($data['variants'])) {
            unset($data['variants']);
            return null;
        }

        $rows = array_values($data['variants']);
        unset($data['variants']);

        $seen = [];

        foreach ($rows as $i => $row) {
            // منع تكرار نفس المقاس + اللون (MySQL case-insensitive)
            $key = mb_strtolower(trim((string) ($row['size'] ?? ''))) . '|' . mb_strtolower(trim((string) ($row['color'] ?? '')));

            if (isset($seen[$key])) {
                throw ValidationException::withMessages([
                    "variants.$i.size" => __('نفس تركيبة المقاس/اللون مكررة في الطلب'),
                ]);
            }
            $seen[$key] = true;

            // الخصم لازم يكون أقل من سعر الـ variant (أو سعر المنتج لو الـ variant من غير سعر)
            $discount = $row['discount_price'] ?? null;

            if ($discount !== null) {
                $base = isset($row['price']) ? (float) $row['price'] : $productPrice;

                if ((float) $discount >= $base) {
                    throw ValidationException::withMessages([
                        "variants.$i.discount_price" => 'سعر الخصم يجب أن يكون أقل من سعر الـ variant.',
                    ]);
                }
            }
        }

        return $rows;
    }

    /**
     * مزامنة الـ variants بالـ id: موجود يتعدّل، من غير id يتضاف، غايب يتمسح.
     * الغايب اللي عليه طلبات سابقة بيتعطّل بدل المسح.
     * لازم تتنادى جوه DB::transaction.
     */
    protected function syncVariants(Product $product, array $rows): void
    {
        $locked = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();

        $existing = $locked->variants()->lockForUpdate()->get()->keyBy('id');

        // التأكد إن كل id تابع للمنتج ده
        $keptIds = [];

        foreach ($rows as $i => $row) {
            $id = $row['id'] ?? null;

            if ($id !== null) {
                if (!$existing->has((int) $id)) {
                    throw ValidationException::withMessages([
                        "variants.$i.id" => __('الـ variant ده مش تابع للمنتج'),
                    ]);
                }

                $keptIds[] = (int) $id;
            }
        }

        try {
            // 1) مسح/تعطيل الغايب أولاً (عشان ما يحصلش تعارض في combination_key)
            foreach ($existing->except($keptIds) as $variant) {
                if ($variant->orderItems()->exists()) {
                    $variant->update(['is_active' => false]);
                } else {
                    $variant->cartItems()->delete();
                    $variant->delete();
                }
            }

            // 2) تعديل وإضافة
            foreach ($rows as $i => $row) {
                $attrs = [
                    'size'           => $row['size'] ?? null,
                    'color'          => $row['color'] ?? null,
                    'color_hex'      => $row['color_hex'] ?? null,
                    'stock'          => (int) $row['quantity'],
                    'price'          => $row['price'] ?? null,
                    'discount_price' => $row['discount_price'] ?? null,
                    'sort_order'     => $row['sort_order'] ?? $i,
                ];

                if (!empty($row['id'])) {
                    $existing[(int) $row['id']]->update($attrs);
                } else {
                    $locked->variants()->create($attrs + ['is_active' => true]);
                }
            }
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'variants' => __('نفس تركيبة المقاس/اللون موجودة بالفعل'),
            ]);
        }

        $this->variants->syncProductStock($locked);
    }
}