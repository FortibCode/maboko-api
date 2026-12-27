<?php

namespace App\Services;

use App\Models\Follow;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostVue;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Fil « Pour toi », façon Instagram : ce que le membre aime remonte.
 *
 * Chaque publication reçoit une note :
 *
 *   fraîcheur × affinité × (1 + ½ popularité), divisée par 4 si déjà vue
 *
 * - fraîcheur : 1 à la publication, environ 0,35 au bout d'un jour ;
 * - affinité : auteur suivi, auteur souvent liké, commenté ou enregistré,
 *   catégorie aimée, type de contenu préféré (vidéo ou photo) ;
 * - popularité : likes et commentaires, plafonnée.
 *
 * Le classement est ensuite recomposé : jamais plus de deux publications
 * d'affilée du même auteur, et une place sur cinq réservée à la découverte
 * de comptes avec lesquels le membre n'a encore aucun lien.
 *
 * Le classement d'une « graine » (une ouverture ou un rafraîchissement du
 * fil) est gardé en cache : les pages suivantes restent cohérentes.
 */
class FilPourToi
{
    /** Publications récentes prises en compte. */
    public const FENETRE_CANDIDATS = 500;

    public const PAR_PAGE = 15;

    /** Historique d'interactions pris en compte pour les goûts. */
    private const JOURS_HISTORIQUE = 60;

    /** Une place sur N est réservée à la découverte. */
    private const RYTHME_DECOUVERTE = 5;

    /** Poids des signaux : enregistrer engage plus que commenter, qui engage plus qu'aimer. */
    private const POIDS = ['like' => 1, 'commentaire' => 2, 'enregistrement' => 3];

    /**
     * Identifiants des publications, dans l'ordre du fil.
     *
     * @return list<int>
     */
    public function classement(User $lecteur, int $graine): array
    {
        return Cache::remember(
            "fil-pour-toi:{$lecteur->id}:{$graine}",
            now()->addMinutes(20),
            fn () => $this->calculer($lecteur, $graine),
        );
    }

    /** @return list<int> */
    public function calculer(User $lecteur, int $graine): array
    {
        $candidats = Post::query()
            ->whereIn('artisan_id', User::visiblesDansLeFil()->select('id'))
            ->withExists(['medias as a_video' => fn ($q) => $q->where('type', PostMedia::TYPE_VIDEO)])
            ->latest()
            ->orderByDesc('id')
            ->limit(self::FENETRE_CANDIDATS)
            ->get(['id', 'artisan_id', 'artisan_category', 'likes_count', 'comments_count', 'created_at']);

        if ($candidats->isEmpty()) {
            return [];
        }

        $gouts = $this->gouts($lecteur);
        $vus = PostVue::where('user_id', $lecteur->id)
            ->whereIn('post_id', $candidats->pluck('id'))
            ->pluck('post_id')
            ->flip();
        $maintenant = now();

        $notes = [];
        foreach ($candidats as $post) {
            $heures = abs($maintenant->diffInMinutes($post->created_at)) / 60;
            $fraicheur = 1 / (1 + $heures / 24) ** 1.5;

            $suivi = isset($gouts['suivis'][$post->artisan_id]) ? 1 : 0;
            $affiniteAuteur = min(1, ($gouts['auteurs'][$post->artisan_id] ?? 0) / 5);
            $affiniteCategorie = $gouts['categories'][(string) $post->artisan_category] ?? 0;
            $affiniteType = $gouts['partVideo'] === null
                ? 0
                : ($post->a_video ? $gouts['partVideo'] : 1 - $gouts['partVideo']);

            $affinite = 1 + 1.5 * $suivi + 1.2 * $affiniteAuteur + 0.8 * $affiniteCategorie + 0.4 * $affiniteType;
            $popularite = min(1, log(1 + $post->likes_count + 2 * $post->comments_count) / log(50));

            $note = $fraicheur * $affinite * (1 + 0.5 * $popularite);
            if (isset($vus[$post->id])) {
                $note *= 0.25;
            }

            $notes[] = [
                'id' => $post->id,
                'auteur' => (int) $post->artisan_id,
                'note' => $note,
                // Aucun lien avec l'auteur : candidat aux places de découverte.
                'decouverte' => ! $suivi && $affiniteAuteur == 0 && (int) $post->artisan_id !== $lecteur->id,
            ];
        }

        usort($notes, fn (array $a, array $b) => [$b['note'], $b['id']] <=> [$a['note'], $a['id']]);

        return $this->composer($notes, $graine, $gouts['aDesGouts']);
    }

