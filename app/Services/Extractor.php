<?php

namespace App\Services;

use App\Models\Source;

/**
 * Turns a source's text into candidate facts. Every fact carries an exact quote (evidence)
 * from the source. Facts whose quote is not really in the source are dropped, so a model
 * cannot slip in details that the source never said.
 */
class Extractor
{
    public const KEYS = ['name', 'phone', 'email', 'address', 'hours', 'description', 'tagline', 'service', 'social', 'website'];

    public function __construct(private Llm $llm) {}

    /** @return array<int,array{key:string,value:string,evidence:string}> */
    public function extract(Source $s): array
    {
        $text = (string) $s->raw_text;
        $facts = $this->structured($s, $text);
        if ($this->llm->available() && mb_strlen($text) > 120) {
            $facts = array_merge($facts, $this->viaLlm($s, $text));
        }
        // verify + dedupe
        $out = [];
        $seen = [];
        foreach ($facts as $f) {
            $f['value'] = trim(preg_replace('/\s+/', ' ', $f['value']));
            if ($f['value'] === '' || !in_array($f['key'], self::KEYS, true)) continue;
            if (!$this->verified($f, $text, $s)) continue;
            $id = $f['key'] . '|' . self::norm($f['key'], $f['value']);
            if (isset($seen[$id])) continue;
            $seen[$id] = true;
            $out[] = $f;
        }
        return $out;
    }

    public static function norm(string $key, string $v): string
    {
        if ($key === 'phone') {
            $d = preg_replace('/\D+/', '', $v);
            return strlen($d) > 10 ? substr($d, -10) : $d;
        }
        if ($key === 'email') return strtolower(trim($v));
        return preg_replace('/[^a-z0-9₹]+/u', '', mb_strtolower($v));
    }

    private function squash(string $t): string
    {
        return mb_strtolower(preg_replace('/[\s\x{00a0}]+/u', ' ', $t));
    }

    private function sane(array $f): bool
    {
        $v = $f['value'];
        $digits = strlen(preg_replace('/\D/', '', $v));
        return match ($f['key']) {
            'phone' => $digits >= 8 && $digits <= 13,
            'email' => (bool) filter_var($v, FILTER_VALIDATE_EMAIL),
            'address' => mb_strlen($v) >= 14 && preg_match('/[a-z]/i', $v) && (preg_match('/\d/', $v) || substr_count($v, ',') >= 1) && !preg_match('/\*|nickname|enter your|select|required/i', $v),
            'service' => mb_strlen($v) <= 90 && !preg_match('/orders? above|off\b|discount|delivery|minimum|offer|free shipping|miscellaneous|view all|see all/i', $v),
            'name', 'tagline', 'description' => mb_strlen($v) >= 2 && mb_strlen($v) <= 400,
            'website', 'social' => (bool) preg_match('#^https?://#i', $v),
            default => true,
        };
    }

