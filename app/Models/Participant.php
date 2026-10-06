<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Participant extends Model
{
    protected $fillable = ['key', 'nom', 'prenom', 'retry_authorized'];

    protected $casts = ['retry_authorized' => 'boolean'];

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class);
    }
}
