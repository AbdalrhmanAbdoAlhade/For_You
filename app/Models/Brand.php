<?php

namespace App\Models;

use App\Models\Concerns\HasLocalizedAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Brand extends Model
{
    use SoftDeletes, HasLocalizedAttributes;

    protected $fillable = [
        'category_id',
        'name',
        'name_en',
        'slug',
        'logo',
        'description',
        'description_en',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'sort_order'    => 'integer',
        'is_active'     => 'boolean',
        'rating_avg'    => 'float',
        'reviews_count' => 'integer',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function reviews(): HasManyThrough
    {
        return $this->hasManyThrough(ProductReview::class, Product::class);
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'brand_follows', 'brand_id', 'user_id')
            ->withTimestamps();
    }

    public function influencers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'brand_influencer', 'brand_id', 'influencer_id')
            ->withPivot('is_active')
            ->withTimestamps();
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
  	
  	    /** البراندات اللي المؤثر عمل ترويج لمنتج واحد منها على الأقل */
    public function scopePromotedBy($query, int $influencerId)
    {
        return $query->whereHas('products', fn ($q) => $q->active()->promotedBy($influencerId));
    }
  /** slug الأول، ولو الـ key أرقام يدوّر كمان بالـ id (fallback) */
public function scopeByKey($query, string $key)
{
    $key = trim($key);

    return $query->where(function ($q) use ($key) {
        $q->where('slug', $key);

        if (ctype_digit($key)) {
            $q->orWhere('id', (int) $key);
        }
    })->orderByRaw('slug = ? DESC', [$key]);
}
}
