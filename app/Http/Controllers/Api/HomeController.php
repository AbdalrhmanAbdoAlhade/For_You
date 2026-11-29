<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\StoryRailResource;
use App\Models\Banner;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\InfluencerStoryService;
use App\Services\PromotionalLinkService;
use App\Services\RecommendationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class HomeController extends Controller
{
    public const CACHE_KEY = 'api.home.payload';
    protected const LOCALES = ['ar', 'en'];
    protected const CACHE_TTL = 300;
    protected const TRENDING_LIMIT = 12;

    protected static function cacheKey(string $locale): string
    {
        return self::CACHE_KEY . ':' . $locale;
    }

    public static function flush(): void
    {
        foreach (self::LOCALES as $locale) {
            Cache::forget(self::cacheKey($locale));
        }
        Cache::forget(self::CACHE_KEY);
    }

    public function index(Request $request): JsonResponse
    {
        $locale = app()->getLocale();

        $payload = Cache::remember(
            self::cacheKey($locale),
            self::CACHE_TTL,
            fn () => $this->payload()
        );

        // المسجّل: stories بنسخة فيها seen_count الحقيقي (خارج الكاش)
        if ($viewer = $request->user('sanctum')) {
            $payload['stories'] = $this->storiesRailFor($viewer);
        }

        return response()->json($payload);
    }

    /** Resource/Collection → array عادي بالكامل (من غير Objects في الكاش) */
    protected function plain($resource): array
    {
        $decoded = json_decode(
            $resource->toResponse(request())->getContent(),
            true
        );

        return $decoded['data'] ?? (is_array($decoded) ? $decoded : []);
    }

    /** يحط ref / ref_url على المنتجات والمؤثرين (قراءة بس، من غير إنشاء لينكات) */
    protected function withRefs($products)
    {
        app(PromotionalLinkService::class)->attachRefs($products);

        return $products;
    }

    protected function storiesRailFor(User $viewer): array
    {
        try {
            $stories = app(InfluencerStoryService::class)->discoverRail($viewer);
            return $this->plain(StoryRailResource::collection($stories));
        } catch (\Throwable $e) {
            report($e);
            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(): array
    {
        $categories = Category::active()
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->get();

        return [
            'banners' => Banner::active()->orderBy('sort_order')->get()->map(fn (Banner $b) => [
                'id'          => $b->id,
                'title'       => $b->localized('title'),
                'subtitle'    => $b->localized('subtitle'),
                'image'       => $b->image,
                'link_url'    => $b->link_url,
                'product_id'  => $b->product_id,
                'category_id' => $b->category_id,
            ])->values()->all(),

            'categories'       => $this->plain(CategoryResource::collection($categories)),
            'featured'         => $this->plain(ProductResource::collection(
                $this->withRefs($this->base()->featured()->latest()->take(12)->get())
            )),
            'new_arrivals'     => $this->plain(ProductResource::collection(
                $this->withRefs($this->base()->latest()->take(12)->get())
            )),
            'offers'           => $this->plain(ProductResource::collection(
                $this->withRefs($this->offersQuery()->take(12)->get())
            )),
            'influencer_picks' => $this->plain(ProductResource::collection(
                $this->withRefs(
                    $this->base()
                        ->whereHas('influencers', function ($q) {
                            $q->where('users.is_active', true)->where('influencer_product.is_active', true);
                        })
                        ->latest()
                        ->take(12)
                        ->get()
                )
            )),

            'stories'  => $this->storiesRail(),
            'trending' => $this->trendingProducts(),
        ];
    }

    /** Rails القصص النشطة (discover logic للزائر، global) */
    protected function storiesRail(): array
    {
        try {
            $stories = app(InfluencerStoryService::class)->discoverRail(null);
            return $this->plain(StoryRailResource::collection($stories));
        } catch (\Throwable $e) {
            report($e);
            return [];
        }
    }

    /** trending products (global، مش user-based) */
    protected function trendingProducts(): array
    {
        try {
            $result = app(RecommendationService::class)->trendingFor(null, self::TRENDING_LIMIT);

            return [
                'products'       => $this->plain(ProductResource::collection($this->withRefs($result['products']))),
                'based_on_likes' => (bool) ($result['based_on_likes'] ?? false),
            ];
        } catch (\Throwable $e) {
            report($e);
            return ['products' => [], 'based_on_likes' => false];
        }
    }

    public function offers()
    {
        $paginator = $this->offersQuery()->paginate(15);
        $this->withRefs($paginator->getCollection());

        return ProductResource::collection($paginator);
    }

    public function newArrivals()
    {
        $paginator = $this->base()->latest()->paginate(15);
        $this->withRefs($paginator->getCollection());

        return ProductResource::collection($paginator);
    }

    protected function base()
    {
        return Product::active()->inStock()->with(['category', 'styledBy']);
    }

    protected function offersQuery()
    {
        return $this->base()->onSale()->orderByRaw('(price - discount_price) / price DESC');
    }
}