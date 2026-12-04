<?php

namespace Tests\Feature\Chauffeur;

use App\Models\Chauffeur;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ModificationProfil;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Un chauffeur qui modifie son profil doit se justifier auprès de l'équipe
 * Maboko, par message ; l'administrateur est prévenu et suit le dossier.
 */
class JustificationProfilTest extends TestCase
{
    use RefreshDatabase;

    private Chauffeur $chauffeur;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->chauffeur = Chauffeur::factory()->create([
            'statut_validation' => Chauffeur::VALIDATION_VALIDE,
            'plaque_immatriculation' => 'AB-123-CG',
        ]);
    }

    public function test_modifier_son_nom_declenche_une_demande_de_justification(): void
    {
        $utilisateur = $this->chauffeur->utilisateur;
        $ancienNom = $utilisateur->nom;
        Sanctum::actingAs($utilisateur);

        $this->patchJson('/api/v1/compte', ['nom' => 'Nouveau-Nom'])
            ->assertOk()
            ->assertJsonPath('justificationDemandee', true);

        $modification = ModificationProfil::sole();
        $this->assertSame(ModificationProfil::STATUT_EN_ATTENTE, $modification->statut);
        $this->assertSame('nom', $modification->changements[0]['champ']);
        $this->assertSame($ancienNom, $modification->changements[0]['avant']);
        $this->assertSame('Nouveau-Nom', $modification->changements[0]['apres']);

        // Le message automatique part dans la conversation de support.
        $conversation = Conversation::findOrFail($modification->conversation_id);
        $this->assertSame(Conversation::TYPE_SUPPORT, $conversation->type);
        $message = Message::where('conversation_id', $conversation->id)->sole();
        $this->assertSame($this->admin->id, $message->expediteur_id);
        $this->assertStringContainsString('Pourquoi ces modifications', $message->contenu);

        // L'administrateur est notifié.
        $this->assertDatabaseHas('notifications', [
            'artisan_id' => $this->admin->id,
            'type' => 'modification_profil',
        ]);

        // L'application du chauffeur affiche le rappel.
        $this->getJson('/api/v1/chauffeur')
            ->assertOk()
            ->assertJsonPath('justificationAttendue.champs.0', 'Nom')
            ->assertJsonPath('justificationAttendue.conversationId', $conversation->id);
    }

    public function test_changer_de_plaque_est_signale_avec_avant_et_apres(): void
    {
        Sanctum::actingAs($this->chauffeur->utilisateur);

        $this->postJson('/api/v1/chauffeur', [
            'type_vehicule' => $this->chauffeur->type_vehicule,
            'vehicule_modele' => $this->chauffeur->vehicule_modele,
            'plaque_immatriculation' => 'CD-456-CG',
            'permis_conduire' => $this->chauffeur->permis_conduire,
        ])->assertOk();

        $changement = collect(ModificationProfil::sole()->changements)->firstWhere('champ', 'plaque_immatriculation');
        $this->assertSame('AB-123-CG', $changement['avant']);
        $this->assertSame('CD-456-CG', $changement['apres']);
    }

    public function test_renvoyer_la_meme_fiche_ne_demande_rien(): void
    {
        Sanctum::actingAs($this->chauffeur->utilisateur);

        $this->postJson('/api/v1/chauffeur', [
            'type_vehicule' => $this->chauffeur->type_vehicule,
            'vehicule_modele' => $this->chauffeur->vehicule_modele,
            'plaque_immatriculation' => $this->chauffeur->plaque_immatriculation,
            'permis_conduire' => $this->chauffeur->permis_conduire,
            'permis_categories' => $this->chauffeur->permis_categories,
            'est_climatise' => (bool) $this->chauffeur->est_climatise,
        ])->assertOk();

        $this->assertSame(0, ModificationProfil::count());
    }

    public function test_un_client_qui_modifie_son_profil_n_a_rien_a_justifier(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_CLIENT]));

        $this->patchJson('/api/v1/compte', ['nom' => 'Autre'])
            ->assertOk()
            ->assertJsonPath('justificationDemandee', false);

        $this->assertSame(0, ModificationProfil::count());
    }

    public function test_la_reponse_du_chauffeur_vaut_justification_puis_l_admin_clot(): void
    {
        Sanctum::actingAs($this->chauffeur->utilisateur);
        $this->patchJson('/api/v1/compte', ['nom' => 'Nouveau-Nom'])->assertOk();
        $modification = ModificationProfil::sole();

        $this->postJson("/api/v1/conversations/{$modification->conversation_id}/messages", [
            'contenu' => 'Erreur de saisie à l’inscription, mon vrai nom est sur ma CNI.',
        ])->assertCreated();

        $modification->refresh();
        $this->assertSame(ModificationProfil::STATUT_JUSTIFIEE, $modification->statut);
        $this->assertStringContainsString('Erreur de saisie', $modification->justification);
        $this->getJson('/api/v1/chauffeur')->assertJsonPath('justificationAttendue', null);

        // Côté administration.
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/admin/modifications-profil?statut=a_traiter')
            ->assertOk()
            ->assertJsonPath('data.0.statut', 'justifiee')
            ->assertJsonPath('compteurs.justifiees', 1);

        $this->getJson("/api/v1/admin/modifications-profil/{$modification->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.messages.0.deLEquipe', true)
            ->assertJsonPath('data.messages.1.deLEquipe', false);

        $this->postJson("/api/v1/admin/modifications-profil/{$modification->id}/reponse", [
            'contenu' => 'Merci, c’est noté.',
        ])->assertCreated();

        $this->postJson("/api/v1/admin/modifications-profil/{$modification->id}/cloture", ['note' => 'Conforme à la CNI.'])
            ->assertOk()
            ->assertJsonPath('data.statut', 'traitee');

        $this->assertSame(3, Message::where('conversation_id', $modification->conversation_id)->count());
    }

    public function test_les_justifications_sont_reservees_a_l_administration(): void
    {
        Sanctum::actingAs($this->chauffeur->utilisateur);

        $this->getJson('/api/v1/admin/modifications-profil')->assertForbidden();
    }
}
