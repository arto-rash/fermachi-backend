<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Listing;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The category tree: nested index, breadcrumb paths on listings, and the rule
 * that filtering by a parent includes everything filed under its children.
 */
class CategoryTaxonomyTest extends TestCase
{
    use RefreshDatabase;

    private Category $root;

    private Category $mid;

    private Category $leaf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->root = Category::where('slug', 'fertilizer')->firstOrFail();
        $this->mid = Category::create([
            'parent_id' => $this->root->id, 'type' => 'goods', 'name' => 'Kaliumlu gübrələr',
            'slug' => 'test-potassium', 'is_active' => true,
        ]);
        $this->leaf = Category::create([
            'parent_id' => $this->mid->id, 'type' => 'goods', 'name' => 'Kalium sulfat',
            'slug' => 'test-potassium-sulfate', 'is_active' => true,
        ]);
    }

    public function test_the_category_index_returns_roots_with_a_nested_subtree(): void
    {
        $res = $this->getJson('/api/categories?type=goods')->assertOk();

        $roots = collect($res->json('data'));
        // Old clients read this flat: only roots may appear at the top level.
        $this->assertTrue($roots->every(fn ($c) => $c['parent_id'] === null));

        $fertilizer = $roots->firstWhere('slug', 'fertilizer');
        $mid = collect($fertilizer['children'])->firstWhere('slug', 'test-potassium');
        $this->assertNotNull($mid);
        $this->assertSame('Kalium sulfat', $mid['children'][0]['name']);
    }

    public function test_a_listing_carries_its_full_category_path(): void
    {
        $listing = Listing::factory()->create(['category_id' => $this->leaf->id]);

        $res = $this->getJson("/api/listings/{$listing->id}")->assertOk();

        $this->assertSame(
            ['Gübrə', 'Kaliumlu gübrələr', 'Kalium sulfat'],
            array_column($res->json('data.category_path'), 'name'),
        );
        $this->assertSame(
            ['fertilizer', 'test-potassium', 'test-potassium-sulfate'],
            array_column($res->json('data.category_path'), 'slug'),
        );
    }

    public function test_filtering_by_a_parent_category_includes_descendant_listings(): void
    {
        $inLeaf = Listing::factory()->create(['category_id' => $this->leaf->id]);
        $other = Listing::factory()->create([
            'category_id' => Category::where('slug', 'seed')->firstOrFail()->id,
        ]);

        $ids = collect($this->getJson("/api/listings?category_id={$this->root->id}")->assertOk()
            ->json('data'))->pluck('id');

        $this->assertContains($inLeaf->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_filtering_by_the_leaf_still_works(): void
    {
        $listing = Listing::factory()->create(['category_id' => $this->leaf->id]);

        $ids = collect($this->getJson("/api/listings?category_id={$this->leaf->id}")->assertOk()
            ->json('data'))->pluck('id');

        $this->assertContains($listing->id, $ids);
    }

    public function test_subtree_ids_covers_all_three_levels(): void
    {
        $ids = Category::subtreeIds($this->root->id);

        $this->assertContains($this->root->id, $ids);
        $this->assertContains($this->mid->id, $ids);
        $this->assertContains($this->leaf->id, $ids);
    }
}
