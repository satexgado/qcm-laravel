<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RetryAuthorization extends Model
{
    public $timestamps = false;

    protected $fillable = ['participant_id', 'type'];
}
