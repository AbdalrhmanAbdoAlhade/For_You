<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BrandResource;
use App\Models\Brand;
use App\Services\PreviewImageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    /**
     * يضيف followers_count و is_following (حسب التوكن) على نفس الـ query
     */
    protected function withFollowData(Builder $query, ?int $viewerId): Builder
    {
        $query->withCount('followers');

        if ($viewerId) {
            $query->withExists([
                'followers as is_following' => fn ($q) => $q->where('brand_follows.user_id', $viewerId),
            ]);
        }

        return $query;
    }

    public function index(Request $request)
    {
        $viewerId = $request->user('sanctum')?->id;

        $brands = $this->withFollowData(Brand::query(), $viewerId)
            ->where('is_active', 1)
            ->orderBy('sort_order')
            ->paginate(20);

        $brandOfWeek = $this->withFollowData(Brand::query(), $viewerId)
            ->where('is_active', 1)
            ->where('is_brand_of_week', 1)
            ->first();

        $brands->getCollection()->transform(function ($brand) {
            $brand->preview_images = PreviewImageService::getBrandPreviewImages($brand->id, $brand->logo);
            return $brand;
        });

        $response = BrandResource::collection($brands);

        if ($brandOfWeek) {
            $brandOfWeek->preview_images = PreviewImageService::getBrandPreviewImages($brandOfWeek->id, $brandOfWeek->logo);

            $response->additional([
                'brand_of_week' => new BrandResource($brandOfWeek),
            ]);
        }

        return $response;
    }

    public function show(Request $request, string $key)
    {
        $viewerId = $request->user('sanctum')?->id;

        // slug الأول، والـ id fallback
        $brand = $this->withFollowData(Brand::query(), $viewerId)
            ->active()
            ->byKey($key)
            ->firstOrFail();

        $brand->preview_images = PreviewImageService::getBrandPreviewImages($brand->id, $brand->logo);

        return new BrandResource($brand);
    }
}