<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\HasStoryCounts;
use App\Http\Resources\ProductResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InfluencerResource extends JsonResource
{
    use HasStoryCounts;

    public function toArray(Request $request): array
    {
        $profile = $this->relationLoaded('influencerProfile')
            ? $this->influencerProfile
            : null;

        return [
            'id'              => $this->id,
            'name'            => $this->name,
            'slug'            => $profile?->handle,
            'specialty'       => $profile?->specialty,
            'avatar'          => $this->avatar ?? null,
            'cover_image'     => $profile?->cover_image,
            'type'            => $this->type,
            'is_active'       => (bool) $this->is_active,
            'is_following'    => (bool) ($this->is_following ?? false),
            'followers_count' => (int) ($this->followers_count ?? 0),
            ...$this->storyCounts(),
          'picks_count'     => (int) ($this->picks_count ?? 0),
            'preview_images'  => $this->preview_images ?? [],
            'picks' => ProductResource::collection(
                $this->whenLoaded('influencerProducts')
            ),
        ];
    }
}