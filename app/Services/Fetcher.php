<?php

namespace App\Services;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;

/**
 * Fetches a public URL and turns it into plain text plus structured hints.
 * It never pretends: if a site blocks us or returns a login wall, the result says so.
 */
class Fetcher
{
    public const SOCIAL_HOSTS = ['instagram.com', 'facebook.com', 'fb.com', 'fb.me', 'linkedin.com', 'twitter.com', 'x.com', 'tiktok.com', 'youtube.com', 'wa.me'];
    public const UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    public static function host(string $url): string
    {
        return strtolower(preg_replace('/^www\./', '', parse_url($url, PHP_URL_HOST) ?: ''));
    }

    public static function classify(string $url): string
    {
        $h = self::host($url);
        $path = strtolower(parse_url($url, PHP_URL_PATH) ?: '');
        if ($h === 'maps.app.goo.gl' || $h === 'g.page' || $h === 'goo.gl' || str_starts_with($h, 'maps.google') || (str_contains($h, 'google.') && str_contains($path, '/maps')) || str_contains($h, 'business.google.com')) {
            return 'gbp';
        }
        foreach (self::SOCIAL_HOSTS as $s) {
            if ($h === $s || str_ends_with($h, '.' . $s)) return 'social';
        }
        return 'website';
    }

