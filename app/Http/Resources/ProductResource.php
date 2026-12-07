<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isStaff = $request->user()
            && in_array($request->user()->type, ['admin', 'employee'], true);

        $brand = $this->brand;
        $showBrand = $brand && ($isStaff || $brand->is_active);

        // ref / ref_url / influencer_id بتتحط على الموديل من PromotionalLinkService::attachRefs
        $attrs = $this->resource->getAttributes();

        return [
            'id'                => $this->id,
            'name'              => $this->localized('name'),
            'slug'              => $this->slug,
            'description'       => $this->localized('description'),
            'short_description' => $this->localized('short_description'),
            'price'             => (float) $this->price,
            'discount_price'    => $this->has_discount ? (float) $this->effective_price : null,
            'final_price'       => (float) $this->final_price,
            'stock'             => $this->when($isStaff, $this->stock),
            'sku'               => $this->when($isStaff, $this->sku),
            'rating_avg'        => (float) $this->rating_avg,
            'reviews_count'     => (int) $this->reviews_count,
            'has_variants'      => (bool) (
                $this->variants_count !== null
                    ? $this->variants_count > 0
                    : $this->variants()->exists()
            ),
            'variants'          => ProductVariantResource::collection($this->whenLoaded('variants')),
            'in_stock'          => $this->when(!$isStaff, $this->stock > 0),
            'images'            => $this->images ?? [],
            'is_featured'       => $this->is_featured,
            'is_active'         => $this->when($isStaff, $this->is_active),
            'category'          => new CategoryResource($this->whenLoaded('category')),
            'brand'             => $showBrand ? new BrandResource($brand) : null,
                        'likes_count'       => $this->whenCounted('likers'),
            'is_favorite'       => $this->when(array_key_exists('is_favorite', $attrs), fn () => (bool) $attrs['is_favorite']),

            // خاصة بالـ endpoints اللي بتتحدد فيها مؤثر (picks / products / brand picks)
            'ref'               => $this->when(array_key_exists('ref', $attrs), fn () => $attrs['ref']),
            'ref_url'           => $this->when(array_key_exists('ref_url', $attrs), fn () => $attrs['ref_url']),
            'influencer_id'     => $this->when(array_key_exists('influencer_id', $attrs), fn () => $attrs['influencer_id']),

            'influencers'       => $this->when(true, function () use ($isStaff) {
                if (!$this->relationLoaded('styledBy')) {
                    return [];
                }

                $collection = $this->styledBy;

                if ($isStaff) {
                    return UserResource::collection($collection);
                }

                return $collection->map(function ($u) {
                    $a = $u->getAttributes();

                    return [
                        'id'      => $u->id,
                        'name'    => $u->name,
                        'image'   => $u->avatar,
                        'ref'     => $a['ref'] ?? null,
                        'ref_url' => $a['ref_url'] ?? null,
                    ];
                })->values()->all();
            }),
            'created_at'        => $this->created_at?->toDateTimeString(),
        ];
    }
}