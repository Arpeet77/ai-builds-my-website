<?php

namespace App\Services;

use App\Models\{Fact, Project, Question, Source};
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser as PdfParser;

/**
 * Ingest -> extract -> resolve. Anything the sources disagree on, or that we cannot read,
 * becomes a Question for the owner instead of a guess.
 */
class Pipeline
{
    private const SINGLE = ['phone', 'email', 'address', 'hours'];
    private const PAGE_HINT = '/about|contact|service|menu|price|pricing|product|treatment|class|our-story|location/i';

    public function __construct(private Fetcher $fetcher, private Search $search, private Extractor $extractor) {}

    public function run(Project $p): void
    {
        $log = [];
        $this->seedUserFacts($p);

        // 1. read everything pending
        foreach ($p->sources()->where('status', 'pending')->get() as $s) {
            $this->ingest($s, $log);
        }
        // 2. no owner-supplied/confirmed website or listing yet: search and ask which business is theirs
        $this->identity($p, $log);
        // 3. extract facts from newly read sources
        foreach ($p->sources()->whereIn('status', ['ok', 'limited'])->whereNull('meta->extracted')->get() as $s) {
            foreach ($this->extractor->extract($s) as $f) {
                $this->addFact($p, $s, $f['key'], $f['value'], $f['evidence'], 'extracted');
            }
            $s->meta = array_merge($s->meta ?? [], ['extracted' => true]);
            $s->save();
        }
        // 4. blocked sources -> ask
        foreach ($p->sources()->whereIn('status', ['blocked', 'error'])->get() as $s) {
            $this->askBlocked($p, $s);
        }
        $this->resolve($p);
        $p->update(['status' => $p->status === 'new' ? 'ingested' : $p->status, 'last_log' => implode("\n", $log)]);
    }

    private function seedUserFacts(Project $p): void
    {
        if (!$p->facts()->where('key', 'name')->where('origin', 'user')->exists()) {
            $this->addFact($p, null, 'name', $p->business_name, 'Entered by the owner', 'user');
        }
    }

    public function addFact(Project $p, ?Source $s, string $key, string $value, ?string $evidence, string $origin): ?Fact
    {
        $n = Extractor::norm($key, $value);
        if ($n === '') return null;
        foreach ($p->facts()->where('key', $key)->get() as $e) {
            if (Extractor::norm($key, $e->value) === $n && ($e->source_id === $s?->id)) return null;
        }
        return $p->facts()->create([
            'source_id' => $s?->id, 'key' => $key, 'value' => $value, 'evidence' => $evidence, 'origin' => $origin,
            'status' => $origin === 'user' ? 'confirmed' : 'candidate',
        ]);
    }

    private function ingest(Source $s, array &$log): void
    {
        if ($s->type === 'file') {
            $this->ingestFile($s, $log);
            return;
        }
        if ($s->type === 'user_text') {
            $s->update(['status' => 'ok']);
            return;
        }
        $r = $this->fetcher->fetch($s->url);
        $meta = $r['meta'];
        $s->update([
            'status' => $r['status'], 'status_note' => $r['note'], 'raw_text' => $r['text'], 'meta' => $meta,
            'url' => $s->url,
        ]);
        $log[] = "{$s->type} {$s->url}: {$r['status']} {$r['note']}";
        // Google listing: maps pages are JS-rendered; the place name is in the URL, nothing else is trustworthy.
        if ($s->type === 'gbp') $this->gbpHints($s, $r['final_url']);
        // follow a few useful same-site pages (about/contact/menu) for real websites
        if ($s->type === 'website' && in_array($r['status'], ['ok', 'limited'], true)) {
            $seen = [rtrim($s->url, '/')];
            $n = 0;
            foreach ($r['links'] as $l) {
                if ($n >= 3) break;
                $u = strtok($l['href'], '#');
                if (Fetcher::host($u) !== Fetcher::host($s->url) || in_array(rtrim($u, '/'), $seen, true)) continue;
                if (!preg_match(self::PAGE_HINT, $l['text'] . ' ' . parse_url($u, PHP_URL_PATH))) continue;
                $seen[] = rtrim($u, '/');
                $n++;
                $s->project->sources()->firstOrCreate(['url' => $u], ['type' => 'page', 'label' => 'Page of ' . Fetcher::host($s->url), 'status' => 'pending', 'trusted' => $s->trusted]);
            }
            foreach ($s->project->sources()->where('status', 'pending')->where('type', 'page')->get() as $pg) $this->ingest($pg, $log);
        }
    }

