<?php

namespace Tests\Feature;

use App\Models\{Project, Source};
use App\Services\{Extractor, Fetcher, Generator, Pipeline};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteBuilderTest extends TestCase
{
    use RefreshDatabase;

    private function project(): Project
    {
        return Project::create(['business_name' => 'Blue Door Cafe', 'city' => 'Pune']);
    }

    public function test_guard_blocks_invented_numbers_and_emails(): void
    {
        $g = app(Generator::class);
        $allowed = mb_strtolower(json_encode(['phones' => ['020 5550 1234'], 'emails' => ['hi@bluedoor.test']]));
        $this->assertSame([], $g->violations(['text' => 'Call 020 5550 1234 or mail hi@bluedoor.test'], $allowed));
        $bad = $g->violations(['text' => 'Open since 1999. Mail info@other.test'], $allowed);
        $this->assertContains('1999', $bad);
        $this->assertContains('info@other.test', $bad);
    }

    public function test_extractor_drops_facts_without_a_real_quote(): void
    {
        $p = $this->project();
        $s = $p->sources()->create(['type' => 'user_text', 'status' => 'ok', 'raw_text' => "We sell tea.\nCall us: 020 5550 1234"]);
        $x = app(Extractor::class);
        $facts = collect($x->extract($s));
        $this->assertTrue($facts->contains(fn ($f) => $f['key'] === 'phone' && str_contains($f['value'], '5550 1234')));
        // heuristics never produce a phone that is not in the text
        $this->assertFalse($facts->contains(fn ($f) => $f['key'] === 'phone' && str_contains($f['value'], '9999')));
    }

    public function test_conflicting_phones_become_a_question_and_stay_off_the_site_until_answered(): void
    {
        $p = $this->project();
        $a = $p->sources()->create(['type' => 'user_text', 'status' => 'ok', 'raw_text' => 'Call: 020 5550 1234', 'trusted' => true]);
        $b = $p->sources()->create(['type' => 'user_text', 'status' => 'ok', 'raw_text' => 'Phone: 98765 43210', 'trusted' => true]);
        $pl = app(Pipeline::class);
        $pl->run($p);
        $q = $p->questions()->where('type', 'conflict')->where('key', 'phone')->first();
        $this->assertNotNull($q);
        $this->assertSame(0, $p->confirmed('phone')->count());
        $pl->answer($p, $q, 0, null);
        $this->assertSame(1, $p->fresh()->confirmed('phone')->count());
    }

    public function test_private_addresses_are_refused(): void
    {
        $this->assertFalse(Fetcher::isSafe('http://127.0.0.1/admin'));
        $this->assertFalse(Fetcher::isSafe('file:///etc/passwd'));
        $this->assertSame('social', Fetcher::classify('https://www.instagram.com/x/'));
        $this->assertSame('gbp', Fetcher::classify('https://maps.app.goo.gl/abc'));
    }

    public function test_publish_requires_generated_site_and_serves_public_page(): void
    {
        $p = $this->project();
        $this->post("/projects/{$p->id}/publish")->assertStatus(422);
        $p->facts()->create(['key' => 'phone', 'value' => '020 5550 1234', 'status' => 'confirmed', 'origin' => 'user']);
        app(Generator::class)->all($p);
        $this->post("/projects/{$p->id}/publish")->assertRedirect();
        $p->refresh();
        $this->get('/s/' . $p->slug)->assertOk()->assertSee('Blue Door Cafe')->assertSee('020 5550 1234');
    }
}
