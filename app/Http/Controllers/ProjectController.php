<?php

namespace App\Http\Controllers;

use App\Models\{Fact, Project, Question, Section, Source};
use App\Services\{Fetcher, Generator, Pipeline};
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProjectController extends Controller
{
    public function __construct(private Pipeline $pipeline, private Generator $gen) {}

    public function index()
    {
        return view('projects.index', ['projects' => Project::latest()->get()]);
    }

    public function store(Request $r)
    {
        $data = $r->validate([
            'business_name' => 'required|string|max:150', 'city' => 'required|string|max:100',
            'links' => 'nullable|string|max:4000', 'gbp_url' => 'nullable|url|max:1000',
            'files.*' => 'nullable|file|max:15360|mimes:pdf,txt,md,csv,jpg,jpeg,png,webp,gif',
        ]);
        set_time_limit(240);
        $p = Project::create(['business_name' => trim($data['business_name']), 'city' => trim($data['city']), 'gbp_url' => $data['gbp_url'] ?? null]);
        $links = collect(preg_split('/[\s,]+/', (string) ($data['links'] ?? '')))->filter(fn ($l) => preg_match('#^https?://\S+$#i', $l))->values();
        $p->update(['input_links' => $links->all()]);
        if ($p->gbp_url) $links->push($p->gbp_url);
        foreach ($links->unique() as $u) {
            $p->sources()->create(['type' => Fetcher::classify($u), 'label' => 'Link from owner', 'url' => $u, 'trusted' => true]);
        }
        foreach ((array) $r->file('files') as $f) {
            $path = $f->storeAs('projects/' . $p->id, Str::random(8) . '-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $f->getClientOriginalName()), 'local');
            $p->sources()->create(['type' => 'file', 'label' => $f->getClientOriginalName(), 'file_path' => $path, 'trusted' => true]);
        }
        $this->pipeline->run($p);
        return redirect()->route('projects.show', $p);
    }

    public function show(Project $project)
    {
        $project->load(['sources', 'facts.source', 'questions', 'sections']);
        return view('projects.show', ['p' => $project, 'bundle' => $this->gen->bundle($project), 'llm' => app(\App\Services\Llm::class)->available()]);
    }

    public function answer(Request $r, Project $project, Question $question)
    {
        abort_unless($question->project_id === $project->id, 404);
        set_time_limit(240);
        $choice = $r->filled('choice') ? (int) $r->input('choice') : null;
        $this->pipeline->answer($project, $question, $choice, $r->input('text'));
        return redirect()->route('projects.show', $project)->withFragment('questions');
    }

    public function rerun(Project $project)
    {
        set_time_limit(240);
        $project->sources()->whereIn('status', ['error'])->update(['status' => 'pending']);
        $this->pipeline->run($project);
        return redirect()->route('projects.show', $project);
    }

    public function dropFact(Project $project, Fact $fact)
    {
        abort_unless($fact->project_id === $project->id, 404);
        $fact->update(['status' => 'rejected']);
        return redirect()->route('projects.show', $project)->withFragment('facts');
    }

    public function generate(Project $project)
    {
        set_time_limit(240);
        $report = $this->gen->all($project);
        return redirect()->route('projects.show', $project)->withFragment('site')->with('report', $report);
    }

    public function saveSection(Request $r, Project $project, string $key)
    {
        abort_unless(in_array($key, ['hero', 'about', 'services'], true), 404);
        $old = Section::where('project_id', $project->id)->where('key', $key)->firstOrFail();
        $c = $old->content;
        $allowed = json_encode($this->gen->bundle($project), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($key === 'hero') $c = ['headline' => (string) $r->input('headline'), 'subheadline' => (string) $r->input('subheadline'), 'cta' => (string) $r->input('cta', 'Contact us')];
        if ($key === 'about') $c = ['text' => (string) $r->input('text')];
        if ($key === 'services') {
            $c = ['items' => collect($r->input('items', []))->filter(fn ($i) => trim($i['name'] ?? '') !== '')->map(fn ($i) => ['name' => trim($i['name']), 'description' => (string) ($i['description'] ?? '')])->values()->all()];
        }
        // owner edits are allowed (they are the owner's own words), but warn when they add details no source supports
        $warn = $this->gen->violations($c, mb_strtolower($allowed));
        $c['_by'] = 'user';
        $this->gen->store($project, $key, $c);
        return redirect()->route('projects.show', $project)->withFragment('site')->with('report', $warn ? ["Saved. Note: these details are not in any confirmed source: " . implode(', ', $warn) . ". They are your own words, so check they are correct."] : ['Saved.']);
    }

    public function regenSection(Request $r, Project $project, string $key)
    {
        abort_unless(in_array($key, ['hero', 'about', 'services'], true), 404);
        set_time_limit(120);
        $report = $this->gen->regenerate($project, $key, $r->input('hint'));
        return redirect()->route('projects.show', $project)->withFragment('site')->with('report', $report ?: ["Regenerated '$key'."]);
    }

    public function publish(Project $project)
    {
        abort_unless($project->sections()->exists(), 422, 'Generate the site first.');
        $base = Str::slug($project->business_name . '-' . $project->city) ?: 'site-' . $project->id;
        $slug = $project->slug ?: $base;
        $i = 2;
        while (Project::where('slug', $slug)->where('id', '!=', $project->id)->exists()) $slug = $base . '-' . $i++;
        $project->update(['slug' => $slug, 'status' => 'published', 'published_at' => now()]);
        return redirect()->route('projects.show', $project)->withFragment('site')->with('report', ['Published at ' . url('/s/' . $slug)]);
    }

    public function unpublish(Project $project)
    {
        $project->update(['status' => 'generated']);
        return redirect()->route('projects.show', $project)->withFragment('site');
    }

    public function preview(Project $project)
    {
        return $this->render($project);
    }

    public function publicSite(string $slug)
    {
        $p = Project::where('slug', $slug)->where('status', 'published')->firstOrFail();
        return $this->render($p);
    }

    private function render(Project $p)
    {
        $secs = $p->sections()->get()->keyBy('key')->map(fn ($s) => $s->content);
        return view('public.site', ['p' => $p, 'b' => $this->gen->bundle($p), 's' => $secs]);
    }

    public function photo(Project $project, Source $source)
    {
        abort_unless($source->project_id === $project->id && $source->type === 'file' && ($source->meta['photo'] ?? false), 404);
        return response()->file(\Storage::disk('local')->path($source->file_path));
    }
}
