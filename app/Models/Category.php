<?php

namespace App\Models;

use App\Enums\ListingType;
use App\Enums\PriceUnit;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    protected $fillable = [
        'parent_id',
        'type',
        'name',
        'slug',
        'default_price_unit',
        'icon',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'type' => ListingType::class,
            'default_price_unit' => PriceUnit::class,
            'is_active' => 'boolean',
        ];
    }

    /** Reference economics, for the 16 tractor works. */
    public function tractorService(): HasOne
    {
        return $this->hasOne(TractorService::class);
    }

    public function tractorServiceRow(): ?TractorService
    {
        return $this->tractorService()->first();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }

    /**
     * Names from root to this node, e.g. ["Gübrə", "Kaliumlu gübrələr",
     * "Kalium sulfat"]. Walks loaded parents (eager-load `parent.parent` first;
     * the tree is at most three levels).
     *
     * @return list<string>
     */
    public function pathNames(): array
    {
        return array_column($this->pathNodes(), 'name');
    }

    /**
     * Root-to-leaf chain with ids and slugs, so clients can localize each
     * segment (en/ru names map by slug) and link each level to a filtered
     * marketplace view.
     *
     * @return list<array{id: int, name: string, slug: string}>
     */
    public function pathNodes(): array
    {
        $nodes = [['id' => $this->id, 'name' => $this->name, 'slug' => $this->slug]];
        $node = $this->parent;
        while ($node) {
            array_unshift($nodes, ['id' => $node->id, 'name' => $node->name, 'slug' => $node->slug]);
            $node = $node->parent;
        }

        return $nodes;
    }

    /**
     * This category's id plus every descendant's. Filtering by "Gübrə" must
     * match a listing filed under "Kalium sulfat" - a parent that excluded its
     * children would read as an empty shelf. One small query over the whole
     * table (~60 rows) beats a recursive CTE at this size.
     *
     * @return list<int>
     */
    public static function subtreeIds(int $categoryId): array
    {
        $byParent = self::query()->get(['id', 'parent_id'])->groupBy('parent_id');

        $ids = [$categoryId];
        $frontier = [$categoryId];
        while ($frontier !== []) {
            $next = [];
            foreach ($frontier as $id) {
                foreach ($byParent->get($id, collect()) as $child) {
                    $ids[] = $child->id;
                    $next[] = $child->id;
                }
            }
            $frontier = $next;
        }

        return $ids;
    }

    /**
     * This category's id plus every ancestor's, nearest first.
     *
     * @return list<int>
     */
    public static function ancestorIds(int $categoryId): array
    {
        $parents = self::query()->pluck('parent_id', 'id');

        $ids = [];
        $id = $categoryId;
        while ($id !== null && ! in_array($id, $ids, true)) {
            $ids[] = $id;
            $id = $parents[$id] ?? null;
        }

        return $ids;
    }

    public function scopeOfType(Builder $q, ListingType|string $type): Builder
    {
        return $q->where('type', $type instanceof ListingType ? $type->value : $type);
    }
}
