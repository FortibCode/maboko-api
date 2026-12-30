<?php

namespace App\Http\Controllers;

use App\Http\Resources\BoutiqueResource;
use App\Models\Artisan;
use App\Models\Follow;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\Story;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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
                // Mêmes filtres que les listes, pour que le compteur corresponde.
                'abonnes' => $this->visibles($utilisateur->abonnes())->count(),
                'abonnements' => $this->visibles($utilisateur->abonnementsArtisans())->count(),
                'estAbonne' => Follow::where('follower_id', $moi->id)->where('artisan_id', $utilisateur->id)->exists(),
                'estMoi' => $moi->id === $utilisateur->id,
                'peutEtreSuivi' => $utilisateur->peutEtreSuivi(),
                'storyEnLigne' => Story::visibles()->where('artisan_id', $utilisateur->id)->exists(),
            ],
        ]);
    }

    /** Liste des abonnés d'un compte, visible par tous comme sur Instagram. */
    public function abonnes(Request $request, User $utilisateur): JsonResponse
    {
        return $this->liste($request, $utilisateur, $utilisateur->abonnes());
    }

    /** Liste des comptes suivis par un membre. */
    public function abonnements(Request $request, User $utilisateur): JsonResponse
    {
        return $this->liste($request, $utilisateur, $utilisateur->abonnementsArtisans());
    }

    /**
     * Une ligne par membre : photo, nom, métier et « je le suis déjà ? ».
     * Jamais le téléphone, l'email ni l'adresse.
     */
    private function liste(Request $request, User $utilisateur, BelongsToMany $relation): JsonResponse
    {
        $moi = $request->user();

        if ($utilisateur->estAdmin()
            || ($utilisateur->estBoutiqueEnAttente() && $moi->titulaire()->id !== $utilisateur->titulaire()->id)) {
            return response()->json(['message' => 'Profil introuvable.'], 404);
        }

        $recherche = mb_strtolower(trim((string) $request->query('q', '')));

        $page = $this->visibles($relation)
            ->when($recherche !== '', fn ($q) => $q->where(fn ($r) => $r
                ->whereRaw('LOWER(users.nom) LIKE ?', ["%{$recherche}%"])
                ->orWhereRaw('LOWER(users.prenom) LIKE ?', ["%{$recherche}%"])))
            ->with(['artisan.metiers:id,nom', 'boutique'])
            ->orderByPivot('created_at', 'desc')
            ->paginate(30, ['users.*']);

        $suivisParMoi = Follow::where('follower_id', $moi->id)
            ->whereIn('artisan_id', $page->getCollection()->pluck('id'))
            ->pluck('artisan_id')
            ->flip();

        return response()->json([
            'data' => $page->getCollection()->map(fn (User $membre) => [
                'id' => $membre->id,
                'role' => $membre->role,
                'nomComplet' => trim(($membre->prenom ?? '').' '.$membre->nom) ?: 'Membre Maboko',
                'avatarUrl' => $membre->avatar_url,
                'metier' => $membre->artisan
                    ? ($membre->artisan->metiers->pluck('nom')->join(' · ') ?: $membre->artisan->specialite)
                    : $membre->boutique?->categorie,
                'estAbonne' => $suivisParMoi->has($membre->id),
                'peutEtreSuivi' => $membre->peutEtreSuivi(),
                'estMoi' => $membre->id === $moi->id,
            ])->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'derniere' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** Ni admins ni boutiques en attente de validation dans les listes. */
    private function visibles(BelongsToMany $relation): BelongsToMany
    {
        return $relation
            ->whereNotIn('users.role', [User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN])
            ->visiblesDansLeFil();
    }
}
