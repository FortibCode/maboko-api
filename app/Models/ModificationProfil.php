<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Modification de profil d'un chauffeur, que l'équipe Maboko lui demande de
 * justifier par message.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $conversation_id
 * @property list<array{champ: string, libelle: string, avant: string|null, apres: string|null}> $changements
 * @property string $statut
 * @property string|null $justification
 * @property Carbon|null $justifiee_at
 * @property int|null $traitee_par
 * @property string|null $note_admin
 * @property Carbon|null $traitee_at
 * @property-read User $utilisateur
 * @property-read Conversation|null $conversation
 */
class ModificationProfil extends Model
{
    public const STATUT_EN_ATTENTE = 'en_attente';

    public const STATUT_JUSTIFIEE = 'justifiee';

    public const STATUT_TRAITEE = 'traitee';

    protected $table = 'modifications_profil';

    protected $fillable = [
        'user_id', 'conversation_id', 'changements', 'statut', 'justification',
        'justifiee_at', 'traitee_par', 'note_admin', 'traitee_at',
    ];

    protected function casts(): array
    {
        return [
            'changements' => 'array',
            'justifiee_at' => 'datetime',
            'traitee_at' => 'datetime',
        ];
    }

    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function traiteePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'traitee_par');
    }
}
