<?php

namespace App\Services;

use App\Events\MessageEnvoye;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ModificationProfil;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Suivi des modifications de profil des chauffeurs.
 *
 * Toute modification (nom, photo, coordonnées, véhicule, permis) est
 * signalée à l'équipe Maboko. Un message automatique part dans la
 * conversation de support du chauffeur pour lui demander pourquoi ; sa
 * réponse y est enregistrée comme justification. Le chauffeur n'est pas
 * bloqué en attendant : l'application lui affiche un rappel.
 */
class SuiviModificationsProfil
{
    /** Libellés lisibles des champs suivis. */
    public const LIBELLES = [
        'nom' => 'Nom',
        'prenom' => 'Prénom',
        'email' => 'Email',
        'ville' => 'Ville',
        'quartier' => 'Quartier',
        'avatar_url' => 'Photo de profil',
        'type_vehicule' => 'Type de véhicule',
        'vehicule_modele' => 'Modèle du véhicule',
        'plaque_immatriculation' => 'Plaque d’immatriculation',
        'permis_conduire' => 'Numéro de permis',
        'permis_categories' => 'Catégories de permis',
        'est_climatise' => 'Climatisation',
        'piece_identite' => 'Pièce d’identité',
    ];

    public function __construct(private ServiceNotification $notifications) {}

    /**
     * Compare les valeurs avant / après et, si un chauffeur a changé quelque
     * chose, ouvre une demande de justification.
     *
     * @param  array<string, mixed>  $avant
     * @param  array<string, mixed>  $apres
     */
    public function signaler(User $utilisateur, array $avant, array $apres): ?ModificationProfil
    {
        if (! $utilisateur->estChauffeur()) {
            return null;
        }

        $changements = [];
        foreach ($apres as $champ => $nouvelle) {
            $ancienne = $avant[$champ] ?? null;
            if ($this->texte($ancienne) === $this->texte($nouvelle)) {
                continue;
            }

            // Renseigner un champ encore vide (première photo, ville ajoutée)
            // complète le profil : ce n'est pas une modification à justifier.
            // Une nouvelle pièce d'identité, elle, l'est toujours.
            if ($this->texte($ancienne) === null && $champ !== 'piece_identite') {
                continue;
            }

            $changements[] = [
                'champ' => $champ,
                'libelle' => self::LIBELLES[$champ] ?? $champ,
                'avant' => $this->texte($ancienne),
                'apres' => $this->texte($nouvelle),
            ];
        }

        if ($changements === []) {
            return null;
        }

        $conversation = $this->conversationSupport($utilisateur);

        $modification = ModificationProfil::create([
            'user_id' => $utilisateur->id,
            'conversation_id' => $conversation->id,
            'changements' => $changements,
            'statut' => ModificationProfil::STATUT_EN_ATTENTE,
        ]);

        $this->demanderJustification($utilisateur, $conversation, $changements);
        $this->prevenirLesAdministrateurs(
            'Profil chauffeur modifié',
            $this->nom($utilisateur).' a modifié : '.collect($changements)->pluck('libelle')->join(', ').'.',
            $modification,
        );

        return $modification;
    }

    /**
     * Le chauffeur a écrit dans sa conversation de support : son message
     * justifie les modifications encore en attente.
     */
    public function enregistrerReponse(Conversation $conversation, User $auteur, Message $message): void
    {
        if ($conversation->type !== Conversation::TYPE_SUPPORT || $auteur->estAdmin()) {
            return;
        }

        $texte = trim((string) $message->contenu);
        if ($texte === '') {
            // Un vocal ou une photo seuls ne remplacent pas une explication
            // écrite, que l'administrateur doit pouvoir relire.
            return;
        }

        $enAttente = ModificationProfil::where('user_id', $auteur->id)
            ->where('statut', ModificationProfil::STATUT_EN_ATTENTE)
            ->get();

        if ($enAttente->isEmpty()) {
            return;
        }

        foreach ($enAttente as $modification) {
            $modification->update([
                'statut' => ModificationProfil::STATUT_JUSTIFIEE,
                'justification' => $texte,
                'justifiee_at' => now(),
            ]);
        }

        $this->prevenirLesAdministrateurs(
            'Justification reçue',
            $this->nom($auteur).' : « '.Str::limit($texte, 120).' »',
            $enAttente->first(),
        );
    }

