<?php

namespace App\Models;

use App\Services\MediaService;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Fiche d'un compte Boutique (quincaillerie, dépôt de bois, peinture…).
 *
 * Une boutique est un compte rattaché au compte principal d'un artisan, en
 * plus de ses profils artisan. Elle n'apparaît dans le fil et ne publie
 * qu'une fois validée par l'équipe Maboko.
 *
 * @property int $id
 * @property int $utilisateur_id
 * @property string $nom
 * @property string|null $categorie
 * @property string|null $description
 * @property string|null $ville
 * @property string|null $quartier
 * @property string|null $adresse
 * @property string|null $telephone
 * @property string|null $whatsapp
 * @property array<string, array{ouverture: string, fermeture: string}|null>|null $horaires
 * @property bool $livraison
 * @property string|null $couverture_url
 * @property string $statut_validation
 * @property Carbon|null $valide_at
 * @property string|null $motif_refus
 * @property-read User $utilisateur
 */
class Boutique extends Model
{
    public const STATUT_EN_ATTENTE = 'en_attente';

    public const STATUT_VALIDE = 'valide';

    public const STATUT_REJETE = 'rejete';

    /** Jours des horaires, dans l'ordre de la semaine (Carbon::dayOfWeekIso - 1). */
    public const JOURS = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];

    public const CATEGORIES = [
        'Quincaillerie', 'Bois & menuiserie', 'Peinture', 'Plomberie',
        'Électricité', 'Maçonnerie', 'Toiture', 'Autre',
    ];

    protected $fillable = [
        'utilisateur_id', 'nom', 'categorie', 'description', 'ville', 'quartier',
        'adresse', 'telephone', 'whatsapp', 'horaires', 'livraison',
        'couverture_url', 'statut_validation', 'valide_at', 'motif_refus',
    ];

    protected function casts(): array
    {
        return [
            'horaires' => 'array',
            'livraison' => 'boolean',
            'valide_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'utilisateur_id');
    }

    public function estValidee(): bool
    {
        return $this->statut_validation === self::STATUT_VALIDE;
    }

    /** Ouverte à l'instant donné, d'après ses horaires (null : horaires non renseignés). */
    public function estOuverte(?Carbon $moment = null): ?bool
    {
        if (empty($this->horaires)) {
            return null;
        }

        $moment ??= now();
        $jour = $this->horaires[self::JOURS[$moment->dayOfWeekIso - 1]] ?? null;

        if (! $jour) {
            return false;
        }

        $heure = $moment->format('H:i');

        return $heure >= $jour['ouverture'] && $heure < $jour['fermeture'];
    }

    protected function couvertureUrl(): Attribute
    {
        return Attribute::get(fn (?string $valeur) => MediaService::absolue($valeur));
    }
}
