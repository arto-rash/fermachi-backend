<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingType;
use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @group Catalog
 *
 * Read-only category taxonomy that drives listing types, pricing units,
 * and discovery filters.
 */
class CategoryController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'type' => ['nullable', Rule::in(ListingType::values())],
        ]);

        // Roots with their subtree nested (three levels max). Clients that
        // predate the taxonomy read this exactly as the flat root list they
        // always got; newer ones drill into `children`.
        $order = fn ($q) => $q->where('is_active', true)->orderBy('sort_order')->orderBy('name');

        $query = Category::query()
            ->where('is_active', true)
            ->whereNull('parent_id')
            ->with(['children' => $order, 'children.children' => $order]);

        if ($request->filled('type')) {
            $query->ofType($request->string('type')->toString());
        }

        return CategoryResource::collection($query->orderBy('name')->get());
    }

    public function show(Category $category): CategoryResource
    {
        return CategoryResource::make($category);
    }
}
