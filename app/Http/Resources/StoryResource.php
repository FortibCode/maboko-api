<?php

namespace App\Http\Resources;

use App\Models\Story;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Story : mise en avant d'un travail récent, visible 24 heures (§5.1.4).
 *
 * @property-read Story $resource
 */
class StoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $auteur = $this->resource->artisan;

        return [
            'id' => $this->resource->id,
            'auteur' => [
                'id' => $auteur->id,
                'artisanId' => $auteur->artisan?->id,
                'role' => $auteur->role,
                'nomComplet' => trim(($auteur->prenom ?? '').' '.$auteur->nom) ?: 'Artisan Maboko',
                'avatarUrl' => $auteur->avatar_url,
            ],
            'type' => $this->resource->type ?? Story::TYPE_IMAGE,
            'mediaUrl' => $this->resource->media_url,
            'legende' => $this->resource->legende,
            'couleurFond' => $this->resource->couleur_fond,
            // Renseigné par StoryController::index (withExists) : sert à
            // griser le cercle d'une story déjà regardée, comme sur Instagram.
            'dejaVue' => (bool) ($this->resource->deja_vue ?? false),
            'publieLe' => $this->resource->created_at?->toIso8601String(),
            'expireLe' => $this->resource->expire_at->toIso8601String(),
        ];
    }
}
