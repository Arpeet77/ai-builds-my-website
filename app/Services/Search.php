<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Finds candidate businesses. Never returns facts, only candidates the owner must confirm.
 *  - places: OpenStreetMap Nominatim (free, no key). Returns every place with a matching name,
 *    which is exactly how "several businesses with the same name" shows up.
 *  - web: Bing RSS, filtered to results that actually mention the business name
 *    (search engines often serve junk to automated clients, so unrelated hits are dropped).
 */
class Search
{
    /** @return array<int,array{kind:string,title:string,url:string,snippet:string,data:array}> */
    public function candidates(string $name, string $city, int $limit = 8): array
    {
        return array_slice(array_merge($this->places($name, $city), $this->web($name, $city)), 0, $limit);
    }

    public function places(string $name, string $city): array
    {
        try {
            $r = Http::withUserAgent('AIBuildsMyWebsite/1.0 (internship assignment demo)')->timeout(15)->get('https://nominatim.openstreetmap.org/search', [
                'q' => "$name $city", 'format' => 'jsonv2', 'extratags' => 1, 'addressdetails' => 1, 'limit' => 10,
            ]);
        } catch (\Throwable $e) {
            return [];
        }
        if (!$r->ok()) return [];
        $out = [];
        $want = Extractor::norm('name', $name);
        foreach ($r->json() ?: [] as $pl) {
            $n = $pl['name'] ?? '';
            if ($n === '' || !(str_contains(Extractor::norm('name', $n), $want) || str_contains($want, Extractor::norm('name', $n)))) continue;
            $x = $pl['extratags'] ?? [];
            $a = $pl['address'] ?? [];
            $addr = trim(preg_replace('/,\s*(India|Bharat)$/', '', $pl['display_name'] ?? ''));
            $out[] = [
                'kind' => 'osm', 'title' => $n, 'url' => 'https://www.openstreetmap.org/' . ($pl['osm_type'] ?? 'node') . '/' . ($pl['osm_id'] ?? ''),
                'snippet' => $addr,
                'data' => array_filter([
                    'name' => $n, 'address' => $addr, 'phone' => $x['phone'] ?? ($x['contact:phone'] ?? null),
                    'website' => $x['website'] ?? ($x['contact:website'] ?? null), 'email' => $x['email'] ?? ($x['contact:email'] ?? null),
                    'hours' => $x['opening_hours'] ?? null, 'category' => $pl['type'] ?? null,
                ]),
            ];
        }
        return $out;
    }

    public function web(string $name, string $city): array
    {
        try {
            $r = Http::withUserAgent(Fetcher::UA)->timeout(15)->get('https://www.bing.com/search', ['format' => 'rss', 'q' => "\"$name\" $city", 'mkt' => 'en-IN']);
        } catch (\Throwable $e) {
            return [];
        }
        if (!$r->ok()) return [];
        $xml = @simplexml_load_string($r->body());
        if (!$xml) return [];
        $want = Extractor::norm('name', $name);
        $out = [];
        foreach ($xml->channel->item ?? [] as $it) {
            $title = (string) $it->title;
            $desc = (string) $it->description;
            $url = (string) $it->link;
            if (!str_contains(Extractor::norm('name', $title . ' ' . $desc), $want) || !Fetcher::isSafe($url)) continue;
            $out[] = ['kind' => 'web', 'title' => $title, 'url' => $url, 'snippet' => $desc, 'data' => []];
        }
        return $out;
    }
}
