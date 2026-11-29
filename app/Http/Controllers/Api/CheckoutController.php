<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Services\CartService;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Concerns\HandlesIdempotency;
use App\Http\Resources\OrderResource;

class CheckoutController extends Controller
{
        use HandlesIdempotency;
    
    public function __construct(
        protected OrderService $orderService,
        protected CartService $cartService
    ) {}

   /** يحسب الإجمالي والشحن والخصم من غير ما ينشئ طلب */
public function quote(Request $request)
{
    $data = $request->validate([
        'address_id'      => 'nullable|integer',
        'coupon_code'     => 'nullable|string|max:50',
        'city'            => 'nullable|string|max:100',
        'ref'             => 'nullable|string|max:32',
        'refs'            => 'nullable|array|max:20',
        'refs.*'          => 'string|max:32',
        'shipping_method' => 'nullable|string|in:' . implode(',', array_keys(config('store.shipping.methods', []))),
        'payment_method'  => 'nullable|string|in:' . implode(',', config('store.payment_methods')),
    ]);

    if (!empty($data['address_id'])) {
        $data['city'] = $request->user()
            ->addresses()
            ->findOrFail($data['address_id'])
            ->city;
    }

    $data['items'] = $this->cartItems($request);

    if (empty($data['items'])) {
        return response()->json(['message' => 'السلة فارغة'], 422);
    }

    try {
        $quote = $this->orderService->quote($request->user(), $data);

        $refs = $this->orderService->normalizeRefs($data['ref'] ?? null, $data['refs'] ?? []);

        if ($refs !== []) {
            $applied = $this->orderService->appliedRefs($request->user(), $refs, $data['items']);

            $quote['applied_refs'] = $applied;
            $quote['ref_applied']  = collect($applied)->contains('applied', true);
        }

        return response()->json($quote);
    } catch (\DomainException $e) {
        return response()->json(['message' => $e->getMessage()], 422);
    }
}

/** ينشئ الطلب من السلة ويفضيها — محمي ضد التكرار */
public function store(Request $request)
{
    $data = $request->validate([
        'address_id'       => 'nullable|integer',
        'customer_name'    => 'required_without:address_id|nullable|string|max:255',
        'customer_phone'   => 'required_without:address_id|nullable|string|max:30',
        'customer_email'   => 'nullable|email',
        'shipping_address' => 'required_without:address_id|nullable|string',
        'city'             => 'nullable|string|max:100',
        'country'          => 'nullable|string|max:100',
        'governorate'      => 'nullable|string|max:100',
        'street_address'   => 'nullable|string|max:500',
        'building'         => 'nullable|string|max:100',
        'floor'            => 'nullable|string|max:50',
        'apartment'        => 'nullable|string|max:50',
        'latitude'         => 'nullable|required_with:longitude|numeric|between:-90,90',
        'longitude'        => 'nullable|required_with:latitude|numeric|between:-180,180',
        'notes'            => 'nullable|string',
        'coupon_code'      => 'nullable|string|max:50',
        'ref'              => 'nullable|string|max:32',
        'refs'             => 'nullable|array|max:20',
        'refs.*'           => 'string|max:32',
        'payment_method'   => 'nullable|string|in:' . implode(',', config('store.payment_methods')),
        'shipping_method'  => 'nullable|string|in:' . implode(',', array_keys(config('store.shipping.methods', []))),
    ]);

    if (!empty($data['address_id'])) {
        $address = $request->user()
            ->addresses()
            ->findOrFail($data['address_id']);

        $data['customer_name']    = $address->recipient_name;
        $data['customer_phone']   = $address->phone;
        $data['shipping_address'] = $address->address_line;
        $data['city']             = $address->city;
        $data['country']          = $address->country;

        $data['governorate']    = $address->governorate;
        $data['street_address'] = $address->street_address;
        $data['building']       = $address->building;
        $data['floor']          = $address->floor;
        $data['apartment']      = $address->apartment;
        $data['latitude']       = $address->latitude;
        $data['longitude']      = $address->longitude;
    }

    return $this->idempotent($request, 'checkout', function () use ($request, $data) {
        try {
            $order = DB::transaction(function () use ($request, $data) {
                $data['items'] = $this->lockedCartItems($request);

                if (empty($data['items'])) {
                    throw new \DomainException('السلة فارغة');
                }

                $order = $this->orderService->createOrder($request->user(), $data);
                $this->cartService->clear($request->user());

                return $order;
            });
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $payload = (new OrderResource($order))->resolve($request)
            + ['ref_applied' => $order->promotional_link_id !== null];

        return response()->json($payload, 201);
    });
}
    /**
     * قراءة السلة مع قفل الصف — تتنادى جوه Transaction فقط.
     * ترتيب الأقفال هنا: Cart → items → (بعدين createOrder بيقفل Products).
     */
    protected function lockedCartItems(Request $request): array
    {
        $cart = $this->cartService->getCart($request->user());

        // قفل صف السلة: أي checkout متزامن لنفس المستخدم هيستنى هنا
        Cart::whereKey($cart->id)->lockForUpdate()->firstOrFail();

        return $cart->items()->with('variant')->lockForUpdate()->get()
    ->map(fn ($i) => [
        'product_id' => $i->product_id,
        'variant_id' => $i->variant_id,
        'quantity'   => $i->quantity,
    ])
    ->values()
    ->all();
    }

    /** قراءة عادية للسلة — للـ quote بس (مفيش كتابة فمفيش سباق) */
    protected function cartItems(Request $request): array
    {
       return $this->cartService->getCart($request->user())
    ->items
    ->map(fn ($i) => [
        'product_id' => $i->product_id,
        'variant_id' => $i->variant_id,
        'quantity'   => $i->quantity,
    ])
    ->values()
    ->all();
    }
}
