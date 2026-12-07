<?php

namespace Tests\Feature\Auth;

use App\Models\Artisan;
use App\Models\Boutique;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Compte Boutique : un artisan en ajoute une, en plus de ses trois profils
 * artisan. Elle n'apparaît dans le fil qu'une fois validée par l'admin.
 */
class CompteBoutiqueTest extends TestCase
{
    use RefreshDatabase;

    private function artisanPrincipal(): User
    {
        $principal = User::factory()->create(['role' => User::ROLE_ARTISAN]);
        Artisan::creerFicheProvisoire($principal);

        return $principal;
    }

    /** Crée la boutique avec une vraie session et rend le compte Boutique. */
    private function creerBoutique(User $depuis, array $donnees = []): User
    {
        $jeton = $depuis->createToken('test')->plainTextToken;

        $reponse = $this->withToken($jeton)
            ->postJson('/api/v1/comptes/boutique', $donnees + [
                'nom' => 'Quincaillerie du Plateau',
                'categorie' => 'Quincaillerie',
                'quartier' => 'Plateau',
                'telephone' => '+242060000000',
                'horaires' => ['lundi' => ['ouverture' => '08:00', 'fermeture' => '18:00']],
            ])
            ->assertCreated()
            ->assertJsonPath('boutique.statutValidation', Boutique::STATUT_EN_ATTENTE);

        $this->app['auth']->forgetGuards();

        return User::findOrFail($reponse->json('user.id'));
    }

    private function publier(User $auteur, string $texte): void
    {
        Post::create([
            'artisan_id' => $auteur->id,
            'artisan_category' => 'Quincaillerie',
            'image_url' => 'https://exemple.cg/photo.jpg',
            'description' => $texte,
        ]);
    }

    public function test_un_artisan_cree_une_boutique_rattachee_a_son_compte(): void
    {
        $principal = $this->artisanPrincipal();

        $boutique = $this->creerBoutique($principal);

        $this->assertSame(User::ROLE_BOUTIQUE, $boutique->role);
        $this->assertSame($principal->id, $boutique->compte_principal_id);
        $this->assertSame('Quincaillerie du Plateau', $boutique->boutique->nom);
        $this->assertStringStartsWith('MBK-BOU-', $boutique->matricule);
    }

    public function test_la_boutique_s_ajoute_en_plus_des_trois_profils_artisan(): void
    {
        $principal = $this->artisanPrincipal();
        Sanctum::actingAs($principal);
        $this->postJson('/api/v1/comptes', ['nom' => 'Profil 2'])->assertCreated();
        Sanctum::actingAs($principal);
        $this->postJson('/api/v1/comptes', ['nom' => 'Profil 3'])->assertCreated();
        $this->app['auth']->forgetGuards();

        $this->creerBoutique($principal);

        $this->assertSame(4, $principal->famille()->count());

        Sanctum::actingAs($principal);
        $this->getJson('/api/v1/comptes')
            ->assertJsonPath('peutAjouter', false)
            ->assertJsonPath('peutAjouterBoutique', false);

        // Créer une boutique ne prend pas la place d'un profil artisan, et
        // une seconde boutique est refusée.
        $this->postJson('/api/v1/comptes/boutique', ['nom' => 'Deuxième boutique'])
            ->assertUnprocessable();
    }

    public function test_un_client_ne_peut_pas_avoir_de_boutique(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_CLIENT]));

        $this->postJson('/api/v1/comptes/boutique', ['nom' => 'Ma boutique'])->assertForbidden();
        $this->assertDatabaseCount('boutiques', 0);
    }

    public function test_une_boutique_en_attente_ne_publie_pas_et_reste_hors_du_fil(): void
    {
        $boutique = $this->creerBoutique($this->artisanPrincipal());

        Sanctum::actingAs($boutique);
        $this->postJson('/api/v1/posts', ['description' => 'Promo ciment', 'image_url' => 'https://exemple.cg/a.jpg'])
            ->assertForbidden();
        $this->postJson('/api/v1/stories', ['type' => 'texte', 'legende' => 'Arrivage'])
            ->assertForbidden();

        // Même un ancien post reste caché tant que la boutique n'est pas validée.
        $this->publier($boutique, 'Publication en attente');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/posts')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/profils/{$boutique->id}")->assertNotFound();
    }

    public function test_l_admin_valide_la_boutique_qui_apparait_alors_dans_le_fil(): void
    {
        $boutique = $this->creerBoutique($this->artisanPrincipal());
        $this->publier($boutique, 'Arrivage de tôles');

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/v1/admin/boutiques?statut=en_attente')
            ->assertOk()
            ->assertJsonPath('data.0.nom', 'Quincaillerie du Plateau');
        $this->postJson("/api/v1/admin/boutiques/{$boutique->boutique->id}/validation", ['decision' => 'valide'])
            ->assertOk();

        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_CHAUFFEUR]));
        $this->getJson('/api/v1/posts')
            ->assertOk()
            ->assertJsonPath('data.0.auteur.role', User::ROLE_BOUTIQUE)
            ->assertJsonPath('data.0.auteur.boutique.telephone', '+242060000000');
        $this->getJson("/api/v1/profils/{$boutique->id}")
            ->assertOk()
            ->assertJsonPath('data.boutique.quartier', 'Plateau');
    }

    public function test_un_refus_exige_un_motif_et_une_modification_relance_la_validation(): void
    {
        $boutique = $this->creerBoutique($this->artisanPrincipal());
        $fiche = $boutique->boutique;

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->postJson("/api/v1/admin/boutiques/{$fiche->id}/validation", ['decision' => 'rejete'])
            ->assertUnprocessable();
        $this->postJson("/api/v1/admin/boutiques/{$fiche->id}/validation", [
            'decision' => 'rejete',
            'motif' => 'Ajoutez l’adresse de la boutique.',
        ])->assertOk();

        Sanctum::actingAs($boutique);
        $this->patchJson('/api/v1/boutique', ['adresse' => 'Avenue de la Paix', 'livraison' => true])
            ->assertOk()
            ->assertJsonPath('data.adresse', 'Avenue de la Paix')
            ->assertJsonPath('data.livraison', true)
            ->assertJsonPath('data.statutValidation', Boutique::STATUT_EN_ATTENTE)
            ->assertJsonPath('data.motifRefus', null);
    }

    public function test_la_fiche_se_modifie_depuis_le_compte_boutique_seulement(): void
    {
        $principal = $this->artisanPrincipal();
        $boutique = $this->creerBoutique($principal);

        Sanctum::actingAs($boutique);
        $this->patchJson('/api/v1/boutique', ['nom' => 'Quincaillerie Moderne'])
            ->assertOk()
            ->assertJsonPath('data.nom', 'Quincaillerie Moderne');
        $this->assertSame('Quincaillerie Moderne', $boutique->fresh()->nom);

        $this->patchJson('/api/v1/boutique', [
            'horaires' => ['lundi' => ['ouverture' => '18:00', 'fermeture' => '08:00']],
        ])->assertUnprocessable();

        Sanctum::actingAs($principal);
        $this->patchJson('/api/v1/boutique', ['nom' => 'Autre'])->assertNotFound();
    }

    public function test_une_boutique_ne_devient_pas_le_compte_principal(): void
    {
        $principal = $this->artisanPrincipal();
        $boutique = $this->creerBoutique($principal);

        Sanctum::actingAs($principal);
        $this->postJson("/api/v1/comptes/{$boutique->id}/principal")->assertUnprocessable();
    }
}
