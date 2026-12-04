<?php

namespace App\Services;

use App\Models\{Project, Section};

/**
 * Builds the site copy from confirmed facts only. Contact details, hours and prices are
 * never written by the model: the template prints them straight from the facts table.
 * The model only writes wording (headline, about text, service blurbs), and a guard rejects
 * any output that contains a number, email or link that is not in the facts.
 */
class Generator
{
    public function __construct(private Llm $llm) {}

    public function bundle(Project $p): array
    {
        $g = fn ($k) => $p->confirmed($k)->pluck('value')->unique()->values()->all();
        $services = [];
        foreach ($g('service') as $v) {
            [$n, $price] = array_pad(preg_split('/\s+-\s+/', $v, 2), 2, null);
            $services[mb_strtolower($n)] = ['name' => trim($n), 'price' => $price ? trim($price) : null];
        }
        return [
            'name' => $p->business_name, 'city' => $p->city,
            'phones' => $g('phone'), 'emails' => $g('email'), 'addresses' => $g('address'), 'hours' => $g('hours'),
            'descriptions' => $g('description'), 'taglines' => $g('tagline'),
            'services' => array_values($services), 'social' => $g('social'),
            'photos' => $p->sources()->where('type', 'file')->where('meta->photo', true)->pluck('file_path')->all(),
        ];
    }

    public function all(Project $p): array
    {
        $b = $this->bundle($p);
        $report = [];
        foreach (['hero', 'about', 'services'] as $k) {
            $this->store($p, $k, $this->section($p, $b, $k, null, $report));
        }
        $p->update(['status' => $p->status === 'published' ? 'published' : 'generated']);
        return $report;
    }

    public function regenerate(Project $p, string $key, ?string $hint): array
    {
        $report = [];
        $this->store($p, $key, $this->section($p, $this->bundle($p), $key, $hint, $report, true));
        return $report;
    }

    public function store(Project $p, string $key, array $c): void
    {
        $existing = Section::where('project_id', $p->id)->where('key', $key)->first();
        $version = ($existing->version ?? 0) + 1;
        $by = $c['_by'] ?? 'ai';
        unset($c['_by']);
        Section::updateOrCreate(['project_id' => $p->id, 'key' => $key], ['content' => $c, 'version' => $version, 'edited_by' => $by]);
        $p->sections()->getModel()->getConnection()->table('section_versions')->insert([
            'project_id' => $p->id, 'key' => $key, 'content' => json_encode($c), 'version' => $version, 'edited_by' => $by, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function section(Project $p, array $b, string $key, ?string $hint, array &$report, bool $variety = false): array
    {
        $allowed = $this->allowedText($b);
        if ($this->llm->available()) {
            $c = $this->viaLlm($b, $key, $hint, $variety);
            if ($c !== null) {
                $bad = $this->violations($c, $allowed);
                if ($bad) {
                    $report[] = "Section '$key': AI wording contained details not in your facts (" . implode(', ', array_slice($bad, 0, 3)) . '); retried.';
                    $c = $this->viaLlm($b, $key, ($hint ? $hint . ' ' : '') . 'Do not mention these: ' . implode(', ', $bad), $variety);
                    $bad = $c ? $this->violations($c, $allowed) : ['retry failed'];
                }
                if (!$bad && $c) { $c['_by'] = 'ai'; return $c; }
                $report[] = "Section '$key': fell back to plain wording built from your facts.";
            } else {
                $report[] = "Section '$key': AI unavailable, used plain wording built from your facts.";
            }
        }
        $c = $this->rules($b, $key);
        $c['_by'] = 'rules';
        return $c;
    }

    private function viaLlm(array $b, string $key, ?string $hint, bool $variety): ?array
    {
        $facts = json_encode(['business' => $b['name'], 'city' => $b['city'], 'descriptions' => $b['descriptions'], 'taglines' => $b['taglines'], 'services' => array_column($b['services'], 'name'), 'has_address' => (bool) $b['addresses']], JSON_UNESCAPED_UNICODE);
        $sys = "You write website copy for a small local business. GOLDEN RULE: use ONLY the facts provided. Never invent services, awards, years, numbers, prices, locations, phone numbers, emails, links, claims, or reviews. If the facts are thin, write less, short and plain. Do not write any digits at all. Return JSON only.";
        $shape = [
            'hero' => '{"headline":"max 9 words","subheadline":"one sentence using only the facts","cta":"Contact us"}',
            'about' => '{"text":"1 short paragraph (max 70 words) built only from descriptions; empty string if there are no descriptions"}',
            'services' => '{"items":[{"name":"EXACT name from the services list","description":"one short sentence, or empty string if the facts say nothing about it"}]}',
        ][$key];
        if ($key === 'services' && !$b['services']) return ['items' => []];
        $p = "FACTS:\n$facts\n\nWrite the '$key' section as JSON shaped like $shape." . ($hint ? "\nOwner instruction: $hint" : '') . ($variety ? "\nUse different wording from before." : '');
        $j = $this->llm->json($sys, $p);
        if (!is_array($j)) return null;
        if ($key === 'services') {
            $names = array_map('mb_strtolower', array_column($b['services'], 'name'));
            $items = [];
            foreach (($j['items'] ?? []) as $it) {
                if (isset($it['name']) && in_array(mb_strtolower($it['name']), $names, true)) {
                    $items[] = ['name' => $it['name'], 'description' => (string) ($it['description'] ?? '')];
                }
            }
            return ['items' => $items];
        }
        return array_intersect_key($j, array_flip($key === 'hero' ? ['headline', 'subheadline', 'cta'] : ['text']));
    }

    private function rules(array $b, string $key): array
    {
        return match ($key) {
            'hero' => ['headline' => $b['name'], 'subheadline' => $b['taglines'][0] ?? ($b['descriptions'][0] ?? ($b['name'] . ' in ' . $b['city'])), 'cta' => 'Contact us'],
            'about' => ['text' => implode("\n\n", array_slice($b['descriptions'], 0, 2))],
            'services' => ['items' => array_map(fn ($s) => ['name' => $s['name'], 'description' => ''], $b['services'])],
        };
    }

    private function allowedText(array $b): string
    {
        return mb_strtolower(json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return string[] things in the copy that no fact supports */
    public function violations(array $c, string $allowed): array
    {
        $bad = [];
        $text = mb_strtolower(json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (preg_match_all('/\d+/', $text, $m)) {
            foreach ($m[0] as $d) if (!str_contains($allowed, $d)) $bad[] = $d;
        }
        if (preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}|https?:\/\/\S+|www\.\S+/', $text, $m)) {
            foreach ($m[0] as $u) if (!str_contains($allowed, rtrim($u, '".,'))) $bad[] = $u;
        }
        return array_values(array_unique($bad));
    }
}
