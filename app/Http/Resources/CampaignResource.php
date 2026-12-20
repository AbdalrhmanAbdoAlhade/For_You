<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CampaignResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...(new BrandResource($this->resource))->toArray($request),
            // عدد منتجات البراند اللي المؤثر ده عملها لينك أو ستوري
            'products_count' => (int) ($this->products_count ?? 0),
        ];
    }
}