    private function verified(array $f, string $text, Source $s): bool
    {
        if (!$this->sane($f)) return false;
        if (($f['trusted_struct'] ?? false)) return true; // came from the page's own JSON-LD / tel: / mailto:
        $ev = $this->squash($f['evidence'] ?? '');
        if ($ev === '' || mb_strlen($ev) < 3) return false;
        $hay = $this->squash($text . ' ' . json_encode($s->meta ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (!str_contains($hay, $ev)) return false;
        // every digit run and email in the value must appear in the evidence quote
        preg_match_all('/\d+/', $f['value'], $m);
        $evDigits = preg_replace('/\D+/', '', $ev);
        foreach ($m[0] as $run) {
            if (!str_contains($evDigits, $run) && !str_contains($ev, $run)) return false;
        }
        if ($f['key'] === 'email' && !str_contains($ev, strtolower($f['value']))) return false;
        return true;
    }

    private function structured(Source $s, string $text): array
    {
        $f = [];
        $meta = $s->meta ?? [];
        $add = function ($k, $v, $ev = null, $struct = false) use (&$f) {
            if (is_array($v)) $v = implode(', ', array_filter(array_map('strval', $v)));
            $v = trim((string) $v);
            if ($v !== '') $f[] = ['key' => $k, 'value' => $v, 'evidence' => $ev ?? $v, 'trusted_struct' => $struct];
        };
        foreach (($meta['jsonld'] ?? []) as $n) {
            $add('name', $n['name'] ?? '', null, true);
            $add('description', $n['description'] ?? '', null, true);
            foreach ((array) ($n['telephone'] ?? []) as $t) if (is_string($t)) $add('phone', $t, null, true);
            foreach ((array) ($n['email'] ?? []) as $t) if (is_string($t)) $add('email', preg_replace('/^mailto:/i', '', $t), null, true);
            $a = $n['address'] ?? null;
            if (is_array($a)) {
                $add('address', implode(', ', array_filter([$a['streetAddress'] ?? '', $a['addressLocality'] ?? '', $a['addressRegion'] ?? '', $a['postalCode'] ?? ''])), null, true);
            } elseif (is_string($a)) $add('address', $a, null, true);
            $oh = $n['openingHours'] ?? null;
            if ($oh) $add('hours', is_array($oh) ? implode('; ', $oh) : $oh, null, true);
            foreach ((array) ($n['sameAs'] ?? []) as $u) if (is_string($u) && Fetcher::classify($u) === 'social') $add('social', $u, null, true);
        }
        foreach (($meta['tel'] ?? []) as $t) $add('phone', $t, null, true);
        foreach (($meta['mailto'] ?? []) as $t) if (filter_var($t, FILTER_VALIDATE_EMAIL)) $add('email', $t, null, true);
        $pl = $meta['place'] ?? [];
        if ($s->type === 'place') {
            foreach (['name', 'address', 'phone', 'email', 'hours'] as $k) if (!empty($pl[$k])) $add($k, $pl[$k], null, true);
            if (!empty($pl['website'])) $add('website', $pl['website'], null, true);
        }
        $og = $meta['og'] ?? [];
        if (!empty($og['site_name'])) $add('name', $og['site_name'], null, true);
        if (!empty($og['description'])) $add('description', $og['description'], null, true);
        elseif (!empty($og['meta_description'])) $add('description', $og['meta_description'], null, true);

        foreach (preg_split('/\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || mb_strlen($line) > 220) continue;
            if (preg_match('/(call|phone|tel|mobile|contact|whatsapp|ph\.?)(?:\s+(?:us|now|on|at|number|no\.?))?\W{0,12}(\+?\d[\d\s\-().]{8,16}\d)/i', $line, $m) && strlen(preg_replace('/\D/', '', $m[2])) >= 10) {
                $add('phone', trim($m[2]), $line);
            }
            if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $line, $m)) $add('email', $m[0], $line);
            if (preg_match('/^(address|located at|visit us)\W+(.{10,160})$/i', $line, $m)) $add('address', $m[2], $line);
            if (preg_match('/(open|hours|timings?)/i', $line) && preg_match('/\d{1,2}(:\d\d)?\s?(am|pm)/i', $line)) $add('hours', $line, $line);
            if (preg_match('/^(.{3,60}?)[\s.:\-–—|]+(?:₹|Rs\.?|INR)\s?(\d[\d,]*(?:\.\d+)?)\s*(?:\/-)?(?:\s*(?:per|\/)\s*\w+)?$/iu', $line, $m)) {
                $add('service', trim($m[1], " .:-–—|") . ' - ' . $this->priceFrom($line, $m[2]), $line);
            }
        }
        foreach (($s->type === 'social' || $s->type === 'website' ? [$s->url] : []) as $u) {
            if ($u && $s->type === 'social') $add('social', $u, $u, true);
        }
        return $f;
    }

    private function priceFrom(string $line, string $num): string
    {
        $sym = preg_match('/(₹|Rs\.?|INR)/iu', $line, $m) ? (strtoupper($m[1]) === 'RS.' || strtoupper($m[1]) === 'RS' ? 'Rs ' : ($m[1] === '₹' ? '₹' : 'INR ')) : '';
        return $sym . $num;
    }

    private function viaLlm(Source $s, string $text): array
    {
        $sys = "You extract facts about ONE local business from source text. Rules: use only what the text literally says. Never guess, infer, or fill in. For every fact, give an 'evidence' field that is an EXACT copy of a short span from the text (no paraphrase). If the text does not state it, omit it. Keys: name, phone, email, address, hours, description (one factual sentence the text states about the business), tagline, service (a product or service the business actually sells, format 'Item name - price as written' or just the item name; never navigation labels, promotions, shipping or discount rules), website. For address give a real street/area address only, never form labels. Return JSON: {\"facts\":[{\"key\":\"...\",\"value\":\"...\",\"evidence\":\"...\"}]}";
        $j = $this->llm->json($sys, "SOURCE (" . $s->type . ", " . ($s->url ?: $s->label) . "):\n" . mb_substr($text, 0, 14000));
        $out = [];
        foreach (($j['facts'] ?? []) as $f) {
            if (is_array($f) && isset($f['key'], $f['value'], $f['evidence']) && is_string($f['value'])) {
                $out[] = ['key' => (string) $f['key'], 'value' => $f['value'], 'evidence' => (string) $f['evidence']];
            }
        }
        return $out;
    }
}
