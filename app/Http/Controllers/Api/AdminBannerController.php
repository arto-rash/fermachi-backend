<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\BannerResource;
use App\Models\Banner;
use App\Support\AdminAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Banners (admin)
 *
 * Admin CRUD for the dashboard promo carousel. The image is uploaded first via
 * POST /uploads/image; its returned URL is then saved here as `image_url`.
 */
class AdminBannerController extends Controller
{
    /** Every banner (including inactive), in carousel order, for the editor. */
    public function index(): AnonymousResourceCollection
    {
        return BannerResource::collection(Banner::query()->ordered()->get());
    }

    public function store(Request $request): JsonResponse
    {
        $banner = Banner::create($this->validateData($request));
        // Reflect DB defaults (is_active, sort_order) the payload may have omitted.
        $banner->refresh();
        AdminAudit::record($request->user(), AdminAction::BannerCreated, AdminAudit::BANNER, $banner->id, $banner->title);

        return BannerResource::make($banner)->response()->setStatusCode(201);
    }

    public function update(Request $request, Banner $banner): BannerResource
    {
        $banner->update($this->validateData($request, $banner));
        if ($banner->wasChanged()) {
            AdminAudit::record($request->user(), AdminAction::BannerUpdated, AdminAudit::BANNER, $banner->id, $banner->title, [
                'fields' => array_values(array_diff(array_keys($banner->getChanges()), ['updated_at'])),
            ]);
        }

        return BannerResource::make($banner);
    }

    public function destroy(Request $request, Banner $banner): JsonResponse
    {
        $banner->delete();
        AdminAudit::record($request->user(), AdminAction::BannerDeleted, AdminAudit::BANNER, $banner->id, $banner->title);

        return response()->json(null, 204);
    }

    /** image_url is required on create, optional (kept) on update. */
    private function validateData(Request $request, ?Banner $banner = null): array
    {
        return $request->validate([
            'title' => ['nullable', 'string', 'max:120'],
            // Off for artwork that carries its own headline.
            'show_title' => ['sometimes', 'boolean'],
            'image_url' => [$banner ? 'sometimes' : 'required', 'string', 'max:2048'],
            'link_url' => ['nullable', 'string', 'max:2048'],
            // Sent by the uploader, which has the natural size in hand.
            'image_width' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'image_height' => ['nullable', 'integer', 'min:1', 'max:20000'],
            // The visible rectangle, in fractions of the original.
            'crop_x' => ['nullable', 'numeric', 'between:0,1'],
            'crop_y' => ['nullable', 'numeric', 'between:0,1'],
            'crop_w' => ['nullable', 'numeric', 'between:0.01,1'],
            'crop_h' => ['nullable', 'numeric', 'between:0.01,1'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);
    }
}
