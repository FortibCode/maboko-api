<?php

namespace App\Http\Controllers;

use App\Exceptions\OperationCompteRefusee;
use App\Http\Resources\BoutiqueResource;
use App\Models\Boutique;
use App\Services\MediaService;
use App\Services\MultiComptes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Compte Boutique d'un artisan : création depuis le sélecteur de comptes,
 * puis fiche modifiable à tout moment depuis le compte Boutique.
 */
class BoutiqueController extends Controller
{
    public function __construct(private MultiComptes $comptes, private MediaService $media) {}

    /** Crée la boutique de l'artisan connecté, puis ouvre sa session. */
    public function store(Request $request): JsonResponse
    {
        $donnees = $request->validate($this->regles(creation: true));

        try {
            $compte = $this->comptes->creerBoutique($request->user(), $donnees);
        } catch (OperationCompteRefusee $e) {
            throw $e;
        } catch (RuntimeException $e) {
            // Logo illisible ou trop lourd (MediaService).
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['logo' => [$e->getMessage()]],
            ], 422);
        }

        $session = $this->comptes->ouvrirSession($request->user(), $compte);

        return response()->json([
            'message' => 'Boutique créée. Elle sera visible dans le fil dès que l’équipe Maboko l’aura validée.',
            'token' => $session['token'],
            'user' => $session['user'],
            'boutique' => new BoutiqueResource($compte->boutique),
        ], 201);
    }

    /** Fiche de la boutique connectée. */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => new BoutiqueResource($this->maBoutique($request))]);
    }

    /** Modifie la fiche. Une boutique refusée repart en attente de validation. */
    public function update(Request $request): JsonResponse
    {
        $boutique = $this->maBoutique($request);
        $donnees = $request->validate($this->regles(creation: false));

        if (array_key_exists('couverture', $donnees)) {
            try {
                $donnees['couverture_url'] = $donnees['couverture']
                    ? $this->media->enregistrerImage($donnees['couverture'], 'boutiques')
                    : null;
            } catch (RuntimeException $e) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['couverture' => [$e->getMessage()]],
                ], 422);
            }
            unset($donnees['couverture']);
        }

        if ($boutique->statut_validation === Boutique::STATUT_REJETE) {
            $donnees['statut_validation'] = Boutique::STATUT_EN_ATTENTE;
            $donnees['motif_refus'] = null;
        }

        $boutique->update($donnees);

        // Le nom de la boutique est aussi le nom affiché du compte.
        $boutique->utilisateur->update(array_filter([
            'nom' => $donnees['nom'] ?? null,
            'ville' => $donnees['ville'] ?? null,
            'quartier' => $donnees['quartier'] ?? null,
        ]));

        return response()->json([
            'message' => 'Fiche de la boutique enregistrée.',
            'data' => new BoutiqueResource($boutique->fresh()),
        ]);
    }

    private function maBoutique(Request $request): Boutique
    {
        $boutique = $request->user()->estBoutique()
            ? Boutique::where('utilisateur_id', $request->user()->id)->first()
            : null;

        abort_if(! $boutique, 404, 'Passez sur votre compte Boutique pour gérer sa fiche.');

        return $boutique;
    }

    /** @return array<string, mixed> */
    private function regles(bool $creation): array
    {
        $requis = $creation ? 'required' : 'sometimes';
        $heure = 'date_format:H:i';

        return [
            'nom' => "{$requis}|string|max:120",
            'categorie' => ['sometimes', 'nullable', Rule::in(Boutique::CATEGORIES)],
            'description' => 'sometimes|nullable|string|max:2000',
            'ville' => 'sometimes|nullable|string|max:120',
            'quartier' => 'sometimes|nullable|string|max:120',
            'adresse' => 'sometimes|nullable|string|max:255',
            'telephone' => 'sometimes|nullable|string|max:30',
            'whatsapp' => 'sometimes|nullable|string|max:30',
            'livraison' => 'sometimes|boolean',
            'horaires' => 'sometimes|nullable|array:'.implode(',', Boutique::JOURS),
            'horaires.*' => 'nullable|array:ouverture,fermeture',
            'horaires.*.ouverture' => "required_with:horaires.*|{$heure}",
            'horaires.*.fermeture' => "required_with:horaires.*|{$heure}|after:horaires.*.ouverture",
        ] + ($creation
            ? ['logo' => 'sometimes|nullable|string']
            : ['couverture' => 'sometimes|nullable|string']);
    }
}
