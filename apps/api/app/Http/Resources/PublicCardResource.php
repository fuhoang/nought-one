<?php

namespace App\Http\Resources;

use App\Support\CardAppearance;
use App\Support\CardQr;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicCardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'show_promotional_branding' => ! ($this->can_remove_promotional_branding && $this->remove_promotional_branding),
            'slug' => $this->slug,
            'display_name' => $this->display_name,
            'job_title' => $this->job_title,
            'company' => $this->company,
            'bio' => $this->bio,
            'phone' => $this->phone,
            'email' => $this->email,
            'website' => $this->website,
            'location' => $this->location,
            ...CardAppearance::effective($this->resource),
            'qr_settings' => CardQr::effective($this->resource),
            'assets' => PublicCardAssetResource::collection($this->whenLoaded('assets')),
            'links' => $this->whenLoaded('links', fn () => PublicCardLinkResource::collection($this->links->where('is_visible', true)->values())),
        ];
    }
}
