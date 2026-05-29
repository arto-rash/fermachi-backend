<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ImplementResource;
use App\Models\Implement;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Catalog
 */
class ImplementController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return ImplementResource::collection(Implement::orderBy('name')->get());
    }
}