    private function gbpHints(Source $s, string $final): void
    {
        $name = null;
        if (preg_match('#/maps/place/([^/@?]+)#', $final, $m)) $name = trim(str_replace('+', ' ', urldecode($m[1])));
        $meta = $s->meta ?? [];
        $meta['gbp_place_name'] = $name;
        $s->meta = $meta;
        if (in_array($s->status, ['blocked', 'error', 'limited'], true) || mb_strlen((string) $s->raw_text) < 300) {
            $s->status = 'blocked';
            $s->status_note = 'Google listings load their details with JavaScript, so only the place name is readable' . ($name ? " (\"$name\")" : '') . '.';
        }
        $s->save();
    }

    private function ingestFile(Source $s, array &$log): void
    {
        $path = Storage::disk('local')->path($s->file_path);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $text = '';
        try {
            if ($ext === 'pdf') {
                $text = (new PdfParser())->parseFile($path)->getText();
            } elseif (in_array($ext, ['txt', 'md', 'csv', 'text'], true)) {
                $text = file_get_contents($path);
            } elseif (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                $s->update(['status' => 'ok', 'status_note' => 'Photo kept for the gallery (no text read from images).', 'raw_text' => '', 'meta' => ['photo' => true, 'extracted' => true]]);
                return;
            }
        } catch (\Throwable $e) {
            $s->update(['status' => 'error', 'status_note' => 'Could not read file: ' . substr($e->getMessage(), 0, 120)]);
            return;
        }
        $text = trim(preg_replace("/[ \t]+/", ' ', preg_replace("/\r/", '', (string) $text)));
        if (mb_strlen($text) < 20) {
            $s->update(['status' => 'blocked', 'status_note' => 'No readable text in this file (maybe a scanned image).', 'raw_text' => $text]);
            return;
        }
        $s->update(['status' => 'ok', 'raw_text' => $text, 'status_note' => mb_strlen($text) . ' characters read']);
        $log[] = "file {$s->label}: read " . mb_strlen($text) . ' chars';
    }

    private function identity(Project $p, array &$log): void
    {
        if ($p->sources()->where('type', 'search_result')->exists() || $p->sources()->where('type', 'place')->exists()) return; // already searched
        $hasOwnerSource = $p->sources()->where('trusted', true)->whereIn('type', ['website', 'gbp', 'social', 'user_text'])->exists();
        $cands = $this->search->candidates($p->business_name, $p->city, 8);
        $log[] = 'search: ' . count($cands) . ' candidate(s) (' . collect($cands)->countBy('kind')->map(fn ($n, $k) => "$k $n")->implode(', ') . ')';
        foreach ($cands as $c) {
            $p->sources()->create([
                'type' => 'search_result', 'label' => $c['title'], 'url' => $c['url'], 'status' => 'candidate',
                'meta' => ['kind' => $c['kind'], 'snippet' => $c['snippet'], 'place' => $c['data']], 'trusted' => false,
            ]);
        }
        if ($hasOwnerSource) return;
        if (!$cands) {
            $this->question($p, 'identity', null, null, "I could not find \"{$p->business_name}\" in {$p->city} and you gave no website or listing link. Paste its website, Google Maps link or a few lines about the business (address, phone, services).", [], true, true);
            return;
        }
        $opts = [];
        foreach ($p->sources()->where('type', 'search_result')->orderBy('id')->limit(8)->get() as $c) {
            $opts[] = ['label' => $c->label . ' - ' . mb_substr($c->meta['snippet'] ?? '', 0, 120) . ' (' . ($c->meta['kind'] === 'osm' ? 'map listing' : Fetcher::host($c->url)) . ')', 'source_id' => $c->id];
        }
        $n = count($cands);
        $this->question($p, 'identity', null, null, "I found $n possible match" . ($n > 1 ? 'es' : '') . " for \"{$p->business_name}\" in {$p->city}. Several businesses can share a name, so I will not pick one for you. Which is yours?", $opts, true, true);
    }

