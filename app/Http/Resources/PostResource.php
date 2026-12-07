<?php

namespace App\Http\Resources;

use App\Models\Post;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Publication du fil d'actualité (§5.1.4).
 *
 * @property-read Post $resource
 */
class PostResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // artisan_id est obligatoire et contraint : l'auteur existe toujours.
        $auteur = $this->resource->artisan;

        return [
            'id' => $this->resource->id,
            'auteur' => [
                'id' => $auteur->id,
                'artisanId' => $auteur->artisan?->id,
                'role' => $auteur->role,
                'nomComplet' => trim(($auteur->prenom ?? '').' '.$auteur->nom) ?: 'Utilisateur Maboko',
                'avatarUrl' => $auteur->avatar_url,
                'metier' => $this->resource->artisan_category,
                // Boutique : de quoi afficher le badge et les boutons
                // Appeler, WhatsApp et Itinéraire sous la publication.
                'boutique' => $auteur->estBoutique() && $auteur->relationLoaded('boutique') && $auteur->boutique
                    ? [
                        'categorie' => $auteur->boutique->categorie,
                        'telephone' => $auteur->boutique->telephone,
                        'whatsapp' => $auteur->boutique->whatsapp,
                        'quartier' => $auteur->boutique->quartier,
                        'adresse' => $auteur->boutique->adresse,
                        'ouverteMaintenant' => $auteur->boutique->estOuverte(),
                    ]
                    : null,
            ],
            'medias' => $this->resource->relationLoaded('medias') && $this->resource->medias->isNotEmpty()
                ? $this->resource->medias->pluck('url')
                // Les publications antérieures aux médias multiples ne portent
                // qu'une image, sur la colonne historique.
                : [$this->resource->image_url],
            // Même ordre que « medias » : image ou video pour chacun.
            'typesMedias' => $this->resource->relationLoaded('medias') && $this->resource->medias->isNotEmpty()
                ? $this->resource->medias->map(fn ($m) => $m->type ?: 'image')->values()
                : ['image'],
            'description' => $this->resource->description,
            'likesCount' => $this->resource->likes_count,
            'commentsCount' => $this->resource->comments_count,
            // Calculé en une requête pour tout le fil, jamais post par post.
            'isLiked' => (bool) ($this->resource->aime_par_utilisateur ?? false),
            'isSaved' => (bool) ($this->resource->enregistre_par_utilisateur ?? false),
            // L'auteur figure dans « Mes artisans de confiance » du lecteur.
            'auteurEnConfiance' => (bool) ($this->resource->auteur_en_confiance ?? false),
            'publieLe' => $this->resource->created_at?->toIso8601String(),
        ];
    }
}
