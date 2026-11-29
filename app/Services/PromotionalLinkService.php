<?php

namespace App\Services;

use App\Models\PromotionalLink;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;

class PromotionalLinkService
{
    public function generate(User $influencer, ?int $productId = null): PromotionalLink
    {
        $baseUrl = config('app.frontend_url', 'https://yourstore.com');

        // إعادة المحاولة عند تصادم الكود مع طلب متزامن (unique constraint).
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $code = $this->generateUniqueCode();

            $fullUrl = $productId
                ? "{$baseUrl}/product/{$productId}?ref={$code}"
                : "{$baseUrl}?ref={$code}";

            try {
                return PromotionalLink::create([
                    'influencer_id' => $influencer->id,
                    'product_id'    => $productId,
                    'code'          => $code,
                    'full_url'      => $fullUrl,
                    'is_active'     => true,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt === 3) {
                    throw $e;
                }
            }
        }

        throw new \RuntimeException('تعذر إنشاء كود رابط ترويجي فريد.');
    }

      /**
     * رابط شغال وغير منتهي (من غير ما يزود الـ clicks).
     */
    public function findActive(string $code): ?PromotionalLink
    {
        return PromotionalLink::where('code', $code)
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->first();
    }

    /**
     * بيتنادى لما العميل يفتح الرابط. نفس الزائر مايتحسبش أكتر من مرة في الساعة.
     */
    public function trackClick(string $code, ?string $fingerprint = null): ?PromotionalLink
    {
        $link = $this->findActive($code);

        if ($link) {
            $ttl = max(1, (int) config('store.link_click_ttl_minutes', 60));

            $isNewVisit = !$fingerprint
                || Cache::add(
                    "link_click:{$link->id}:{$fingerprint}",
                    1,
                    now()->addMinutes($ttl)
                );

            if ($isNewVisit) {
                $link->increment('clicks');
            }
        }

        return $link;
    }

    protected function generateUniqueCode(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (PromotionalLink::where('code', $code)->exists());

        return $code;
    }
  
  	/**
 * يحط ref / ref_url على المنتجات وعلى المؤثرين (styledBy) بـ queries ثابتة (بدون N+1).
 * - $scoped: مؤثر معيّن (للـ picks)، فنحط ref / ref_url / influencer_id على المنتج نفسه.
 * - $create: ينشئ لينك للأزواج الناقصة (للـ endpoints الخاصة بالمؤثر فقط).
 *
 * @param iterable<\App\Models\Product> $products
 */
public function attachRefs(iterable $products, ?User $scoped = null, bool $create = false): void
{
    $products = collect($products)->filter();

    if ($products->isEmpty()) {
        return;
    }

    // [influencer_id => [product_id => true]]
    $pairs = [];

    foreach ($products as $p) {
        if ($scoped) {
            $pairs[$scoped->id][$p->id] = true;
        }

        if ($p->relationLoaded('styledBy')) {
            foreach ($p->styledBy as $u) {
                $pairs[$u->id][$p->id] = true;
            }
        }
    }

    if ($pairs === []) {
        return;
    }

    $links = PromotionalLink::query()
        ->whereIn('influencer_id', array_keys($pairs))
        ->whereIn('product_id', $products->pluck('id')->all())
        ->where('is_active', true)
        ->where(function ($q) {
            $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
        })
        ->orderByDesc('id')
        ->get();

    $byPair = [];
    foreach ($links as $l) {
        $byPair[$l->influencer_id . ':' . $l->product_id] ??= $l;
    }

    if ($create) {
        $influencers = User::query()
            ->whereKey(array_keys($pairs))
            ->get()
            ->keyBy('id');

        foreach ($pairs as $influencerId => $productIds) {
            foreach (array_keys($productIds) as $productId) {
                $key = $influencerId . ':' . $productId;

                if (!isset($byPair[$key]) && $influencers->has($influencerId)) {
                    $byPair[$key] = $this->generate($influencers->get($influencerId), (int) $productId);
                }
            }
        }
    }

    $find = fn (int $influencerId, int $productId) => $byPair[$influencerId . ':' . $productId] ?? null;

    foreach ($products as $p) {
        if ($scoped) {
            $link = $find($scoped->id, $p->id);

            $p->setAttribute('ref', $link?->code);
            $p->setAttribute('ref_url', $link?->full_url);
            $p->setAttribute('influencer_id', $scoped->id);
        }

        if ($p->relationLoaded('styledBy')) {
            foreach ($p->styledBy as $u) {
                $link = $find($u->id, $p->id);

                $u->setAttribute('ref', $link?->code);
                $u->setAttribute('ref_url', $link?->full_url);
            }
        }
    }
}
}
