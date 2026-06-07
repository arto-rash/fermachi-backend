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

        $query = Category::query()->where('is_active', true);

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
