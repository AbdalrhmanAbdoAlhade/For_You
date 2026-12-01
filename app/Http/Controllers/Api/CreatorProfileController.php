<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BrandResource;
use App\Http\Resources\CreatorProfileResource;
use App\Http\Resources\ProductResource;
use App\Models\Brand;
use App\Models\ProductReview;
use App\Models\User;
use App\Services\FollowService;
use App\Services\InfluencerStoryService;
use App\Services\PromotionalLinkService;
use Illuminate\Http\Request;

class CreatorProfileController extends Controller
{
    public function __construct(
        protected FollowService $follows,
        protected InfluencerStoryService $stories,
        protected PromotionalLinkService $links,
    ) {}

    /** GET /api/influencers/{key}  (slug أو id) */
       /** GET /api/influencers/{key}  (slug أو id) */
    public function show(Request $request, string $key)
    {
        $viewer = $request->user('sanctum');

        $influencer = User::influencers()
            ->active()
            ->byCreatorKey($key)
            ->with([
                'influencerProfile',
                'brands' => fn ($q) => $q->where('brands.is_active', true)
                    ->wherePivot('is_active', true),
            ])
            ->withCount([
                'influencerProducts as picks_count' => fn ($q) => $q
                    ->where('products.is_active', true)
                    ->where('influencer_product.is_active', true),
            ])
            ->firstOrFail();

        $followCounts = $this->follows->followersCounts([$influencer->id]);

        $relatedProductIds = $influencer->influencerProducts()
            ->wherePivot('is_active', true)
            ->pluck('products.id');

        $reviewsAgg = ProductReview::query()
            ->active()
            ->whereIn('product_id', $relatedProductIds)
            ->selectRaw('COUNT(*) as cnt, COALESCE(AVG(rating), 0) as avg')
            ->first();

        $followersCount = (int) ($followCounts[$influencer->id] ?? 0);

        $influencer->stats = [
            'followers_count' => $followersCount,
            'following_count' => (int) $influencer->following()->count(),
            'picks_count'     => (int) $influencer->picks_count,
            'products_count'  => (int) $influencer->picks_count,
            'reviews_count'   => (int) ($reviewsAgg->cnt ?? 0),
            'reviews_avg'     => round((float) ($reviewsAgg->avg ?? 0), 2),
        ];

        // نفس الشكل اللي في اللستة: على مستوى الـ root
        $influencer->followers_count = $followersCount;
        $influencer->is_following = $viewer
            ? $this->follows->isFollowing($viewer, $influencer->id)
            : false;

        $this->stories->attachStoryCounts([$influencer], $viewer);

        return (new CreatorProfileResource($influencer))->response();
    }

    /** GET /api/influencers/{key}/picks  و  /products */
    public function picks(Request $request, string $key)
    {
        $influencer = User::influencers()->active()->byCreatorKey($key)->firstOrFail();

        $data = $request->validate([
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $perPage = (int) ($data['per_page'] ?? 15);

        $products = $influencer->influencerProducts()
            ->where('products.is_active', true)
            ->wherePivot('is_active', true)
            ->with(['category', 'styledBy'])
            ->withCount('variants')
            ->latest('products.created_at')
            ->orderByDesc('products.id')
            ->paginate($perPage);

        // ref / ref_url / influencer_id للمؤثر ده (بيتنشئ اللينك لو مش موجود)
        $this->links->attachRefs($products->getCollection(), $influencer, true);

        return ProductResource::collection($products);
    }

    /** GET /api/brands/{brandKey}/influencers/{key}/picks */
    public function brandPicks(Request $request, string $brandKey, string $key)
    {
        $brand = Brand::active()->byKey($brandKey)->firstOrFail();

        $influencer = User::influencers()
            ->active()
            ->byCreatorKey($key)
            ->with('influencerProfile')
            ->firstOrFail();

        // المؤثر لازم يكون مشارك في كامبين البراند
        $participates = $brand->influencers()
            ->where('users.id', $influencer->id)
            ->wherePivot('is_active', true)
            ->exists();

        abort_unless($participates, 404);

        $data = $request->validate([
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $perPage = (int) ($data['per_page'] ?? 15);

        $products = $influencer->influencerProducts()
            ->where('products.brand_id', $brand->id)
            ->where('products.is_active', true)
            ->wherePivot('is_active', true)
            ->with(['category', 'styledBy'])
            ->withCount('variants')
            ->latest('products.created_at')
            ->orderByDesc('products.id')
            ->paginate($perPage);

        $this->links->attachRefs($products->getCollection(), $influencer, true);

        return ProductResource::collection($products)->additional([
            'brand'      => new BrandResource($brand),
            'influencer' => [
                'id'     => $influencer->id,
                'name'   => $influencer->name,
                'avatar' => $influencer->avatar,
                'slug'   => $influencer->influencerProfile?->handle,
            ],
        ]);
    }
}