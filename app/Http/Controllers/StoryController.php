<?php

namespace App\Http\Controllers;

use App\Http\Resources\StoryResource;
use App\Models\Story;
use App\Models\StoryVue;
use App\Models\User;
use App\Services\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use RuntimeException;

/**
 * Stories mettant en avant les travaux récents (§4.1, §5.1.4).
 * Elles restent visibles 24 heures.
 */
class StoryController extends Controller
{
    private const DUREE_HEURES = 24;

    public function __construct(private MediaService $media) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $moi = $request->user()->id;

        // Comme sur Instagram : les stories des artisans suivis (et les
        // miennes) d'abord, puis celles de tous les autres artisans, pour que
        // la barre ne soit jamais vide dès qu'un artisan a publié.
        $prioritaires = $request->user()->abonnementsArtisans()
            ->pluck('users.id')
            ->push($moi)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $marques = implode(',', array_fill(0, $prioritaires->count(), '?'));

        $stories = Story::visibles()
            ->with(['artisan:id,nom,prenom,avatar_url,role', 'artisan.artisan:id,utilisateur_id'])
            ->whereIn('artisan_id', User::visiblesDansLeFil()->select('id'))
            ->withExists(['vues as deja_vue' => fn ($q) => $q->where('user_id', $moi)])
            ->orderByRaw("CASE WHEN artisan_id IN ({$marques}) THEN 0 ELSE 1 END", $prioritaires->all())
            ->latest()
            ->limit(50)
            ->get();

        return StoryResource::collection($stories);
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->user()->estBoutiqueEnAttente()) {
            return response()->json([
                'message' => 'Votre boutique pourra publier des stories dès que l’équipe Maboko l’aura validée.',
            ], 403);
        }

        // Sans « type », l'ancienne application envoie une photo : on garde
        // ce comportement par défaut.
        $donnees = $request->validate([
            'type' => 'sometimes|in:image,video,texte',
            'media_url' => 'required_unless:type,texte|nullable|string',
            'legende' => 'required_if:type,texte|nullable|string|max:500',
            'couleur_fond' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $type = $donnees['type'] ?? Story::TYPE_IMAGE;
        $url = null;

        if ($type !== Story::TYPE_TEXTE) {
            try {
                $url = $type === Story::TYPE_VIDEO
                    ? $this->media->enregistrerVideo($donnees['media_url'], 'stories')
                    : $this->media->enregistrerImage($donnees['media_url'], 'stories');
            } catch (RuntimeException $e) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['media_url' => [$e->getMessage()]],
                ], 422);
            }
        }

        $story = Story::create([
            'artisan_id' => $request->user()->id,
            'type' => $type,
            'media_url' => $url,
            'legende' => $donnees['legende'] ?? null,
            'couleur_fond' => $type === Story::TYPE_TEXTE ? ($donnees['couleur_fond'] ?? '#B35B28') : null,
            'expire_at' => now()->addHours(self::DUREE_HEURES),
        ]);

        return response()->json([
            'message' => 'Story publiée pour 24 heures.',
            'story' => new StoryResource($story->load('artisan:id,nom,prenom,avatar_url,role')),
        ], 201);
    }

    /**
     * Stories encore visibles de l'artisan connecté, avec leur nombre de vues
     * (écran « Mes stories »).
     */
    public function mesStories(Request $request): JsonResponse
    {
        $stories = Story::visibles()
            ->where('artisan_id', $request->user()->id)
            ->latest()
            ->get()
            ->map(fn (Story $story) => [
                'id' => $story->id,
                'type' => $story->type ?? Story::TYPE_IMAGE,
                // Clés camelCase lues par l'application, comme /stories.
                'mediaUrl' => $story->media_url,
                'legende' => $story->legende,
                'couleurFond' => $story->couleur_fond,
                'vuesCount' => $story->vues_count,
                'publieLe' => $story->created_at?->toIso8601String(),
                'expireLe' => $story->expire_at->toIso8601String(),
                // Anciennes clés, gardées pour les versions déjà installées.
                'media_url' => $story->media_url,
                'vues_count' => $story->vues_count,
                'expire_at' => $story->expire_at->toIso8601String(),
            ]);

        return response()->json(['data' => $stories]);
    }

    /** Personnes ayant vu la story, réservé à son auteur. */
    public function voirVues(Request $request, Story $story): JsonResponse
    {
        if ($story->artisan_id !== $request->user()->id) {
            return response()->json(['message' => 'Seul l\'auteur de la story voit qui l\'a regardée.'], 403);
        }

        $vues = $story->vues()
            ->with('utilisateur:id,nom,prenom,avatar_url')
            ->latest()
            ->get()
            ->map(fn (StoryVue $vue) => [
                'id' => $vue->utilisateur->id,
                'nom' => $vue->utilisateur->nom,
                'prenom' => $vue->utilisateur->prenom,
                'avatarUrl' => $vue->utilisateur->avatar_url,
                'vueLe' => $vue->created_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $vues]);
    }

    /**
     * Enregistre que l'utilisateur connecté a vu la story. Une même personne
     * ne compte qu'une fois, et l'auteur ne se compte pas lui-même.
     */
    public function marquerVue(Request $request, Story $story): JsonResponse
    {
        $utilisateur = $request->user();

        if ($story->artisan_id !== $utilisateur->id) {
            $vue = StoryVue::firstOrCreate([
                'story_id' => $story->id,
                'user_id' => $utilisateur->id,
            ]);

            if ($vue->wasRecentlyCreated) {
                $story->increment('vues_count');
            }
        }

        return response()->json(['vuesCount' => $story->fresh()->vues_count]);
    }

    public function destroy(Request $request, Story $story): JsonResponse
    {
        if ($story->artisan_id !== $request->user()->id) {
            return response()->json(['message' => 'Seul l\'auteur peut supprimer cette story.'], 403);
        }

        $story->delete();

        return response()->json(['message' => 'Story supprimée.']);
    }
}