    private function askBlocked(Project $p, Source $s): void
    {
        if (Question::where('project_id', $p->id)->where('source_id', $s->id)->exists()) return;
        $what = $s->type === 'social' ? 'social page' : ($s->type === 'gbp' ? 'Google listing' : ($s->type === 'file' ? 'file' : 'link'));
        $q = "I could not read your $what " . ($s->url ?: $s->label) . ". " . ($s->status_note ?: '') . " Paste its text (bio, address, phone, hours, prices) and I will use only that, or skip it.";
        $this->question($p, 'blocked', null, $s->id, $q, [['label' => 'Skip this source', 'skip' => true]], true, false);
    }

    public function question(Project $p, string $type, ?string $key, ?int $sourceId, string $prompt, array $options, bool $allowText, bool $blocking): Question
    {
        $q = Question::where('project_id', $p->id)->where('type', $type)->where('key', $key)->where('source_id', $sourceId);
        if ($type === 'conflict') $q->where('status', 'open')->where('prompt', $prompt);
        $existing = $q->first();
        if ($existing) return $existing;
        return Question::create(compact('type', 'key') + ['project_id' => $p->id, 'source_id' => $sourceId, 'prompt' => $prompt, 'options' => $options, 'allow_text' => $allowText, 'blocking' => $blocking]);
    }

    /** Decide which candidate facts are safe to use; turn disagreements into questions. */
    public function resolve(Project $p): void
    {
        $p->load('facts');
        foreach ($p->facts()->where('status', '!=', 'rejected')->get()->groupBy('key') as $key => $facts) {
            if (in_array($key, ['service', 'social', 'description', 'tagline', 'website', 'name'], true)) {
                foreach ($facts as $f) if ($f->status === 'candidate') $f->update(['status' => 'confirmed']);
                continue;
            }
            if (!in_array($key, self::SINGLE, true)) continue;
            $userFacts = $facts->where('origin', 'user');
            if ($userFacts->isNotEmpty()) {
                foreach ($facts->where('origin', '!=', 'user') as $f) $f->update(['status' => 'rejected']);
                continue;
            }
            $groups = $facts->groupBy(fn ($f) => Extractor::norm($key, $f->value));
            if ($groups->count() === 1) {
                foreach ($facts as $f) $f->update(['status' => 'confirmed']);
                continue;
            }
            $opts = [];
            foreach ($groups as $g) {
                $first = $g->first();
                $srcs = $g->map(fn ($f) => $f->source ? ($f->source->url ? Fetcher::host($f->source->url) : $f->source->label) : 'you')->unique()->implode(', ');
                $opts[] = ['label' => $first->value . ' (from ' . $srcs . ')', 'fact_ids' => $g->pluck('id')->all()];
            }
            if (in_array($key, ['phone', 'email'], true)) $opts[] = ['label' => 'Show both', 'all' => true];
            $opts[] = ['label' => 'Leave it off the site', 'none' => true];
            foreach ($facts as $f) if ($f->status !== 'confirmed' || true) $f->update(['status' => 'conflict']);
            $this->question($p, 'conflict', $key, null, "Your sources disagree on the $key. Which is right?", $opts, true, true);
        }
        // addresses outside the stated city: possibly another business with the same name
        foreach ($p->facts()->where('key', 'address')->where('status', 'confirmed')->where('origin', 'extracted')->get() as $f) {
            if (!preg_match('/\b' . preg_quote($p->city, '/') . '\b/i', $f->value) && preg_match('/\d{6}|\b[A-Z][a-z]+,\s*[A-Z]{2}\b/', $f->value)) {
                $f->update(['status' => 'conflict']);
                $this->question($p, 'conflict', 'address', null, "The address \"{$f->value}\" does not mention {$p->city}. It might be another business with the same name. Use it?", [['label' => 'Yes, use it', 'fact_ids' => [$f->id]], ['label' => 'No, leave it off', 'none' => true]], true, true);
            }
        }
        $identityOpen = Question::where('project_id', $p->id)->where('type', 'identity')->where('status', 'open')->exists();
        foreach ($identityOpen ? [] : ['phone' => 'phone number', 'email' => 'email', 'address' => 'address'] as $k => $label) {
            if ($p->facts()->where('key', $k)->whereIn('status', ['confirmed', 'conflict'])->doesntExist()) {
                $this->question($p, 'missing', $k, null, "No $label was found in any source, so the site will not show one. Add it if you want it shown.", [['label' => 'Leave it off', 'skip' => true]], true, false);
            }
        }
    }

