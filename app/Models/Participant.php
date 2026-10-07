<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Participant extends Model
{
    protected $fillable = ['key', 'nom', 'prenom'];

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    public function fullName(): string
    {
        return trim($this->prenom.' '.$this->nom);
    }
}