    /**
     * Recompose le classement : diversité des auteurs, places de découverte.
     *
     * @param  list<array{id: int, auteur: int, note: float, decouverte: bool}>  $restants
     * @return list<int>
     */
    private function composer(array $restants, int $graine, bool $aDesGouts): array
    {
        $hasard = new Randomizer(new Mt19937($graine));
        $resultat = [];
        $auteurs = [];

        while ($restants !== []) {
            $position = count($resultat) + 1;
            $choix = null;

            // Un nouveau membre n'a pas encore de goûts : tout son fil est découverte.
            if ($aDesGouts && $position % self::RYTHME_DECOUVERTE === 0) {
                $options = [];
                foreach ($restants as $cle => $entree) {
                    if ($entree['decouverte'] && self::acceptable($auteurs, $entree['auteur'])) {
                        $options[] = $cle;
                        if (count($options) === 10) {
                            break;
                        }
                    }
                }
                if ($options !== []) {
                    $choix = $options[$hasard->getInt(0, count($options) - 1)];
                }
            }

            if ($choix === null) {
                foreach ($restants as $cle => $entree) {
                    if (self::acceptable($auteurs, $entree['auteur'])) {
                        $choix = $cle;
                        break;
                    }
                }
            }

            $choix ??= array_key_first($restants);

            $resultat[] = $restants[$choix]['id'];
            $auteurs[] = $restants[$choix]['auteur'];
            unset($restants[$choix]);
        }

        return $resultat;
    }

    /**
     * Trois publications d'affilée du même auteur sont interdites tant qu'il
     * reste autre chose à montrer.
     *
     * @param  list<int>  $auteurs  Auteurs déjà placés, dans l'ordre.
     */
    private static function acceptable(array $auteurs, int $auteur): bool
    {
        $n = count($auteurs);

        return $n < 2 || $auteurs[$n - 1] !== $auteur || $auteurs[$n - 2] !== $auteur;
    }

    /**
     * Goûts du membre, déduits de ses interactions récentes et de ses abonnements.
     *
     * @return array{suivis: array<int, int>, auteurs: array<int, float>, categories: array<string, float>, partVideo: float|null, aDesGouts: bool}
     */
    private function gouts(User $lecteur): array
    {
        $depuis = now()->subDays(self::JOURS_HISTORIQUE);
        $colonnes = ['posts.id', 'posts.artisan_id', 'posts.artisan_category'];

        $signaux = [
            'like' => DB::table('likes')
                ->join('posts', 'posts.id', '=', 'likes.likeable_id')
                ->where('likes.likeable_type', Post::class)
                ->where('likes.user_id', $lecteur->id)
                ->where('likes.created_at', '>=', $depuis)
                ->get($colonnes),
            'commentaire' => DB::table('commentaires')
                ->join('posts', 'posts.id', '=', 'commentaires.post_id')
                ->where('commentaires.user_id', $lecteur->id)
                ->where('commentaires.created_at', '>=', $depuis)
                ->get($colonnes),
            'enregistrement' => DB::table('post_enregistrements')
                ->join('posts', 'posts.id', '=', 'post_enregistrements.post_id')
                ->where('post_enregistrements.user_id', $lecteur->id)
                ->where('post_enregistrements.created_at', '>=', $depuis)
                ->get($colonnes),
        ];

        $auteurs = [];
        $categories = [];
        $postsAimes = [];
        foreach ($signaux as $type => $lignes) {
            foreach ($lignes as $ligne) {
                // Ses propres publications ne disent rien de ses goûts.
                if ((int) $ligne->artisan_id === $lecteur->id) {
                    continue;
                }
                $poids = self::POIDS[$type];
                $auteurs[(int) $ligne->artisan_id] = ($auteurs[(int) $ligne->artisan_id] ?? 0) + $poids;
                $cle = (string) $ligne->artisan_category;
                $categories[$cle] = ($categories[$cle] ?? 0) + $poids;
                $postsAimes[(int) $ligne->id] = true;
            }
        }

        // Part de chaque catégorie dans ses interactions (0 à 1).
        $total = array_sum($categories);
        if ($total > 0) {
            $categories = array_map(fn ($v) => $v / $total, $categories);
        }

        // Préférence vidéo ou photo, à partir de trois publications seulement.
        $partVideo = null;
        if (count($postsAimes) >= 3) {
            $avecVideo = PostMedia::whereIn('post_id', array_keys($postsAimes))
                ->where('type', PostMedia::TYPE_VIDEO)
                ->distinct()
                ->count('post_id');
            $partVideo = $avecVideo / count($postsAimes);
        }

        $suivis = Follow::where('follower_id', $lecteur->id)->pluck('artisan_id')->flip()->all();

        return [
            'suivis' => $suivis,
            'auteurs' => $auteurs,
            'categories' => $categories,
            'partVideo' => $partVideo,
            'aDesGouts' => $suivis !== [] || $auteurs !== [],
        ];
    }
}
