<?php

namespace App\Http\Resources\Concerns;

trait HasStoryCounts
{
    protected function storyCounts(): array
    {
        $attrs = $this->resource->getAttributes();

        return [
            'stories_count' => (int) ($attrs['stories_count'] ?? 0),
            'seen_count'    => array_key_exists('seen_count', $attrs) ? $attrs['seen_count'] : null,
            'has_stories'   => (bool) ($attrs['has_stories'] ?? false),
            'has_unseen'    => (bool) ($attrs['has_unseen'] ?? false),
        ];
    }
}