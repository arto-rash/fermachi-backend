<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BannerResource;
use App\Models\Banner;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Banners
 *
 * Promotional banners shown as a carousel at the top of the member dashboard.
 * Public + read-only; admins manage them via the admin endpoints. Returns an
 * empty list (the clients then render nothing) when no active banners exist.
 */
class BannerController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return BannerResource::collection(
            Banner::query()->active()->ordered()->get()
        );
    }
}
