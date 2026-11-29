<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Services\BrandFollowService;
use Illuminate\Http\Request;
use App\Http\Resources\BrandResource;

class BrandFollowController extends Controller
{
    public function __construct(
        protected BrandFollowService $follows
    ) {}

  /** POST brands/{key}/follow */
public function follow(Request $request, string $key)
{
    $brand = Brand::active()->byKey($key)->firstOrFail();

    return response()->json($this->follows->follow($request->user(), $brand));
}

/** DELETE brands/{key}/follow */
public function unfollow(Request $request, string $key)
{
    $brand = Brand::byKey($key)->firstOrFail();

    return response()->json($this->follows->unfollow($request->user(), $brand));
}

  /** GET following/brands: كل البراندات اللي بتابعها */
public function following(Request $request)
{
    $list = $request->user()->followedBrands()
        ->where('brands.is_active', true)
        ->withCount('followers')
        ->orderBy('brands.name')
        ->paginate(20);

    // المستخدم بيتابعهم كلهم بالتعريف
    $list->getCollection()->each(fn ($brand) => $brand->is_following = true);

    return BrandResource::collection($list);
}
}