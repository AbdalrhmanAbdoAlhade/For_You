<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Banner;
use Illuminate\Http\Request;

class BannerController extends Controller
{
    /** GET /api/banners?limit=20 (الافتراضي 20، الحد الأقصى 50) */
    public function index(Request $request)
    {
        $data = $request->validate([
            'limit' => 'nullable|integer|min:1|max:50',
        ]);

        $limit = (int) ($data['limit'] ?? 20);

        $banners = Banner::active()
            ->orderBy('sort_order')
            ->limit($limit)
            ->get()
            ->map(fn (Banner $b) => [
    'id'           => $b->id,
    'title'        => $b->localized('title'),
    'subtitle'     => $b->localized('subtitle'),
    'image'        => $b->image,    // الصورة اليسرى / الأولى
    'image_2'      => $b->image_2,  // الصورة اليمنى / التانية (ممكن null)
    'link_url'     => $b->link_url,
    'product_id'   => $b->product_id,
    'category_id'  => $b->category_id,
])
            ->values();

        return response()->json(['data' => $banners]);
    }
}