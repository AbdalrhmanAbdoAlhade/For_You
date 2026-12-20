<?php

namespace App\Http\Controllers\Api\Influencer;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Services\PromotionalLinkService;
use Illuminate\Http\Request;

class LinkController extends Controller
{
    public function __construct(
        protected PromotionalLinkService $linkService
    ) {}

    
public function index(Request $request)
{
    $request->validate([
        'is_active'  => 'nullable|boolean',
        'product_id' => 'nullable|integer',
    ]);

    $earnedStatuses = \App\Models\InfluencerCommission::EARNED_STATUSES;

    $links = $request->user()->promotionalLinks()
        ->with([
            'product.category',
            'product.brand',
            'product.variants',
        ])
        ->addSelect([
            'sold' => \Illuminate\Support\Facades\DB::table('order_items')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->selectRaw('COALESCE(SUM(order_items.quantity), 0)')
                ->whereColumn(
                    'orders.promotional_link_id',
                    'promotional_links.id'
                )
                ->where('orders.status', 'delivered')
                ->whereNull('orders.deleted_at'),

            'earned' => \Illuminate\Support\Facades\DB::table('influencer_commissions')
                ->join(
                    'orders',
                    'orders.id',
                    '=',
                    'influencer_commissions.order_id'
                )
                ->selectRaw('COALESCE(SUM(influencer_commissions.commission_amount), 0)')
                ->whereColumn(
                    'orders.promotional_link_id',
                    'promotional_links.id'
                )
                ->whereIn('influencer_commissions.status', $earnedStatuses)
                ->whereNull('orders.deleted_at'),
        ])
        ->when(
            $request->has('is_active'),
            fn ($q) => $q->where(
                'is_active',
                $request->boolean('is_active')
            )
        )
        ->when(
            $request->product_id,
            fn ($q, $id) => $q->where('product_id', $id)
        )
        ->latest()
        ->paginate(15);

    $links->through(fn ($l) => [
        'id'              => $l->id,
        'code'            => $l->code,
        'full_url'        => $l->full_url,

        'product'         => $l->product
            ? new ProductResource($l->product)
            : null,

        'clicks'          => (int) $l->clicks,
        'conversions'     => (int) $l->conversions,

        'conversion_rate' => $l->clicks > 0
            ? round($l->conversions / $l->clicks * 100, 2)
            : 0,

        'stats' => [
            'clicks' => (int) $l->clicks,
            'sold'   => (int) $l->sold,
            'earned' => round((float) $l->earned, 2),
        ],

        'is_active'       => $l->is_active,
        'expires_at'      => $l->expires_at?->toDateTimeString(),
        'created_at'      => $l->created_at?->toDateTimeString(),
    ]);

    return response()->json($links);
}


    /**
     * POST /api/influencer/links
     * المؤثر يولّد رابط ترويجي (عام أو لمنتج محدد).
     * نفس validation الأدمن — مفيش إمكانية يحدد influencer_id من الـ request.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'nullable|integer|exists:products,id',
        ]);

        $influencer = $request->user();

        // لو منتج محدد: لازم يكون مربوط بالمؤثر ونشط (نفس منطق الأدمن)
        if (!empty($data['product_id'])) {
            $attached = $influencer->influencerProducts()
                ->where('products.id', $data['product_id'])
                ->wherePivot('is_active', true)
                ->exists();

            if (!$attached) {
                return response()->json([
                    'message' => 'المنتج غير مربوط بحسابك أو الربط غير نشط.',
                ], 422);
            }
        }

        // الهوية من الـ token فقط — أي influencer_id في الـ body هيتم تجاهله
        $link = $this->linkService->generate(
            $influencer,
            $data['product_id'] ?? null
        );

        return response()->json($link, 201);
    }
}
