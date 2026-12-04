<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Question extends Model
{
    protected $guarded = [];
    protected $casts = ['options' => 'array', 'allow_text' => 'boolean', 'blocking' => 'boolean'];

    public function project() { return $this->belongsTo(Project::class); }
}
