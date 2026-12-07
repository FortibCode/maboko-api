<?php

namespace App\Http\Controllers;

use App\Http\Resources\BoutiqueResource;
use App\Models\Artisan;
use App\Models\Follow;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\Story;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Profil public d'un membre, façon Instagram : ce qu'on voit en touchant son
 * nom dans le fil. Photo, nom, métier, bio et compteurs uniquement — jamais
 * le téléphone, l'email ni l'adresse.
 */
class ProfilPublicController extends Controller
{
    public function show(Request $request, User $utilisateur): JsonResponse
    {
        $moi = $request->user();

        if ($utilisateur->estAdmin()) {
            return response()->json(['message' => 'Profil introuvable.'], 404);
        }

        // Une boutique non validée n'est visible que de son propriétaire.
        $boutique = $utilisateur->estBoutique() ? $utilisateur->boutique : null;
        if ($utilisateur->estBoutiqueEnAttente() && $moi->titulaire()->id !== $utilisateur->titulaire()->id) {
            return response()->json(['message' => 'Profil introuvable.'], 404);
        }

        $artisan = $utilisateur->estArtisan()
            ? Artisan::where('utilisateur_id', $utilisateur->id)->with('metiers:id,nom')->first()
            : null;

        $publications = Post::where('artisan_id', $utilisateur->id);

        return response()->json([
            'data' => [
                'id' => $utilisateur->id,
                'artisanId' => $artisan?->id,
                'role' => $utilisateur->role,
                'nomComplet' => trim(($utilisateur->prenom ?? '').' '.$utilisateur->nom) ?: 'Membre Maboko',
                'matricule' => $utilisateur->matricule,
                'avatarUrl' => $utilisateur->avatar_url,
                'metier' => $artisan
                    ? ($artisan->metiers->pluck('nom')->join(' · ') ?: $artisan->specialite)
                    : $boutique?->categorie,
                'bio' => $artisan !== null ? $artisan->bio : $boutique?->description,
                // Fiche de la boutique : horaires, adresse, contact (null sinon).
                'boutique' => $boutique ? new BoutiqueResource($boutique) : null,
                'publications' => (clone $publications)->count(),
                'videos' => (clone $publications)
                    ->whereHas('medias', fn ($q) => $q->where('type', PostMedia::TYPE_VIDEO))
                    ->count(),
                'abonnes' => Follow::where('artisan_id', $utilisateur->id)->count(),
                'abonnements' => Follow::where('follower_id', $utilisateur->id)->count(),
                'estAbonne' => Follow::where('follower_id', $moi->id)->where('artisan_id', $utilisateur->id)->exists(),
                'estMoi' => $moi->id === $utilisateur->id,
                'storyEnLigne' => Story::visibles()->where('artisan_id', $utilisateur->id)->exists(),
            ],
        ]);
    }
}