    // ---- answers -------------------------------------------------------
    public function answer(Project $p, Question $q, ?int $choice, ?string $text): void
    {
        $text = trim((string) $text);
        $opt = $choice !== null ? ($q->options[$choice] ?? null) : null;
        if (!$opt && $text === '') return;
        $label = $opt['label'] ?? $text;
        switch ($q->type) {
            case 'identity':
                if ($opt && isset($opt['source_id'])) {
                    $this->adopt($p, Source::find($opt['source_id']));
                } elseif ($text !== '') {
                    $this->userInput($p, $text);
                }
                break;
            case 'blocked':
                if ($opt && !empty($opt['skip'])) { $p->sources()->where('id', $q->source_id)->update(['status' => 'skipped']); break; }
                if ($text !== '') $this->userInput($p, $text, $q->source_id);
                break;
            case 'conflict':
                $facts = $p->facts()->where('key', $q->key)->get();
                if ($opt && isset($opt['fact_ids'])) {
                    foreach ($facts as $f) $f->update(['status' => in_array($f->id, $opt['fact_ids']) ? 'confirmed' : 'rejected']);
                } elseif ($opt && !empty($opt['all'])) {
                    foreach ($facts as $f) $f->update(['status' => 'confirmed']);
                } elseif ($opt && !empty($opt['none'])) {
                    foreach ($facts as $f) $f->update(['status' => 'rejected']);
                } elseif ($text !== '') {
                    foreach ($facts as $f) $f->update(['status' => 'rejected']);
                    $this->addFact($p, null, $q->key, $text, 'Entered by the owner', 'user');
                }
                break;
            case 'missing':
                if ($text !== '') $this->addFact($p, null, $q->key, $text, 'Entered by the owner', 'user');
                break;
        }
        $q->update(['status' => 'answered', 'answer' => $label]);
        $this->run($p->fresh());
    }

    private function adopt(Project $p, Source $c): void
    {
        if (($c->meta['kind'] ?? '') === 'osm') {
            $d = $c->meta['place'] ?? [];
            $meta = $c->meta;
            $c->update(['type' => 'place', 'status' => 'ok', 'trusted' => true, 'label' => 'Map listing: ' . ($d['name'] ?? $c->label),
                'raw_text' => collect($d)->map(fn ($v, $k) => ucfirst($k) . ': ' . $v)->implode("\n"), 'status_note' => 'Confirmed by owner']);
            if (!empty($d['website']) && preg_match('#^https?://#i', $d['website'])) {
                $p->sources()->firstOrCreate(['url' => $d['website']], ['type' => Fetcher::classify($d['website']), 'label' => 'Website from map listing', 'status' => 'pending', 'trusted' => true]);
            }
            return;
        }
        $c->update(['status' => 'pending', 'type' => Fetcher::classify($c->url), 'trusted' => true]);
    }

    /** Owner pasted a URL or text. A URL becomes a trusted source; text becomes a source we can quote from. */
    private function userInput(Project $p, string $text, ?int $replaces = null): void
    {
        if (preg_match('#^https?://\S+$#i', $text)) {
            $p->sources()->firstOrCreate(['url' => $text], ['type' => Fetcher::classify($text), 'label' => 'Link from owner', 'status' => 'pending', 'trusted' => true]);
            return;
        }
        $p->sources()->create(['type' => 'user_text', 'label' => 'Text pasted by owner', 'raw_text' => $text, 'status' => 'ok', 'trusted' => true]);
    }
}
