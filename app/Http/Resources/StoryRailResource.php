<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\HasStoryCounts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StoryRailResource extends JsonResource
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
            ...$this->storyCounts(),
            'latest_story_at' => $this->latest_story_at
                ? \Illuminate\Support\Carbon::parse($this->latest_story_at)->toIso8601String()
                : null,
        ];
    }
}