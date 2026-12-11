<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

class CardResource extends PublicCardResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'remove_promotional_branding' => (bool) $this->remove_promotional_branding,
            'can_remove_promotional_branding' => (bool) $this->can_remove_promotional_branding,
            ...parent::toArray($request),
            'assets' => CardAssetResource::collection($this->whenLoaded('assets')),
            'links' => CardLinkResource::collection($this->whenLoaded('links')),
            'theme_settings' => $this->theme_settings,
            'is_published' => $this->is_published,
            'archived_at' => $this->archived_at?->toISOString(),
            'effective_archived' => $this->effective_archived,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