    /** Refuse localhost / private ranges so the app cannot be pointed at internal services. */
    public static function isSafe(string $url): bool
    {
        $p = parse_url($url);
        if (!$p || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || empty($p['host'])) return false;
        $ip = gethostbyname($p['host']);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /** @return array{status:string,note:string,text:string,meta:array,final_url:string,links:array} */
    public function fetch(string $url): array
    {
        $out = ['status' => 'error', 'note' => '', 'text' => '', 'meta' => [], 'final_url' => $url, 'links' => []];
        if (!self::isSafe($url)) {
            $out['note'] = 'URL rejected (not a public http/https address).';
            return $out;
        }
        try {
            $r = Http::withUserAgent(self::UA)->withHeaders(['Accept-Language' => 'en-IN,en;q=0.9'])
                ->timeout(20)->withOptions(['allow_redirects' => ['max' => 5, 'track_redirects' => true]])->get($url);
        } catch (\Throwable $e) {
            $out['note'] = 'Could not connect: ' . substr($e->getMessage(), 0, 160);
            return $out;
        }
        $hist = $r->header('X-Guzzle-Redirect-History');
        if ($hist) {
            $parts = array_filter(array_map('trim', explode(',', $hist)));
            if ($parts) $out['final_url'] = end($parts);
        }
        $code = $r->status();
        $social = self::classify($url) === 'social';
        if (in_array($code, [401, 403, 429, 999], true) || ($code >= 400)) {
            $out['status'] = 'blocked';
            $out['note'] = "Site refused automated access (HTTP $code)" . ($social ? ' - social sites usually block scraping.' : '.');
            return $out;
        }
        $ctype = strtolower($r->header('Content-Type'));
        if ($ctype && !str_contains($ctype, 'html') && !str_contains($ctype, 'text')) {
            $out['note'] = "Unsupported content type ($ctype).";
            return $out;
        }
        $html = substr($r->body(), 0, 1500000);
        $parsed = $this->parseHtml($html, $out['final_url']);
        $out = array_merge($out, $parsed);
        $len = mb_strlen($out['text']);
        $wall = preg_match('/(log ?in|sign ?in) to (continue|see|view)|enable javascript|verify you are (a )?human|checking your browser|captcha/i', mb_substr($out['text'], 0, 1500));
        if ($social || $wall || $len < 250) {
            $hasOg = !empty($out['meta']['og']['description'] ?? null) || !empty($out['meta']['jsonld']);
            if ($wall || ($social && !$hasOg) || $len < 80) {
                $out['status'] = 'blocked';
                $out['note'] = $wall ? 'Page is behind a login/bot wall.' : 'Page returned almost no readable content (likely JavaScript-rendered or login-gated).';
            } else {
                $out['status'] = 'limited';
                $out['note'] = 'Only a short public preview was readable.';
            }
            return $out;
        }
        $out['status'] = 'ok';
        return $out;
    }

    public function parseHtml(string $html, string $baseUrl): array
    {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        $xp = new DOMXPath($dom);
        $meta = ['og' => [], 'jsonld' => [], 'tel' => [], 'mailto' => [], 'title' => ''];
        $t = $xp->query('//title')->item(0);
        $meta['title'] = $t ? trim($t->textContent) : '';
        foreach ($xp->query('//meta[@property or @name]') as $m) {
            $k = strtolower($m->getAttribute('property') ?: $m->getAttribute('name'));
            $v = trim($m->getAttribute('content'));
            if ($v === '') continue;
            if (str_starts_with($k, 'og:')) $meta['og'][substr($k, 3)] = $v;
            if ($k === 'description') $meta['og']['meta_description'] = $v;
        }
        foreach ($xp->query('//script[@type="application/ld+json"]') as $s) {
            $j = json_decode(trim($s->textContent), true);
            if (is_array($j)) {
                foreach ($this->flattenLd($j) as $node) $meta['jsonld'][] = $node;
            }
        }
        $links = [];
        foreach ($xp->query('//a[@href]') as $a) {
            $h = trim($a->getAttribute('href'));
            if (stripos($h, 'tel:') === 0) $meta['tel'][] = trim(urldecode(substr($h, 4)));
            elseif (stripos($h, 'mailto:') === 0) $meta['mailto'][] = trim(explode('?', substr($h, 7))[0]);
            elseif ($h !== '' && $h[0] !== '#') {
                $links[] = ['href' => $this->absolute($h, $baseUrl), 'text' => trim(preg_replace('/\s+/', ' ', $a->textContent))];
            }
        }
        $meta['tel'] = array_values(array_unique($meta['tel']));
        $meta['mailto'] = array_values(array_unique($meta['mailto']));
        foreach (['script', 'style', 'noscript', 'svg', 'iframe', 'template'] as $tag) {
            foreach (iterator_to_array($dom->getElementsByTagName($tag)) as $n) $n->parentNode->removeChild($n);
        }
        $body = $dom->getElementsByTagName('body')->item(0);
        $text = $body ? $this->blockText($body) : '';
        return ['text' => $text, 'meta' => $meta, 'links' => $links];
    }

    private function blockText($node): string
    {
        $text = '';
        $walk = function ($n) use (&$walk, &$text) {
            if ($n->nodeType === XML_TEXT_NODE) { $text .= ' ' . $n->nodeValue; return; }
            if ($n->nodeType !== XML_ELEMENT_NODE) return;
            $block = in_array(strtolower($n->nodeName), ['p', 'div', 'li', 'br', 'h1', 'h2', 'h3', 'h4', 'tr', 'section', 'footer', 'header', 'ul', 'table']);
            if ($block) $text .= "\n";
            foreach ($n->childNodes as $c) $walk($c);
            if ($block) $text .= "\n";
        };
        $walk($node);
        $lines = array_map(fn ($l) => trim(preg_replace('/[ \t\x{00a0}]+/u', ' ', $l)), explode("\n", $text));
        return trim(preg_replace("/\n{2,}/", "\n", implode("\n", array_filter($lines, fn ($l) => $l !== ''))));
    }

    private function flattenLd(array $j): array
    {
        $nodes = [];
        if (isset($j['@graph']) && is_array($j['@graph'])) {
            foreach ($j['@graph'] as $g) if (is_array($g)) $nodes = array_merge($nodes, $this->flattenLd($g));
            return $nodes;
        }
        if (array_is_list($j)) {
            foreach ($j as $g) if (is_array($g)) $nodes = array_merge($nodes, $this->flattenLd($g));
            return $nodes;
        }
        $type = $j['@type'] ?? '';
        $type = is_array($type) ? implode(',', $type) : $type;
        if (preg_match('/Organization|LocalBusiness|Restaurant|Store|Cafe|Salon|Dentist|Service|Hotel|Gym|Shop|Business|Clinic|Bakery|Spa/i', $type)) {
            $j['_type'] = $type;
            $nodes[] = $j;
        }
        return $nodes;
    }

    private function absolute(string $href, string $base): string
    {
        if (preg_match('#^https?://#i', $href)) return $href;
        $p = parse_url($base);
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '');
        if (str_starts_with($href, '//')) return ($p['scheme'] ?? 'https') . ':' . $href;
        if (str_starts_with($href, '/')) return $origin . $href;
        if (preg_match('#^[a-z]+:#i', $href)) return $href;
        $dir = rtrim(dirname($p['path'] ?? '/'), '/');
        return $origin . $dir . '/' . $href;
    }
}