    /** Ouvre ou récupère la conversation de support de l'utilisateur. */
    public function conversationSupport(User $utilisateur): Conversation
    {
        $conversation = Conversation::where('type', Conversation::TYPE_SUPPORT)
            ->whereHas('participants', fn ($r) => $r->where('users.id', $utilisateur->id))
            ->first();

        if (! $conversation) {
            $conversation = Conversation::create(['type' => Conversation::TYPE_SUPPORT]);

            // Le support est rattaché à l'équipe d'administration ; s'il n'y a
            // pas encore d'administrateur, le fil reste ouvert côté client seul.
            $participants = [$utilisateur->id];
            if ($admin = $this->administrateur()) {
                $participants[] = $admin->id;
            }

            $conversation->participants()->attach($participants);
        }

        return $conversation;
    }

    /**
     * Écrit dans une conversation de support au nom de l'équipe Maboko, en
     * ajoutant l'administrateur aux participants s'il n'y est pas encore.
     */
    public function ecrireCommeAdministrateur(Conversation $conversation, User $admin, string $contenu): Message
    {
        if (! $conversation->participants()->where('users.id', $admin->id)->exists()) {
            $conversation->participants()->attach($admin->id);
        }

        $message = DB::transaction(function () use ($conversation, $admin, $contenu) {
            $message = Message::create([
                'conversation_id' => $conversation->id,
                'expediteur_id' => $admin->id,
                'contenu' => $contenu,
                'type' => 'texte',
            ]);

            $conversation->update(['dernier_message_at' => $message->created_at]);
            $conversation->participants()->updateExistingPivot($admin->id, ['dernier_message_lu_id' => $message->id]);

            return $message;
        });

        $message->load('expediteur:id,nom,prenom,avatar_url');

        try {
            MessageEnvoye::dispatch($message);
        } catch (\Throwable $e) {
            // Le temps réel est un confort : le message est enregistré.
            Log::warning('Diffusion du message de support impossible : '.$e->getMessage());
        }

        return $message;
    }

    public function administrateur(): ?User
    {
        return User::whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN])->orderBy('id')->first();
    }

    /** @param list<array{libelle: string, avant: string|null, apres: string|null}> $changements */
    private function demanderJustification(User $chauffeur, Conversation $conversation, array $changements): void
    {
        $lignes = collect($changements)->map(fn (array $c) => $c['champ'] === 'avatar_url' || $c['champ'] === 'piece_identite'
            ? "• {$c['libelle']} : nouvelle image envoyée"
            : "• {$c['libelle']} : « ".($c['avant'] ?? '—').' » → « '.($c['apres'] ?? '—').' »');

        $contenu = "Bonjour {$this->prenom($chauffeur)},\n\n"
            ."Nous avons remarqué que vous avez modifié votre profil :\n"
            .$lignes->join("\n")
            ."\n\nPourquoi ces modifications ? Merci de vous justifier en répondant à ce message.\n"
            .'— L’équipe Maboko';

        if ($admin = $this->administrateur()) {
            $this->ecrireCommeAdministrateur($conversation, $admin, $contenu);
        }

        try {
            $this->notifications->notifier(
                $chauffeur,
                'Justification demandée',
                'Vous avez modifié votre profil. Répondez au message de l’équipe Maboko pour expliquer pourquoi.',
                type: 'justification_profil',
                donnees: ['conversation_id' => $conversation->id],
                important: true,
            );
        } catch (\Throwable $e) {
            Log::error('Notification de justification impossible : '.$e->getMessage());
        }
    }

    private function prevenirLesAdministrateurs(string $titre, string $corps, ModificationProfil $modification): void
    {
        $admins = User::whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN])->get();

        foreach ($admins as $admin) {
            try {
                $this->notifications->notifier(
                    $admin,
                    $titre,
                    $corps,
                    type: 'modification_profil',
                    donnees: ['modification_id' => $modification->id],
                );
            } catch (\Throwable $e) {
                Log::error('Notification administrateur impossible : '.$e->getMessage());
            }
        }
    }

    private function texte(mixed $valeur): ?string
    {
        if ($valeur === null) {
            return null;
        }
        if (is_bool($valeur)) {
            return $valeur ? 'Oui' : 'Non';
        }
        $texte = trim((string) $valeur);

        return $texte === '' ? null : $texte;
    }

    private function nom(User $utilisateur): string
    {
        return trim(($utilisateur->prenom ?? '').' '.$utilisateur->nom) ?: 'Un chauffeur';
    }

    private function prenom(User $utilisateur): string
    {
        return $utilisateur->prenom ?: $utilisateur->nom;
    }
}
