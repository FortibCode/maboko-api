<?php

namespace App\Http\Resources;

use App\Models\Artisan;
use App\Models\Favori;
use App\Models\Publicite;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fiche artisan telle que la consulte un client (§5.1.6).
 *
 * @property-read Artisan $resource
 */
class ArtisanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $utilisateur = $request->user();
        $estFavori = isset($this->resource->est_favori)
            ? (bool) $this->resource->est_favori
            : ($utilisateur !== null
                && Favori::where('user_id', $utilisateur->id)
                    ->where('artisan_id', $this->resource->id)
                    ->exists());

        return [
            'id' => $this->resource->id,
            'utilisateur' => new UtilisateurResource($this->whenLoaded('utilisateur')),
            'specialite' => $this->resource->specialite,
            'bio' => $this->resource->bio,
            'adresse' => $this->resource->adresse,
            'zoneIntervention' => $this->resource->zone_intervention,
            'rayonKm' => $this->resource->rayon_km,

            'noteMoyenne' => (float) $this->resource->note_moyenne,
            'nbAvis' => $this->resource->nb_avis,
            'nbMissionsTerminees' => $this->resource->nb_missions_terminees,

            'metiers' => MetierResource::collection($this->whenLoaded('metiers')),
            'badges' => BadgeResource::collection($this->whenLoaded('badges')),
            'avis' => AvisResource::collection($this->whenLoaded('avis')),

            'localProfessionnel' => $this->resource->local_professionnel,
            'plan' => $this->whenLoaded('abonnementActif', fn () => $this->resource->abonnementActif?->plan?->slug),
            // Précalculé pour toute la page par la recherche ; sinon (fiche
            // seule), une requête suffit.
            'estSponsorise' => (bool) ($this->resource->est_sponsorise
                ?? Publicite::enCours()->where('artisan_id', $this->resource->utilisateur_id)->exists()),
            'estFavori' => $estFavori,

            // Presente uniquement sur une recherche geolocalisee.
            'distanceKm' => $this->when(
                isset($this->resource->distance_km),
                fn () => round((float) $this->resource->distance_km, 1),
            ),
        ];
    }
}
