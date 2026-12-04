<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $t) {
            $t->id();
            $t->string('business_name');
            $t->string('city');
            $t->json('input_links')->nullable();      // raw links the owner gave
            $t->string('gbp_url', 1000)->nullable();  // Google Business listing
            $t->string('status')->default('new');     // new | ingested | generated | published
            $t->string('slug')->nullable()->unique();
            $t->string('theme')->default('teal');
            $t->timestamp('published_at')->nullable();
            $t->text('last_log')->nullable();
            $t->timestamps();
        });

        Schema::create('sources', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->string('type');                        // website | page | gbp | social | file | search_result | user_text
            $t->string('label')->nullable();
            $t->string('url', 1000)->nullable();
            $t->string('file_path')->nullable();
            $t->string('status')->default('pending'); // pending | ok | limited | blocked | error | candidate | skipped
            $t->string('status_note', 500)->nullable();
            $t->longText('raw_text')->nullable();
            $t->json('meta')->nullable();             // json-ld, og tags, snippet
            $t->boolean('trusted')->default(false);   // supplied by the owner or confirmed by them
            $t->timestamps();
        });

        Schema::create('facts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('source_id')->nullable()->constrained()->nullOnDelete();
            $t->string('key');                         // name phone email address hours description tagline service social website
            $t->text('value');
            $t->text('evidence')->nullable();          // exact quote from the source
            $t->string('status')->default('candidate'); // candidate | confirmed | conflict | rejected
            $t->string('origin')->default('extracted'); // extracted | user
            $t->timestamps();
            $t->index(['project_id', 'key']);
        });

        Schema::create('questions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->string('type');                        // identity | conflict | blocked | missing
            $t->string('key')->nullable();
            $t->foreignId('source_id')->nullable();
            $t->text('prompt');
            $t->json('options')->nullable();
            $t->boolean('allow_text')->default(true);
            $t->boolean('blocking')->default(true);
            $t->string('status')->default('open');     // open | answered
            $t->text('answer')->nullable();
            $t->timestamps();
        });

        Schema::create('sections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->string('key');                         // hero | about | services
            $t->json('content');
            $t->unsignedInteger('version')->default(1);
            $t->string('edited_by')->default('ai');    // ai | rules | user
            $t->timestamps();
            $t->unique(['project_id', 'key']);
        });

        Schema::create('section_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->string('key');
            $t->json('content');
            $t->unsignedInteger('version');
            $t->string('edited_by');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['section_versions', 'sections', 'questions', 'facts', 'sources', 'projects'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
