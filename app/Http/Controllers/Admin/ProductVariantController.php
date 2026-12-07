<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductVariantResource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\VariantService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductVariantController extends Controller
{
    public function __construct(
        protected VariantService $variants,
    ) {}

    public function index(Product $product): JsonResponse
    {
        return response()->json([
            'data' => ProductVariantResource::collection(
                $product->variants()->orderBy('sort_order')->get()
            ),
        ]);
    }

    public function store(Request $request, Product $product): JsonResponse
    {
        $data = $this->validateVariant($request, $product);

        // السعر الفعّال: سعر الـ variant لو موجود، غير كده سعر المنتج
        $price = isset($data['price']) && $data['price'] !== null
            ? (float) $data['price']
            : (float) $product->price;

        $this->ensureDiscountBelowPrice($data, $price);

        // الـ variant الجديد يكون نشط افتراضياً لو ما اتبعتش is_active
        $data['is_active'] ??= true;

        try {
            $variant = \DB::transaction(function () use ($product, $data) {
                $lockedProduct = Product::whereKey($product->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $variant = $lockedProduct->variants()->create($data);

                $this->variants->syncProductStock($lockedProduct);

                return $variant;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'size' => __('نفس تركيبة المقاس/اللون موجودة بالفعل'),
            ]);
        }

        return response()->json([
            'data' => new ProductVariantResource($variant->fresh()),
        ], 201);
    }

    public function update(
        Request $request,
        Product $product,
        ProductVariant $variant
    ): JsonResponse {
        if ($variant->product_id !== $product->id) {
            abort(404);
        }

        $data = $this->validateVariant($request, $product, $variant->id);

        // السعر الفعّال: الجديد لو اتبعت، غير كده القديم، غير كده سعر المنتج
        if (isset($data['price']) && $data['price'] !== null) {
            $price = (float) $data['price'];
        } elseif ($variant->price !== null) {
            $price = (float) $variant->price;
        } else {
            $price = (float) $product->price;
        }

        $this->ensureDiscountBelowPrice($data, $price);

        try {
            $updatedVariant = \DB::transaction(function () use (
                $product,
                $variant,
                $data
            ) {
                $lockedProduct = Product::whereKey($product->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedVariant = ProductVariant::whereKey($variant->id)
                    ->where('product_id', $lockedProduct->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedVariant->update($data);

                $this->variants->syncProductStock($lockedProduct);

                return $lockedVariant;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'size' => __('نفس تركيبة المقاس/اللون موجودة بالفعل'),
            ]);
        }

        return response()->json([
            'data' => new ProductVariantResource($updatedVariant->fresh()),
        ]);
    }

    public function destroy(Product $product, ProductVariant $variant): JsonResponse
    {
        if ($variant->product_id !== $product->id) {
            abort(404);
        }

        $deletedCartItemsCount = 0;

        try {
            $result = \DB::transaction(function () use (
                $product,
                $variant,
                &$deletedCartItemsCount
            ) {
                $lockedProduct = Product::whereKey($product->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedVariant = ProductVariant::whereKey($variant->id)
                    ->where('product_id', $lockedProduct->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // لو عليه طلبات سابقة، نعطّله بدل ما نمسحه
                if ($lockedVariant->orderItems()->exists()) {
                    $lockedVariant->update(['is_active' => false]);
                    $this->variants->syncProductStock($lockedProduct);
                    return 'deactivated';
                }

                $deletedCartItemsCount = $lockedVariant->cartItems()->delete();
                $lockedVariant->delete();
                $this->variants->syncProductStock($lockedProduct);

                return 'deleted';
            });
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'تعذر حذف الـ variant، حاول مرة أخرى',
            ], 500);
        }

        if ($result === 'deactivated') {
            return response()->json([
                'message' => 'الـ variant مستخدم في أوردرات سابقة، تم تعطيله بدل الحذف',
            ]);
        }

        return response()->json([
            'message' => 'تم حذف الـ variant',
            'deleted_cart_items' => $deletedCartItemsCount,
        ]);
    }

    /** تحويل منتج simple لـ variants — لازم مجموع الـ stock يتطابق */
    public function convert(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'variants'                  => 'required|array|min:1',
            'variants.*.size'           => 'nullable|string|max:50',
            'variants.*.color'          => 'nullable|string|max:50',
            'variants.*.color_hex'      => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'variants.*.sku'            => 'nullable|string|max:100|distinct',
            'variants.*.stock'          => 'nullable|integer|min:0',
            'variants.*.quantity'       => 'nullable|integer|min:0',
            'variants.*.price'          => 'nullable|numeric|min:0.01',
            'variants.*.discount_price' => 'nullable|numeric|gt:0',
            'variants.*.sort_order'     => 'nullable|integer|min:0',
            'variants.*.is_active'      => 'nullable|boolean',
        ]);

        // quantity → stock + فحص الخصم
        foreach ($data['variants'] as $i => &$row) {
            if (!isset($row['stock']) && !isset($row['quantity'])) {
                throw ValidationException::withMessages([
                    "variants.$i.quantity" => 'quantity (أو stock) مطلوب',
                ]);
            }

            if (isset($row['quantity']) && !isset($row['stock'])) {
                $row['stock'] = $row['quantity'];
            }
            unset($row['quantity']);

            if (isset($row['discount_price']) && $row['discount_price'] !== null) {
                $base = isset($row['price']) ? (float) $row['price'] : (float) $product->price;
                if ((float) $row['discount_price'] >= $base) {
                    throw ValidationException::withMessages([
                        "variants.$i.discount_price" => 'سعر الخصم يجب أن يكون أقل من سعر الـ variant.',
                    ]);
                }
            }
        }
        unset($row);

        $this->variants->convertToVariants($product, $data['variants']);

        return response()->json([
            'message' => 'تم تحويل المنتج لـ variants',
            'data'    => ProductVariantResource::collection(
                $product->fresh()->variants()->orderBy('sort_order')->get()
            ),
        ]);
    }

    protected function validateVariant(Request $request, Product $product, ?int $ignoreId = null): array
    {
        $data = $request->validate([
            'size'           => 'nullable|string|max:50',
            'color'          => 'nullable|string|max:50',
            'color_hex'      => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'sku'            => ['nullable', 'string', 'max:100', Rule::unique('product_variants', 'sku')->ignore($ignoreId)],
            'stock'          => ['required_without:quantity', 'nullable', 'integer', 'min:0'],
            'quantity'       => ['required_without:stock', 'nullable', 'integer', 'min:0'],
            'price'          => 'nullable|numeric|min:0.01',
            'discount_price' => 'nullable|numeric|gt:0',
            'sort_order'     => 'nullable|integer|min:0',
            'is_active'      => 'nullable|boolean',
        ]);

        // quantity → stock
        if (isset($data['quantity']) && !isset($data['stock'])) {
            $data['stock'] = $data['quantity'];
        }
        unset($data['quantity']);

        return $data;
    }

    protected function ensureDiscountBelowPrice(array $data, float $price): void
    {
        if (
            array_key_exists('discount_price', $data)
            && $data['discount_price'] !== null
            && (float) $data['discount_price'] >= $price
        ) {
            throw ValidationException::withMessages([
                'discount_price' => 'سعر الخصم يجب أن يكون أقل من سعر الـ variant.',
            ]);
        }
    }
}