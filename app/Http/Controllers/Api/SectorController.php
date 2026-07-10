<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SectorResource;
use App\Models\Sector;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Catalog
 *
 * Read-only list of production sectors, shown as picker cards in the
 * registration wizard.
 */
class SectorController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return SectorResource::collection(
            Sector::query()->active()->orderBy('sort_order')->get()
        );
    }
}
