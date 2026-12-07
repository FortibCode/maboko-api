<?php

namespace App\Http\Controllers;

use App\Http\Resources\PostResource;
use App\Models\Favori;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\User;
use App\Services\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fil d'actualité (§5.1.4) : publications des artisans suivis, photos de
 * réalisations, likes et commentaires.
 */
class PostController extends Controller
{
    public function __construct(private MediaService $media) {}

    /**
     * Fil personnalisé : les publications des artisans suivis et les siennes.
     *
     * Sans abonnement, le fil bascule sur les publications récentes de la
     * plateforme — un fil vide à la première ouverture ne donne aucune raison
     * de revenir.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $utilisateur = $request->user();

        $suivis = $utilisateur->abonnementsArtisans()->pluck('users.id');

        $requete = Post::query()
            ->with(['artisan:id,nom,prenom,avatar_url,role', 'artisan.artisan:id,utilisateur_id', 'artisan.boutique', 'medias'])
            ->whereIn('artisan_id', User::visiblesDansLeFil()->select('id'))
            ->withLikeDe($utilisateur->id)
            ->withEnregistrementDe($utilisateur->id)
            ->latest();

        if ($request->boolean('enregistres')) {
            $requete->whereHas('enregistrements', fn ($q) => $q->where('user_id', $utilisateur->id));
        }

        if ($request->boolean('abonnements') && $suivis->isNotEmpty()) {
            $requete->whereIn('artisan_id', $suivis->push($utilisateur->id));
        }

        // Portfolio d'un artisan precis (§5.1.6). Sans ce filtre, un client
        // consultant une fiche ne pouvait pas voir ses realisations : seul le
        // fil global etait interrogeable.
        if ($request->filled('artisan')) {
            $requete->where('artisan_id', $request->integer('artisan'));
        }

        // Onglets du profil public : publications avec vidéo, ou photos seules.
        if ($request->input('type') === 'videos') {
            $requete->whereHas('medias', fn ($q) => $q->where('type', PostMedia::TYPE_VIDEO));
        } elseif ($request->input('type') === 'photos') {
            $requete->whereDoesntHave('medias', fn ($q) => $q->where('type', PostMedia::TYPE_VIDEO));
        }

        $page = $requete->cursorPaginate(15);

        // L'auteur est-il déjà dans « Mes artisans de confiance » ? Une seule
        // requête pour toute la page.
        $fiches = $page->getCollection()->map(fn (Post $post) => $post->artisan?->artisan?->id)->filter();
        $deConfiance = Favori::where('user_id', $utilisateur->id)
            ->whereIn('artisan_id', $fiches)
            ->pluck('artisan_id')
            ->flip();
        $page->getCollection()->each(fn (Post $post) => $post->setAttribute(
            'auteur_en_confiance',
            $post->artisan?->artisan !== null && $deConfiance->has($post->artisan->artisan->id),
        ));

        return PostResource::collection($page);
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->user()->estBoutiqueEnAttente()) {
            return response()->json([
                'message' => 'Votre boutique pourra publier dès que l’équipe Maboko l’aura validée.',
            ], 403);
        }

        $donnees = $request->validate([
            'artisan_category' => 'sometimes|nullable|string|max:255',
            'description' => 'required|string|max:2000',
            // Une image seule, ou une galerie : les deux formes sont acceptées.
            'image_url' => 'required_without:medias|string',
            'medias' => 'required_without:image_url|array|min:1|max:6',
            'medias.*' => 'string',
        ]);

        $sources = $donnees['medias'] ?? [$donnees['image_url']];

        // Une seule vidéo par publication : au-delà, la requête dépasserait
        // la taille acceptée par le serveur.
        $estVideo = fn (string $source) => str_starts_with($source, 'data:video/');
        if (count(array_filter($sources, $estVideo)) > 1) {
            $message = 'Une seule vidéo par publication.';

            return response()->json(['message' => $message, 'errors' => ['medias' => [$message]]], 422);
        }

        try {
            $medias = array_map(
                fn (string $source) => $estVideo($source)
                    ? ['url' => $this->media->enregistrerVideo($source, 'publications'), 'type' => PostMedia::TYPE_VIDEO]
                    : ['url' => $this->media->enregistrerImage($source, 'publications'), 'type' => PostMedia::TYPE_IMAGE],
                $sources,
            );
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['medias' => [$e->getMessage()]],
            ], 422);
        }

        $categorie = trim((string) ($donnees['artisan_category'] ?? ''));
        if ($categorie === '') {
            $categorie = match (true) {
                $request->user()->estArtisan() => 'Réalisation',
                $request->user()->estBoutique() => $request->user()->boutique->categorie ?? 'Boutique',
                default => 'Publication client',
            };
        }

        $post = DB::transaction(function () use ($donnees, $request, $medias, $categorie) {
            // L'auteur vient du jeton, jamais du corps de la requête.
            $post = Post::create([
                'artisan_id' => $request->user()->id,
                'artisan_category' => $categorie,
                'description' => $donnees['description'],
                'image_url' => $medias[0]['url'],
                'likes_count' => 0,
                'comments_count' => 0,
            ]);

            foreach ($medias as $ordre => $media) {
                PostMedia::create(['post_id' => $post->id, 'url' => $media['url'], 'type' => $media['type'], 'ordre' => $ordre]);
            }

            return $post;
        });

        return response()->json([
            'message' => 'Publication enregistrée.',
            'post' => new PostResource($post->load(['artisan:id,nom,prenom,avatar_url,role', 'artisan.artisan:id,utilisateur_id', 'medias'])),
        ], 201);
    }

    /** Une publication ne se supprime que par son auteur ou l'administration. */
    public function destroy(Request $request, Post $post): JsonResponse
    {
        $utilisateur = $request->user();

        if ($post->artisan_id !== $utilisateur->id && ! $utilisateur->estAdmin()) {
            return response()->json(['message' => 'Accès refusé.'], 403);
        }

        $post->delete();

        return response()->json(['message' => 'Publication supprimée.']);
    }
}
