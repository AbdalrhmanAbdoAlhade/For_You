<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\InfluencerResource;
use App\Models\Brand;
use App\Models\User;
use App\Services\InfluencerStoryService;
use App\Services\PreviewImageService;
use Illuminate\Http\Request;

class StoreInfluencerController extends Controller
{
        /**
     * GET /api/influencers
     *   ?specialty=fashion   فلتر بالتخصص
     *   ?brand_id=aurora-fry  مؤثرو البراند (id أو slug) مع منتجاتهم
     *   ?following=0          المؤثرين اللي مش متابعهم (يحتاج توكن)
     *   ?following=1          المؤثرين اللي متابعهم (يحتاج توكن)
     */
    public function index(Request $request)
    {
        $viewer  = $request->user('sanctum');
        $stories = app(InfluencerStoryService::class);

        $query = User::where('type', 'influencer')
            ->where('is_active', 1)
            ->with('influencerProfile')
            ->withCount('followers');

        if ($viewer) {
            $query->withExists([
                'followers as is_following' => fn ($q) => $q->where('influencer_follows.user_id', $viewer->id),
            ]);
        }

        if ($request->filled('following')) {
            if (!$viewer) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            $followedByViewer = fn ($q) => $q->where('influencer_follows.user_id', $viewer->id);

            if ($request->boolean('following')) {
                $query->whereHas('followers', $followedByViewer);
            } else {
                $query->whereDoesntHave('followers', $followedByViewer)
                    ->where('users.id', '!=', $viewer->id);
            }
        }

        if ($request->filled('specialty')) {
            $specialty = mb_strtolower(trim((string) $request->specialty));

            $query->whereHas('influencerProfile', fn ($q) => $q->where('specialty', $specialty));
        }

        if ($request->has('brand_id')) {
            $brand = Brand::byKey((string) $request->brand_id)->first();

            if (!$brand) {
                return InfluencerResource::collection(collect([]));
            }

            $influencers = $query
                ->whereHas('brands', function ($q) use ($brand) {
                    $q->where('brand_id', $brand->id);
                })
                ->with([
                    'influencerProducts' => function ($q) use ($brand) {
                        $q->where('products.brand_id', $brand->id)
                            ->where('products.is_active', true)
                            ->wherePivot('is_active', true)
                            ->with(['category', 'styledBy'])
                            ->withCount('variants')
                            ->latest('products.created_at')
                            ->orderByDesc('products.id');
                    },
                ])
                ->get();

            $links = app(\App\Services\PromotionalLinkService::class);
            $influencers->each(fn ($inf) => $links->attachRefs($inf->influencerProducts, $inf, true));

            $influencers->each(function ($influencer) use ($brand) {
                $influencer->preview_images =
                    PreviewImageService::getInfluencerBrandPreviewImages(
                        $influencer->id,
                        $brand->id,
                        $brand->logo
                    );
            });

            $stories->attachStoryCounts($influencers, $viewer);

            return InfluencerResource::collection($influencers);
        }

        $paginator = $query->paginate(20);
        $stories->attachStoryCounts($paginator->getCollection(), $viewer);

        return InfluencerResource::collection($paginator);
    }
}