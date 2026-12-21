<?php

namespace App\Models;

use App\Services\PricingService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name', 'slug', 'description', 'category_id', 'brand_id', 'made_in', 'compatibility',
        'base_price', 'images', 'is_active', 'import_metadata',
        'availability_status', 'delivery_min_days', 'delivery_max_days', 'expected_arrival_date', 'oem_number',
    ];

    public const AVAILABILITY_IN_STOCK = 'in_stock';

    public const AVAILABILITY_PREORDER = 'preorder';

    public const AVAILABILITY_SPECIAL_ORDER = 'special_order';

    public const AVAILABILITY_COMING_SOON = 'coming_soon';

    public const AVAILABILITY_OUT_OF_STOCK = 'out_of_stock';

    public const AVAILABILITY_STATUSES = [
        self::AVAILABILITY_IN_STOCK => 'In Stock',
        self::AVAILABILITY_PREORDER => 'Preorder',
        self::AVAILABILITY_SPECIAL_ORDER => 'Special Order',
        self::AVAILABILITY_COMING_SOON => 'Coming Soon',
        self::AVAILABILITY_OUT_OF_STOCK => 'Out of Stock',
    ];

    protected $hidden = ['base_price', 'images', 'import_metadata'];

    protected function casts(): array
    {
        return [
            'base_price' => 'decimal:2',
            'images' => 'array',
            'import_metadata' => 'array',
            'compatibility' => 'array',
            'is_active' => 'boolean',
            'delivery_min_days' => 'integer',
            'delivery_max_days' => 'integer',
            'expected_arrival_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Product $product) {
            if (empty($product->slug)) {
                $product->slug = Str::slug($product->name);
            }
        });
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function discounts()
    {
        return $this->hasMany(Discount::class);
    }

    public function defaultVariant()
    {
        return $this->hasOne(ProductVariant::class)->oldestOfMany();
    }

    public function availabilityFor(?ProductVariant $variant = null): string
    {
        if ($this->availability_status !== null && $this->availability_status !== self::AVAILABILITY_IN_STOCK) {
            return array_key_exists($this->availability_status, self::AVAILABILITY_STATUSES)
                ? $this->availability_status : self::AVAILABILITY_OUT_OF_STOCK;
        }
        if ($variant) {
            return $variant->is_active && $variant->available_stock > 0 ? self::AVAILABILITY_IN_STOCK : self::AVAILABILITY_OUT_OF_STOCK;
        }
        $variants = $this->relationLoaded('variants') ? $this->variants : $this->variants()->with('inventory')->get();

        return $variants->contains(fn ($item) => $item->is_active && $item->available_stock > 0)
            ? self::AVAILABILITY_IN_STOCK : self::AVAILABILITY_OUT_OF_STOCK;
    }

    public function isAdvanceOrder(): bool
    {
        return in_array($this->availability_status, [self::AVAILABILITY_PREORDER, self::AVAILABILITY_SPECIAL_ORDER], true);
    }

    public function canOrderVariant(ProductVariant $variant, int $quantity = 1): bool
    {
        if (! $this->is_active || $this->trashed() || ! $variant->is_active
            || (int) $variant->product_id !== (int) $this->id || $quantity < 1 || $quantity > 10000) {
            return false;
        }

        return $this->isAdvanceOrder()
            || ($this->availabilityFor($variant) === self::AVAILABILITY_IN_STOCK && $variant->available_stock >= $quantity);
    }

    public function etaLabel(): ?string
    {
        if ($this->expected_arrival_date) {
            return $this->expected_arrival_date->lt(today())
                ? 'Arrival estimate awaiting update'
                : 'Expected arrival: '.$this->expected_arrival_date->format('d M Y');
        }
        if ($this->delivery_min_days && $this->delivery_max_days) {
            return 'Estimated delivery: '.$this->delivery_min_days
                .($this->delivery_min_days === $this->delivery_max_days ? '' : '-'.$this->delivery_max_days).' days';
        }

        return null;
    }

    public function getEffectivePriceAttribute(): float
    {
        return app(PricingService::class)->convert($this->base_price);
    }

    public function getImagePathAttribute(): ?string
    {
        $images = $this->images;

        return is_array($images) ? ($images[0] ?? null) : null;
    }

    public function imageUrl(int $index = 0): ?string
    {
        $user = auth()->user();
        if (! $user?->canViewCatalogDetails() || (! $user->isAdmin() && (! $this->is_active || $this->trashed()))) {
            return null;
        }
        $path = $this->images[$index] ?? null;
        if (! is_string($path) || ! str_starts_with($path, 'products/') || str_contains($path, '..') || str_contains($path, '\\')) {
            return null;
        }

        return route('products.image', ['product' => $this->id, 'index' => $index]);
    }

    public function imageUrls(): array
    {
        $urls = [];
        foreach (array_keys($this->images ?? []) as $index) {
            if ($url = $this->imageUrl((int) $index)) {
                $urls[$index] = $url;
            }
        }

        return $urls;
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->imageUrl();
    }
}
