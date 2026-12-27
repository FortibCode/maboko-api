<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Publication vue par un membre dans son fil « Pour toi ».
 *
 * @property int $user_id
 * @property int $post_id
 */
class PostVue extends Model
{
    public $timestamps = false;

    protected $table = 'post_vues';

    protected $fillable = ['user_id', 'post_id', 'vu_at'];

    protected function casts(): array
    {
        return ['vu_at' => 'datetime'];
    }
}
