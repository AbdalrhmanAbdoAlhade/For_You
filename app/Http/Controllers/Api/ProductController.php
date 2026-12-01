<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Http\Resources\ProductVariantResource;
use App\Models\Product;
use Illuminate\Http\Request;
use App\Http\Resources\UserResource;
use App\Services\PromotionalLinkService;
use App\Models\Brand;

class ProductController extends Controller
{
    /** variants المنتج للـ public (product details) */
    public function variants(Product $product)
    {
        if (!$product->is_active) {
            abort(404);
        }

        return ProductVariantResource::collection(
            $product->variants()->active()->ordered()->get()
        );
    }

  public function index(Request $request)
{
    $filters = $request->validate([
        'search'      => 'nullable|string|max:100',
        'category_id' => 'nullable|integer|exists:categories,id',
        'brand_id'    => 'nullable|integer|exists:brands,id',
        'featured'    => 'nullable|boolean',
        'min_price'   => 'nullable|numeric|min:0',
        'max_price'   => 'nullable|numeric|min:0',
        'sort'        => 'nullable|in:best_match,popular,price_asc,price_desc,newest,oldest',
        'per_page'    => 'nullable|integer|min:1',
    ]);

    $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 50);
    $search = $filters['search'] ?? null;

    $products = Product::active()
        ->withCount('variants')
        ->with(['category', 'styledBy'])
        ->when($filters['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
        ->when($filters['brand_id'] ?? null, fn ($q, $id) => $q->where('brand_id', $id))
        ->when($search, function ($q) use ($search) {
            $q->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('name_en', 'like', "%{$search}%")
                    ->orWhere('description_en', 'like', "%{$search}%");
            });
        })
        ->when(
            ($filters['featured'] ?? false) === true,
            fn ($q) => $q->featured()
        )
        ->when(isset($filters['min_price']), function ($q) use ($filters) {
            $q->whereRaw(
                'COALESCE(CASE WHEN discount_price > 0 AND discount_price < price THEN discount_price ELSE NULL END, price) >= ?',
                [(float) $filters['min_price']]
            );
        })
        ->when(isset($filters['max_price']), function ($q) use ($filters) {
            $q->whereRaw(
                'COALESCE(CASE WHEN discount_price > 0 AND discount_price < price THEN discount_price ELSE NULL END, price) <= ?',
                [(float) $filters['max_price']]
            );
        });

    $sort = $filters['sort'] ?? ($search ? 'best_match' : 'newest');

    match ($sort) {
        'best_match' => $search
            ? $this->applyBestMatchSort($products, $search)
            : $products->orderByDesc('reviews_count')->orderByDesc('rating_avg'),
        'popular' => $products->orderByDesc('reviews_count')->orderByDesc('rating_avg'),
        'price_asc' => $products->orderByRaw(
            'COALESCE(CASE WHEN discount_price > 0 AND discount_price < price THEN discount_price ELSE NULL END, price) ASC'
        ),
        'price_desc' => $products->orderByRaw(
            'COALESCE(CASE WHEN discount_price > 0 AND discount_price < price THEN discount_price ELSE NULL END, price) DESC'
        ),
        'newest' => $products->latest(),
        'oldest' => $products->oldest(),
        default  => $products->latest(),
    };

    $paginator = $products->paginate($perPage);
    app(PromotionalLinkService::class)->attachRefs($paginator->getCollection());

    $response = ProductResource::collection($paginator);

    // إحصائيات البراند (لما الفلتر brand_id يكون موجود)
    if (!empty($filters['brand_id'])) {
        $viewerId = $request->user('sanctum')?->id;

        $brand = Brand::query()
            ->withCount([
                'followers',
                'products as products_count' => fn ($q) => $q->where('is_active', true),
            ])
            ->when($viewerId, fn ($q) => $q->withExists([
                'followers as is_following' => fn ($f) => $f->where('brand_follows.user_id', $viewerId),
            ]))
            ->find($filters['brand_id']);

        if ($brand) {
            $response->additional([
                'brand' => [
                    'id'              => $brand->id,
                    'slug'            => $brand->slug,
                    'followers_count' => (int) $brand->followers_count,
                    'is_following'    => (bool) ($brand->is_following ?? false),
                    'rating_avg'      => (float) ($brand->rating_avg ?? 0),
                    'reviews_count'   => (int) ($brand->reviews_count ?? 0),
                    'products_count'  => (int) $brand->products_count,
                ],
            ]);
        }
    }

    return $response;
}

public function show(Product $product, Request $request)
{
    $isStaff = $request->user()
        && in_array($request->user()->type, ['admin', 'employee'], true);

    abort_if(!$product->is_active && !$isStaff, 404);

    $product->load([
        'category',
        'brand',
        'styledBy',
        'variants' => fn ($q) => $isStaff
            ? $q->ordered()
            : $q->active()->ordered(),
    ])->loadCount('variants');

    app(PromotionalLinkService::class)->attachRefs([$product]);

    return new ProductResource($product);
}

/** GET /api/products/{id}/related — "Complete the look" */
public function related(Request $request, Product $product)
{
    $data = $request->validate([
        'limit' => 'nullable|integer|min:1|max:12',
    ]);

    $limit = (int) ($data['limit'] ?? 8);

    if (!$product->brand_id && !$product->category_id) {
        return ProductResource::collection(collect());
    }

    $query = Product::query()
        ->active()
        ->where('id', '!=', $product->id)
        ->with(['category', 'styledBy'])
        ->withCount('variants')
        ->where(function ($q) use ($product) {
            if ($product->brand_id) {
                $q->orWhere('brand_id', $product->brand_id);
            }
            if ($product->category_id) {
                $q->orWhere('category_id', $product->category_id);
            }
        });

    if ($product->brand_id) {
        $query->orderByRaw('CASE WHEN brand_id = ? THEN 0 ELSE 1 END', [$product->brand_id]);
    }

    $query->orderByDesc('rating_avg')
          ->orderByDesc('reviews_count')
          ->orderByDesc('id')
          ->limit($limit);

    $related = $query->get();
    app(PromotionalLinkService::class)->attachRefs($related);

    return ProductResource::collection($related);
}

public function featured()
{
    $products = Product::active()
        ->featured()
        ->withCount('variants')
        ->with(['category', 'styledBy'])
        ->latest()
        ->take(12)
        ->get();

    app(PromotionalLinkService::class)->attachRefs($products);

    return ProductResource::collection($products);
}

/** best_match: relevance scoring (نفس منطق SearchService) */
protected function applyBestMatchSort($query, string $q): void
{
    $query->orderByRaw(
        "CASE
            WHEN name LIKE ? OR name_en LIKE ? THEN 3
            WHEN name LIKE ? OR name_en LIKE ? THEN 2
            WHEN short_description LIKE ? OR description LIKE ? THEN 1
            ELSE 0
        END DESC",
        ["{$q}%", "{$q}%", "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%"]
    )
    ->orderByDesc('rating_avg')
    ->orderByDesc('reviews_count');
}


}