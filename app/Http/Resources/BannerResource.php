<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BannerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            // False when the artwork has its own headline: the clients then use
            // the title only as alt text.
            'show_title' => (bool) ($this->show_title ?? true),
            'image_url' => $this->image_url,
            // The picture's own proportions; the slot follows them, within limits.
            'image_width' => $this->image_width,
            'image_height' => $this->image_height,
            // The visible rectangle, as fractions of the original. Null means
            // show the whole picture.
            'crop' => $this->crop_w !== null ? [
                'x' => (float) $this->crop_x,
                'y' => (float) $this->crop_y,
                'w' => (float) $this->crop_w,
                'h' => (float) $this->crop_h,
            ] : null,
            'link_url' => $this->link_url,
            'is_active' => (bool) $this->is_active,
            'sort_order' => (int) $this->sort_order,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
