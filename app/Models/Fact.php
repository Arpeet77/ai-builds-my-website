<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Fact extends Model
{
    protected $guarded = [];
    protected $casts = [];

    public function project() { return $this->belongsTo(Project::class); }
    public function source() { return $this->belongsTo(Source::class); }
}
