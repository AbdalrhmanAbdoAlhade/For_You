<?php

namespace App\Services;

use App\Models\InfluencerProfile;
use Illuminate\Support\Str;

class CreatorSlugService
{
    /** حروف إنجليزي صغيرة وأرقام و - أو _ ، وفيها حرف واحد على الأقل (مينفعش أرقام بس) */
    public const REGEX = '/^(?=.*[a-z])[a-z0-9]+(?:[-_][a-z0-9]+)*$/';

    public function generate(string $name, ?int $userId = null): string
    {
        $base = Str::slug(Str::limit($name, 40, ''));

        if (!preg_match(self::REGEX, $base)) {
            $base = $userId ? 'creator-' . $userId : 'creator';
        }

        $slug = $base;
        $i = 2;

        while ($this->taken($slug, $userId)) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }

    public function taken(string $slug, ?int $ignoreUserId = null): bool
    {
        return InfluencerProfile::query()
            ->where('handle', $slug)
            ->when($ignoreUserId, fn ($q) => $q->where('user_id', '!=', $ignoreUserId))
            ->exists();
    }
}