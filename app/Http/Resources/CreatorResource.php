<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\HasStoryCounts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CreatorResource extends JsonResource
{
    use HasStoryCounts;

    public function toArray(Request $request): array
    {
        $profile = $this->relationLoaded('influencerProfile')
            ? $this->influencerProfile
            : null;

        return [
            'id'              => $this->id,
            'slug'            => $profile?->handle,
            'name'            => $this->name,
            'avatar'          => $this->avatar,
            'cover_image'     => $profile?->cover_image,
            'type'            => $this->type,
            'followers_count' => (int) ($this->followers_count ?? 0),
            'following_count' => (int) ($this->following_count ?? 0),
            ...$this->storyCounts(),
            'created_at'      => $this->created_at?->toDateTimeString(),
        ];
    }
}