<?php

namespace App\Http\Controllers;

use App\Http\Resources\PostResource;
use App\Models\Favori;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostVue;
use App\Models\User;
use App\Services\FilPourToi;
use App\Services\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fil d'actualité (§5.1.4) : publications des artisans suivis, photos de
 * réalisations, likes et commentaires.
 */
class PostController extends Controller
{
    public function __construct(private MediaService $media, private FilPourToi $pourToi) {}

    /** Relations nécessaires à l'affichage d'une publication dans le fil. */
    private const RELATIONS_FIL = ['artisan:id,nom,prenom,avatar_url,role', 'artisan.artisan:id,utilisateur_id', 'artisan.boutique', 'medias'];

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

        // Fil principal « Pour toi » : classé selon les goûts du membre.
        if ($request->input('mode') === 'pour_toi') {
            return $this->pourToi($request);
        }

        $suivis = $utilisateur->abonnementsArtisans()->pluck('users.id');

        $requete = Post::query()
            ->with(self::RELATIONS_FIL)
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
        $this->marquerConfiance($page->getCollection(), $utilisateur);

        return PostResource::collection($page);
    }

    /**
     * Une page du fil « Pour toi ». La graine identifie une ouverture ou un
     * rafraîchissement du fil : les pages d'une même graine se suivent sans
     * doublon, une nouvelle graine recalcule le classement.
     */
    private function pourToi(Request $request): AnonymousResourceCollection
    {
        $donnees = $request->validate([
            'page' => 'sometimes|integer|min:1|max:1000',
            'graine' => 'sometimes|integer|min:0|max:2147483647',
        ]);
        $utilisateur = $request->user();
        $page = (int) ($donnees['page'] ?? 1);
        $graine = (int) ($donnees['graine'] ?? now()->format('YmdH'));

        $classement = $this->pourToi->classement($utilisateur, $graine);
        $ids = array_slice($classement, ($page - 1) * FilPourToi::PAR_PAGE, FilPourToi::PAR_PAGE);
        $rang = array_flip($ids);

        $publications = Post::query()
            ->with(self::RELATIONS_FIL)
            ->withLikeDe($utilisateur->id)
            ->withEnregistrementDe($utilisateur->id)
            ->whereIn('id', $ids)
            // Une publication supprimée ou un auteur masqué depuis le calcul disparaît.
            ->whereIn('artisan_id', User::visiblesDansLeFil()->select('id'))
            ->get()
            ->sortBy(fn (Post $post) => $rang[$post->id])
            ->values();

        $this->marquerConfiance($publications, $utilisateur);

        return PostResource::collection($publications)->additional([
            'meta' => [
                'page' => $page,
                'derniere' => $page * FilPourToi::PAR_PAGE >= count($classement),
                'graine' => $graine,
            ],
        ]);
    }

    /**
     * Publications vues dans le fil : elles descendront au prochain
     * rafraîchissement. Envoyées par lots par l'application.
     */
    public function marquerVues(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'ids' => 'required|array|max:100',
            'ids.*' => 'integer',
        ]);

        $existants = Post::whereIn('id', $donnees['ids'])->pluck('id');
        $maintenant = now();

        PostVue::insertOrIgnore($existants->map(fn (int $id) => [
            'user_id' => $request->user()->id,
            'post_id' => $id,
            'vu_at' => $maintenant,
        ])->all());

        return response()->json(['message' => 'Vues enregistrées.', 'enregistrees' => $existants->count()]);
    }

    /**
     * Nombre de publications parues depuis l'ouverture du fil, pour la bulle
     * « Nouvelles publications ». Les siennes ne comptent pas.
     */
    public function nouveautes(Request $request): JsonResponse
    {
        $donnees = $request->validate(['depuis' => 'required|date']);

        $nombre = Post::query()
            ->whereIn('artisan_id', User::visiblesDansLeFil()->select('id'))
            ->where('artisan_id', '!=', $request->user()->id)
            ->where('created_at', '>', Carbon::parse($donnees['depuis']))
            ->count();

        return response()->json(['nouvelles' => $nombre]);
    }

    /**
     * L'auteur est-il déjà dans « Mes artisans de confiance » ? Une seule
     * requête pour toute la page.
     *
     * @param  Collection<int, Post>  $publications
     */
    private function marquerConfiance(Collection $publications, User $utilisateur): void
    {
        $fiches = $publications->map(fn (Post $post) => $post->artisan?->artisan?->id)->filter();
        $deConfiance = Favori::where('user_id', $utilisateur->id)
            ->whereIn('artisan_id', $fiches)
            ->pluck('artisan_id')
            ->flip();
        $publications->each(fn (Post $post) => $post->setAttribute(
            'auteur_en_confiance',
            $post->artisan?->artisan !== null && $deConfiance->has($post->artisan->artisan->id),
        ));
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
