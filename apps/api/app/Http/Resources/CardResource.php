<?php

namespace App\Http\Resources;

use App\Services\Entitlements;
use Illuminate\Http\Request;

class CardResource extends PublicCardResource
{
    public function toArray(Request $request): array
    {
        $public = parent::toArray($request);

        return [
            'id' => $this->id,
            'remove_promotional_branding' => (bool) $this->remove_promotional_branding,
            'can_remove_promotional_branding' => (bool) $this->can_remove_promotional_branding,
            ...$public,
            'assets' => CardAssetResource::collection($this->whenLoaded('assets')),
            'links' => CardLinkResource::collection($this->whenLoaded('links')),
            'can_use_premium_appearance' => (bool) $this->can_use_premium_appearance,
            'appearance_enforcement_enabled' => app(Entitlements::class)->enforcementEnabled(),
            'effective_appearance' => [
                'template_key' => $public['template_key'],
                'theme_settings' => $public['theme_settings'],
            ],
            'template_key' => $this->template_key,
            'theme_settings' => $this->theme_settings,
            'is_published' => $this->is_published,
            'archived_at' => $this->archived_at?->toISOString(),
            'effective_archived' => $this->effective_archived,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
