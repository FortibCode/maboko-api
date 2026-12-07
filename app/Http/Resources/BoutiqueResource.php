<?php

namespace App\Http\Resources;

use App\Models\Boutique;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property-read Boutique $resource */
class BoutiqueResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $b = $this->resource;

        return [
            'id' => $b->id,
            'utilisateurId' => $b->utilisateur_id,
            'nom' => $b->nom,
            'categorie' => $b->categorie,
            'description' => $b->description,
            'ville' => $b->ville,
            'quartier' => $b->quartier,
            'adresse' => $b->adresse,
            'telephone' => $b->telephone,
            'whatsapp' => $b->whatsapp,
            'horaires' => $b->horaires,
            'livraison' => $b->livraison,
            'couvertureUrl' => $b->couverture_url,
            'ouverteMaintenant' => $b->estOuverte(),
            'statutValidation' => $b->statut_validation,
            'motifRefus' => $b->motif_refus,
        ];
    }
}
