<?php

namespace App\Http\Controllers;

use App\Models\Chauffeur;
use App\Models\Course;
use App\Models\ModificationProfil;
use App\Models\PositionChauffeur;
use App\Models\RefusCourse;
use App\Models\User;
use App\Models\VerificationIdentite;
use App\Services\MediaService;
use App\Services\SuiviModificationsProfil;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class ChauffeurController extends Controller
{
    public function __construct(
        private MediaService $media,
        private SuiviModificationsProfil $suivi,
    ) {}

    /** Fiche et état du chauffeur connecté. */
    public function moi(Request $request): JsonResponse
    {
        $chauffeur = $this->fiche($request);

        if (! $chauffeur) {
            return response()->json([
                'ficheManquante' => true,
                'message' => 'Complétez votre fiche chauffeur pour recevoir des courses.',
            ], 404);
        }

        return response()->json([
            'ficheManquante' => false,
            'id' => $chauffeur->id,
            'typeVehicule' => $chauffeur->type_vehicule,
            'estClimatise' => (bool) $chauffeur->est_climatise,
            'climatise' => (bool) $chauffeur->est_climatise,
            'vehicule' => $chauffeur->vehicule_modele,
            'plaque' => $chauffeur->plaque_immatriculation,
            'permisConduire' => $chauffeur->permis_conduire,
            'permisCategories' => $chauffeur->permis_categories,
            'enLigne' => (bool) $chauffeur->en_ligne,
            'disponible' => (bool) $chauffeur->disponibilite,
            'statutValidation' => $chauffeur->statut_validation,
            'motifRefus' => $chauffeur->motif_refus,
            'noteMoyenne' => (float) $chauffeur->note_moyenne,
            'nbCoursesTerminees' => $chauffeur->nb_courses_terminees,
            'justificationAttendue' => $this->justificationAttendue($request->user()),
        ]);
    }

    /**
     * Dernière modification de profil pas encore justifiée : l'application
     * affiche un rappel avec un lien vers la conversation de support.
     *
     * @return array{id: int, champs: list<string>, conversationId: int|null, demandeeLe: string|null}|null
     */
    private function justificationAttendue(User $utilisateur): ?array
    {
        $modification = ModificationProfil::where('user_id', $utilisateur->id)
            ->where('statut', ModificationProfil::STATUT_EN_ATTENTE)
            ->latest()
            ->first();

        if (! $modification) {
            return null;
        }

        return [
            'id' => $modification->id,
            'champs' => collect($modification->changements)->pluck('libelle')->values()->all(),
            'conversationId' => $modification->conversation_id,
            'demandeeLe' => $modification->created_at?->toIso8601String(),
        ];
    }

    public function basculerDisponibilite(Request $request): JsonResponse
    {
        $chauffeur = $this->fiche($request);

        if (! $chauffeur) {
            return response()->json(['message' => 'Aucune fiche chauffeur rattachée à ce compte.'], 403);
        }

        $donnees = $request->validate(['en_ligne' => 'required|boolean']);

        if (! $donnees['en_ligne'] && $this->aUneCourseEnCours($chauffeur)) {
            return response()->json([
                'message' => 'Terminez ou annulez votre course avant de passer hors ligne.',
            ], 422);
        }

        $chauffeur->update([
            'en_ligne' => $donnees['en_ligne'],
            'disponibilite' => $donnees['en_ligne'] && ! $this->aUneCourseEnCours($chauffeur),
        ]);

        return response()->json([
            'message' => $donnees['en_ligne'] ? 'Vous êtes en ligne.' : 'Vous êtes hors ligne.',
            'enLigne' => (bool) $chauffeur->fresh()->en_ligne,
        ]);
    }

    public function transmettrePosition(Request $request): JsonResponse
    {
        $chauffeur = $this->fiche($request);

        if (! $chauffeur) {
            return response()->json(['message' => 'Aucune fiche chauffeur rattachée à ce compte.'], 403);
        }

        $donnees = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'cap' => 'sometimes|nullable|integer|between:0,359',
            'vitesse_kmh' => 'sometimes|nullable|numeric|min:0|max:300',
        ]);

        PositionChauffeur::create([
            ...$donnees,
            'chauffeur_id' => $chauffeur->id,
            'releve_at' => now(),
        ]);

        return response()->json(['message' => 'Position enregistrée.'], 201);
    }

    public function revenus(Request $request): JsonResponse
    {
        $chauffeur = $this->fiche($request);

        if (! $chauffeur) {
            return response()->json(['message' => 'Aucune fiche chauffeur rattachée à ce compte.'], 403);
        }

        $terminees = Course::where('chauffeur_id', $chauffeur->id)
            ->where('statut', Course::STATUT_TERMINEE);

        $parJour = (clone $terminees)
            ->where('terminee_at', '>=', now()->subDays(6)->startOfDay())
            ->selectRaw('date(terminee_at) as jour, count(*) as courses, coalesce(sum(tarif_final), 0) as total')
            ->groupBy('jour')
            ->pluck('total', 'jour');

        $nombreParJour = (clone $terminees)
            ->where('terminee_at', '>=', now()->subDays(6)->startOfDay())
            ->selectRaw('date(terminee_at) as jour, count(*) as courses')
            ->groupBy('jour')
            ->pluck('courses', 'jour');

        $semaine = collect(range(6, 0))->map(function (int $recul) use ($parJour, $nombreParJour) {
            $jour = now()->subDays($recul)->toDateString();

            return [
                'jour' => $jour,
                'total' => (float) ($parJour[$jour] ?? 0),
                'courses' => (int) ($nombreParJour[$jour] ?? 0),
            ];
        });

        return response()->json([
            'aujourdhui' => (float) (clone $terminees)->whereDate('terminee_at', now()->toDateString())->sum('tarif_final'),
            'coursesAujourdhui' => (int) (clone $terminees)->whereDate('terminee_at', now()->toDateString())->count(),
            'semaine' => $semaine->values(),
            'totalSemaine' => (float) $semaine->sum('total'),
            'total' => (float) (clone $terminees)->sum('tarif_final'),
            'nbCoursesTerminees' => $chauffeur->nb_courses_terminees,
            'detail' => $this->detailActivite($chauffeur, $terminees),
        ]);
    }

    /**
     * Indicateurs du tableau de bord chauffeur : mois en cours comparé au
     * précédent, acceptation, distance, dernières courses.
     *
     * @param  Builder<Course>  $terminees
     */
    private function detailActivite(Chauffeur $chauffeur, $terminees): array
    {
        $debutMois = now()->startOfMonth();
        $debutMoisPrecedent = now()->subMonthNoOverflow()->startOfMonth();

        $ceMois = (clone $terminees)->where('terminee_at', '>=', $debutMois);
        $moisPrecedent = (clone $terminees)
            ->where('terminee_at', '>=', $debutMoisPrecedent)
            ->where('terminee_at', '<', $debutMois);

        $nbTerminees = (clone $terminees)->count();
        $total = (float) (clone $terminees)->sum('tarif_final');

        // Acceptées : toutes les courses qu'il a prises, quelle qu'en soit
        // l'issue. Refusées : les propositions qu'il a déclinées.
        $acceptees = Course::where('chauffeur_id', $chauffeur->id)
            ->whereNotIn('statut', [Course::STATUT_RECHERCHE, Course::STATUT_NEGOCIATION])
            ->count();
        $refusees = RefusCourse::where('chauffeur_id', $chauffeur->id)->count();
        $decidees = $acceptees + $refusees;

        $annulees = Course::where('chauffeur_id', $chauffeur->id)
            ->where('statut', Course::STATUT_ANNULEE);

        return [
            'revenusMois' => (float) (clone $ceMois)->sum('tarif_final'),
            'revenusMoisPrecedent' => (float) (clone $moisPrecedent)->sum('tarif_final'),
            'coursesMois' => (clone $ceMois)->count(),
            'coursesMoisPrecedent' => (clone $moisPrecedent)->count(),
            'coursesSemaine' => (clone $terminees)->where('terminee_at', '>=', now()->subDays(6)->startOfDay())->count(),
            'prixMoyen' => $nbTerminees > 0 ? round($total / $nbTerminees) : 0,
            'distanceMoisKm' => round((float) (clone $ceMois)->sum('distance_km'), 1),
            'distanceTotaleKm' => round((float) (clone $terminees)->sum('distance_km'), 1),
            'tauxAcceptation' => $decidees > 0 ? (int) round($acceptees * 100 / $decidees) : null,
            'refusees' => $refusees,
            'annuleesParMoi' => (clone $annulees)->where('annulee_par', 'chauffeur')->count(),
            'annuleesParClient' => (clone $annulees)->where('annulee_par', 'client')->count(),
            'noteMoyenne' => (float) $chauffeur->note_moyenne,
            'dernieresCourses' => (clone $terminees)
                ->latest('terminee_at')
                ->limit(5)
                ->get(['id', 'lieu_depart', 'lieu_arrivee', 'tarif_final', 'distance_km', 'terminee_at'])
                ->map(fn (Course $course) => [
                    'id' => $course->id,
                    'depart' => $course->lieu_depart,
                    'arrivee' => $course->lieu_arrivee,
                    'prix' => (float) $course->tarif_final,
                    'distanceKm' => $course->distance_km !== null ? (float) $course->distance_km : null,
                    'termineeLe' => $course->terminee_at?->toIso8601String(),
                ])
                ->values(),
        ];
    }

    public function enregistrerFiche(Request $request): JsonResponse
    {
        $utilisateur = $request->user();

        if (! $utilisateur->estChauffeur()) {
            return response()->json([
                'message' => 'Seul un compte chauffeur peut déposer une fiche véhicule.',
            ], 403);
        }

        $existante = $this->fiche($request);

        $donnees = $request->validate([
            // Seuls ces deux types ont un tarif et reçoivent des courses.
            'type_vehicule' => ['required', 'string', Rule::in([Chauffeur::VEHICULE_MOTO, Chauffeur::VEHICULE_VOITURE])],
            'vehicule_modele' => ['required', 'string', 'max:120'],
            'plaque_immatriculation' => [
                'required', 'string', 'max:20',
                Rule::unique('chauffeurs', 'plaque_immatriculation')->ignore($existante?->id),
            ],
            'permis_conduire' => [
                'required', 'string', 'max:50',
                Rule::unique('chauffeurs', 'permis_conduire')->ignore($existante?->id),
            ],
            'permis_categories' => ['nullable', 'string', 'max:50'],
            'est_climatise' => ['sometimes', 'boolean'],
            'photo_recto' => ['required_with:photo_verso', 'string'],
            'photo_verso' => ['required_with:photo_recto', 'string'],
        ]);

        // Déposées avant la fiche : une photo illisible ne doit pas laisser une
        // fiche enregistrée sans sa pièce d'identité.
        if (isset($donnees['photo_recto'])) {
            try {
                $this->deposerPieceIdentite($utilisateur, $donnees['photo_recto'], $donnees['photo_verso']);
            } catch (RuntimeException $e) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['photo_recto' => [$e->getMessage()]],
                ], 422);
            }
        }

        unset($donnees['photo_recto'], $donnees['photo_verso']);
        $donnees['statut_validation'] = Chauffeur::VALIDATION_EN_ATTENTE;
        $donnees['motif_refus'] = null;
        $donnees['valide_at'] = null;

        if ($existante) {
            $suivis = ['type_vehicule', 'vehicule_modele', 'plaque_immatriculation', 'permis_conduire', 'permis_categories', 'est_climatise'];
            $avant = $existante->only($suivis);

            $donnees['en_ligne'] = false;
            $existante->update($donnees);
            $chauffeur = $existante->fresh();

            $apres = $chauffeur->only($suivis);
            if ($request->filled('photo_recto')) {
                // Une nouvelle pièce d'identité compte comme une modification.
                $avant['piece_identite'] = null;
                $apres['piece_identite'] = 'nouvelle';
            }
            $this->suivi->signaler($utilisateur, $avant, $apres);
        } else {
            $chauffeur = Chauffeur::create($donnees + [
                'utilisateur_id' => $utilisateur->id,
                'disponibilite' => true,
                'en_ligne' => false,
            ]);
        }

        return response()->json([
            'message' => 'Fiche enregistrée. Elle sera examinée par l\'équipe Maboko.',
            'ficheManquante' => false,
            'id' => $chauffeur->id,
            'typeVehicule' => $chauffeur->type_vehicule,
            'estClimatise' => (bool) $chauffeur->est_climatise,
            'climatise' => (bool) $chauffeur->est_climatise,
            'vehicule' => $chauffeur->vehicule_modele,
            'plaque' => $chauffeur->plaque_immatriculation,
            'permisCategories' => $chauffeur->permis_categories,
            'enLigne' => false,
            'disponible' => (bool) $chauffeur->disponibilite,
            'statutValidation' => $chauffeur->statut_validation,
            'motifRefus' => $chauffeur->motif_refus,
            'noteMoyenne' => (float) $chauffeur->note_moyenne,
            'nbCoursesTerminees' => $chauffeur->nb_courses_terminees,
        ], $existante ? 200 : 201);
    }

    /**
     * La pièce rejoint le circuit de vérification d'identité (§4.5) : stockée
     * chiffrée, et montrée à l'administration seule, par lien signé.
     *
     * Une pièce en cours d'examen ou déjà validée reste valable : renvoyer la
     * fiche pour changer de véhicule ne relance pas la vérification d'identité.
     */
    private function deposerPieceIdentite(User $utilisateur, string $recto, string $verso): void
    {
        $dejaDeposee = VerificationIdentite::where('user_id', $utilisateur->id)
            ->whereIn('statut', ['en_attente', 'valide'])
            ->exists();

        if ($dejaDeposee) {
            return;
        }

        VerificationIdentite::create([
            'user_id' => $utilisateur->id,
            'type_piece' => 'cni',
            'statut' => 'en_attente',
            'chemin_recto' => $this->media->enregistrerPiecePrivee($recto, 'identites'),
            'chemin_verso' => $this->media->enregistrerPiecePrivee($verso, 'identites'),
        ]);
    }

    private function fiche(Request $request): ?Chauffeur
    {
        return Chauffeur::where('utilisateur_id', $request->user()->id)->first();
    }

    private function aUneCourseEnCours(Chauffeur $chauffeur): bool
    {
        return Course::where('chauffeur_id', $chauffeur->id)->actives()->exists();
    }
}
