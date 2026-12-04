<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Section extends Model
{
    protected $guarded = [];
    protected $casts = ['content' => 'array'];

    public function project() { return $this->belongsTo(Project::class); }
}
