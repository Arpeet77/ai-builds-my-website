<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Source extends Model
{
    protected $guarded = [];
    protected $casts = ['meta' => 'array', 'trusted' => 'boolean'];

    public function project() { return $this->belongsTo(Project::class); }
}
