<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/** Thin Gemini client. If no key is configured, available() is false and callers use the rules fallback. */
class Llm
{
    public function available(): bool
    {
        return (bool) config('services.gemini.key');
    }

    /** Returns decoded JSON or null on any failure (callers must handle null). */
    public function json(string $system, string $prompt, ?array $schema = null): ?array
    {
        if (!$this->available()) return null;
        $model = config('services.gemini.model', 'gemini-2.5-flash');
        $gen = ['responseMimeType' => 'application/json', 'temperature' => 0.2];
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'generationConfig' => $gen,
        ];
        for ($try = 0; $try < 2; $try++) {
            try {
                $r = Http::withHeaders(['x-goog-api-key' => config('services.gemini.key')])->timeout(90)
                    ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", $body);
            } catch (\Throwable $e) {
                continue;
            }
            if ($r->status() === 429 || $r->serverError()) { sleep(2); continue; }
            if (!$r->ok()) { logger()->warning('gemini error ' . $r->status() . ' ' . substr($r->body(), 0, 200)); return null; }
            $txt = $r->json('candidates.0.content.parts.0.text');
            $j = $txt ? json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $txt)), true) : null;
            if (is_array($j)) return $j;
        }
        return null;
    }
}
