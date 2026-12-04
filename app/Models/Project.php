<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    protected $guarded = [];
    protected $attributes = ['status' => 'new', 'theme' => 'teal'];
    protected $casts = ['input_links' => 'array', 'published_at' => 'datetime'];

    public function sources() { return $this->hasMany(Source::class); }
    public function facts() { return $this->hasMany(Fact::class); }
    public function questions() { return $this->hasMany(Question::class); }
    public function sections() { return $this->hasMany(Section::class); }

    public function confirmed(string $key)
    {
        return $this->facts()->where('key', $key)->where('status', 'confirmed')->orderBy('id')->get();
    }
}
