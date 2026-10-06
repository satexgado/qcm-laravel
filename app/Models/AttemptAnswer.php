<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttemptAnswer extends Model
{
    public $timestamps = false;

    protected $fillable = ['attempt_question_id', 'question_option_id'];
}
