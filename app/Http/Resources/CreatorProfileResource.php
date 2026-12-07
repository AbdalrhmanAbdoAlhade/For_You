<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\HasStoryCounts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CreatorProfileResource extends JsonResource
{
    use HasStoryCounts;

    public function toArray(Request $request): array
    {
        $profile = $this->relationLoaded('influencerProfile')
            ? $this->influencerProfile
            : null;

        $stats = $this->stats ?? [];

        return [
            'id'            => $this->id,
            'slug'          => $profile?->handle,
            'name'          => $this->name,
            'avatar'        => $this->avatar,
            'handle'        => $profile?->handle,
            'specialty'     => $profile?->specialty,
            'bio'           => $profile?->bio,
            'social_links'  => $profile?->social_links ?? [],
            'cover_image'   => $profile?->cover_image,
            'instagram_url' => $profile?->instagram_url,
            'is_verified'   => (bool) $this->is_verified,

            ...$this->storyCounts(),

            'stats' => [
                'followers_count' => (int) ($stats['followers_count'] ?? 0),
                'following_count' => (int) ($stats['following_count'] ?? 0),
                'picks_count'     => (int) ($stats['picks_count'] ?? 0),
                'products_count'  => (int) ($stats['products_count'] ?? 0),
                'reviews_count'   => (int) ($stats['reviews_count'] ?? 0),
                'reviews_avg'     => (float) ($stats['reviews_avg'] ?? 0),
            ],

            'is_following'    => (bool) ($this->is_following ?? false),
            'followers_count' => (int) ($stats['followers_count'] ?? 0),

            'brands' => $this->relationLoaded('brands')
                ? BrandResource::collection($this->brands)
                : [],

                       'campaigns' => $this->relationLoaded('campaigns')
                ? CampaignResource::collection($this->campaigns)
                : [],
        ];
    }
}
