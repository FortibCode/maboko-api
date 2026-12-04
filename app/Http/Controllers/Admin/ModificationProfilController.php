<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\ModificationProfil;
use App\Services\JournalAdministration;
use App\Services\ServiceNotification;
use App\Services\SuiviModificationsProfil;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Modifications de profil des chauffeurs et leurs justifications.
 *
 * L'administrateur voit ce qui a changé (avant / après), lit la réponse du
 * chauffeur dans la conversation de support, peut lui répondre, puis clôt
 * le dossier.
 */
class ModificationProfilController extends Controller
{
    public function __construct(
        private SuiviModificationsProfil $suivi,
        private JournalAdministration $journal,
        private ServiceNotification $notifications,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $statut = $request->string('statut')->value();

        $modifications = ModificationProfil::query()
            ->with('utilisateur:id,nom,prenom,email,telephone,avatar_url,matricule')
            ->when($statut === 'a_traiter', fn ($r) => $r->where('statut', '!=', ModificationProfil::STATUT_TRAITEE))
            ->when(in_array($statut, ['en_attente', 'justifiee', 'traitee'], true), fn ($r) => $r->where('statut', $statut))
            ->latest()
            ->limit(200)
            ->get();

        return response()->json([
            'data' => $modifications->map(fn (ModificationProfil $m) => $this->resume($m))->values(),
            'compteurs' => [
                'enAttente' => ModificationProfil::where('statut', ModificationProfil::STATUT_EN_ATTENTE)->count(),
                'justifiees' => ModificationProfil::where('statut', ModificationProfil::STATUT_JUSTIFIEE)->count(),
            ],
        ]);
    }

    public function show(ModificationProfil $modification): JsonResponse
    {
        $modification->load('utilisateur:id,nom,prenom,email,telephone,avatar_url,matricule', 'traiteePar:id,nom,prenom');

        $messages = $modification->conversation_id
            ? Message::where('conversation_id', $modification->conversation_id)
                ->with('expediteur:id,nom,prenom,role')
                ->latest()
                ->limit(100)
                ->get()
                ->reverse()
                ->values()
                ->map(fn (Message $m) => [
                    'id' => $m->id,
                    'contenu' => $m->contenu,
                    'type' => $m->type,
                    'mediaUrl' => $m->media_url,
                    'deLEquipe' => $m->expediteur?->estAdmin() ?? false,
                    'auteur' => trim(($m->expediteur?->prenom ?? '').' '.($m->expediteur?->nom ?? '')),
                    'envoyeLe' => $m->created_at?->toIso8601String(),
                ])
            : collect();

        return response()->json([
            'data' => $this->resume($modification) + [
                'traiteePar' => $modification->traiteePar
                    ? trim(($modification->traiteePar->prenom ?? '').' '.$modification->traiteePar->nom)
                    : null,
                'messages' => $messages,
            ],
        ]);
    }

    /** L'administrateur répond au chauffeur dans sa conversation de support. */
    public function repondre(Request $request, ModificationProfil $modification): JsonResponse
    {
        $donnees = $request->validate(['contenu' => 'required|string|max:2000']);

        $conversation = $modification->conversation ?? $this->suivi->conversationSupport($modification->utilisateur);
        if (! $modification->conversation_id) {
            $modification->update(['conversation_id' => $conversation->id]);
        }

        $this->suivi->ecrireCommeAdministrateur($conversation, $request->user(), trim($donnees['contenu']));

        try {
            $this->notifications->notifier(
                $modification->utilisateur,
                'Message de l’équipe Maboko',
                Str::limit(trim($donnees['contenu']), 80),
                type: 'message',
                donnees: ['conversation_id' => $conversation->id],
            );
        } catch (\Throwable $e) {
            Log::error('Notification de réponse admin impossible : '.$e->getMessage());
        }

        return response()->json(['message' => 'Réponse envoyée au chauffeur.'], 201);
    }

    /** Clôt le dossier : la justification est jugée suffisante (ou le sujet réglé). */
    public function cloturer(Request $request, ModificationProfil $modification): JsonResponse
    {
        $donnees = $request->validate(['note' => 'sometimes|nullable|string|max:1000']);

        $avant = $modification->statut;
        $modification->update([
            'statut' => ModificationProfil::STATUT_TRAITEE,
            'traitee_par' => $request->user()->id,
            'note_admin' => $donnees['note'] ?? null,
            'traitee_at' => now(),
        ]);

        $this->journal->enregistrer(
            'profil.modification.traitee',
            $modification,
            ['statut' => $avant],
            ['statut' => ModificationProfil::STATUT_TRAITEE, 'note' => $donnees['note'] ?? null],
        );

        return response()->json(['message' => 'Dossier clos.', 'data' => $this->resume($modification->fresh('utilisateur'))]);
    }

    private function resume(ModificationProfil $m): array
    {
        $u = $m->utilisateur;

        return [
            'id' => $m->id,
            'statut' => $m->statut,
            'chauffeur' => [
                'id' => $u?->id,
                'nomComplet' => $u ? trim(($u->prenom ?? '').' '.$u->nom) : 'Compte supprimé',
                'matricule' => $u?->matricule,
                'telephone' => $u?->telephone,
                'email' => $u?->email,
                'avatarUrl' => $u?->avatar_url,
            ],
            'changements' => $m->changements,
            'justification' => $m->justification,
            'justifieeLe' => $m->justifiee_at?->toIso8601String(),
            'noteAdmin' => $m->note_admin,
            'traiteeLe' => $m->traitee_at?->toIso8601String(),
            'creeLe' => $m->created_at?->toIso8601String(),
        ];
    }
}
