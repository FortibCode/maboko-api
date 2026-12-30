<?php

namespace Tests\Feature\Fil;

use App\Models\Boutique;
use App\Models\Follow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Espace « Boutiques » de l'accueil : seules les boutiques validées et
 * actives y figurent, visibles de tous.
 */
class AnnuaireBoutiquesTest extends TestCase
{
    use RefreshDatabase;

    private function boutique(string $nom, string $statut = Boutique::STATUT_VALIDE, array $fiche = []): User
    {
        $compte = User::factory()->create(['role' => User::ROLE_BOUTIQUE, 'nom' => $nom, 'avatar_url' => 'https://exemple.cg/logo.png']);
        Boutique::create($fiche + [
            'utilisateur_id' => $compte->id,
            'nom' => $nom,
            'categorie' => 'Quincaillerie',
            'statut_validation' => $statut,
            'valide_at' => $statut === Boutique::STATUT_VALIDE ? now() : null,
        ]);

        return $compte;
    }

    public function test_seules_les_boutiques_validees_et_actives_sont_listees(): void
    {
        $validee = $this->boutique('Quincaillerie du Plateau');
        $this->boutique('En attente', Boutique::STATUT_EN_ATTENTE);
        $this->boutique('Refusée', Boutique::STATUT_REJETE);
        $this->boutique('Suspendue')->update(['statut' => 'suspendu']);
        Follow::create(['follower_id' => User::factory()->create()->id, 'artisan_id' => $validee->id]);

        foreach ([User::factory()->create(), User::factory()->chauffeur()->create(), User::factory()->artisan()->create()] as $membre) {
            Sanctum::actingAs($membre);

            $this->getJson('/api/v1/boutiques')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.nom', 'Quincaillerie du Plateau')
                ->assertJsonPath('data.0.utilisateurId', $validee->id)
                ->assertJsonPath('data.0.logoUrl', 'https://exemple.cg/logo.png')
                ->assertJsonPath('data.0.abonnes', 1);
        }
    }

    public function test_recherche_et_filtre_par_categorie(): void
    {
        $this->boutique('Bois Mpila', fiche: ['categorie' => 'Bois & menuiserie', 'quartier' => 'Mpila']);
        $this->boutique('Peintures Bacongo', fiche: ['categorie' => 'Peinture', 'quartier' => 'Bacongo']);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/boutiques?categorie=Peinture')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nom', 'Peintures Bacongo');

        $this->getJson('/api/v1/boutiques?q=mpila')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nom', 'Bois Mpila');

        $this->getJson('/api/v1/boutiques?categorie=Inconnue')->assertStatus(422);
    }

    public function test_l_annuaire_exige_une_connexion(): void
    {
        $this->getJson('/api/v1/boutiques')->assertUnauthorized();
    }
}
