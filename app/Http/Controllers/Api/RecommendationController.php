<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Services\RecommendationService;
use Illuminate\Http\Request;

class RecommendationController extends Controller
{
    public function __construct(
        protected RecommendationService $recommendations
    ) {}

    /**
     * GET products/trending: "Trending for you".
     * based_on_likes = true يعني اعرض "Based on your likes"، وإلا اعرض "Trending now".
     */
public function trending(Request $request)
{
    $request->validate(['limit' => 'nullable|integer|min:1|max:50']);

    $viewer = $request->user('sanctum');

    $result = $this->recommendations->trendingFor(
        $viewer,
        (int) $request->query('limit', 12)
    );

    $this->markFavorites($result['products'], $viewer);

    return ProductResource::collection($result['products'])->additional([
        'based_on_likes' => $result['based_on_likes'],
    ]);
}

/** يحط is_favorite على كل منتج بـ query واحدة (false للزائر) */
protected function markFavorites($products, $viewer): void
{
    $likedIds = $viewer && $products->isNotEmpty()
        ? \Illuminate\Support\Facades\DB::table('product_likes')
            ->where('user_id', $viewer->id)
            ->whereIn('product_id', $products->pluck('id')->all())
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->all()
        : [];

    $products->each(fn ($p) => $p->setAttribute('is_favorite', in_array($p->id, $likedIds, true)));
}
}