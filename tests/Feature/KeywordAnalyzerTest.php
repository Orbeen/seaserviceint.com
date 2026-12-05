<?php

namespace Tests\Feature;

use App\Analyzer\CheckSites;
use App\Leads\CreateLead;
use App\Models\Keyword;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\SequenceStep;
use App\Models\Site;
use App\Models\User;
use App\Sequence\Sender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KeywordAnalyzerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-07 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret', 'mailboxes.agency.password' => null, 'services.site_quality' => ['url' => 'https://checker.test', 'key' => 'k']]);
        Mailbox::where('key', 'gmail')->update(['secret' => null]);
        SequenceStep::where('position', 1)->update(['subject' => 'Hello', 'body' => 'First.']);
        SequenceStep::where('position', '>', 1)->update(['body' => 'More.']);
        $this->actingAs(User::factory()->create());
    }

    public function test_pages_load(): void
    {
        Keyword::create(['keyword' => 'ship chandler', 'status' => 'searching']);
        Site::create(['domain' => 'acme.com', 'status' => 'kept', 'email' => 'info@acme.com']);

        foreach (['/keywords', '/keywords/research', '/analyzer', '/analyzer?status=pending', '/settings/other'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_a_keyword_is_searched_and_its_results_become_pending_sites_once(): void
    {
        $this->post('/keywords', ['keywords' => "Ship  Chandler\nship chandler"]);
        $keyword = Keyword::sole();
        $this->assertSame('ship chandler', $keyword->keyword);

        $this->postJson("/keywords/{$keyword->id}/search")->assertOk()->assertJson(['run_id' => $keyword->id]);
        $this->postJson("/keywords/{$keyword->id}/search")->assertStatus(409);

        $body = ['domains' => [['domain' => 'https://www.Acme.com/x'], ['domain' => 'm.facebook.com'], ['domain' => 'nonsense']]];
        $this->postJson("/keywords/runs/{$keyword->id}/results", $body)->assertOk();
        $this->postJson("/keywords/runs/{$keyword->id}/results", $body)->assertOk();

        $this->assertSame(['acme.com'], Site::pluck('domain')->all());
        $this->assertSame([3, 1], [$keyword->fresh()->results_count, $keyword->fresh()->added_count]);
    }

    public function test_a_site_is_kept_only_with_an_email_and_a_matching_word(): void
    {
        foreach (['good.com', 'other.com', 'silent.com'] as $domain) {
            Site::create(['domain' => $domain]);
        }
        Http::fake(['checker.test/*' => Http::response(['results' => [
            ['Domain' => 'good.com', 'Status' => 'OK', 'Contact Email' => 'noreply@good.com, ops@good.com'],
            ['Domain' => 'other.com', 'Status' => 'OK', 'Contact Email' => 'hi@other.com'],
            ['Domain' => 'silent.com', 'Status' => 'OK', 'Contact Email' => '-'],
        ]])]);
        $check = new CheckSites;
        $check->fetch = fn (string $url) => [200, [], str_contains($url, 'good') ? '<p>We do<b>Shipping</b></p>' : '<p>A relationship blog</p><script>vessel</script>'];

        $this->assertSame(3, $check->run());
        $this->assertEquals(['good.com' => 'kept', 'other.com' => 'rejected', 'silent.com' => 'no_email'], Site::pluck('status', 'domain')->all());
        $this->assertSame('ops@good.com', Site::firstWhere('domain', 'good.com')->email);
    }

    public function test_added_sites_are_sent_after_hand_added_leads_and_never_take_their_share(): void
    {
        $site = Site::create(['domain' => 'acme-shipping.com', 'status' => 'kept', 'email' => 'info@acme-shipping.com']);
        $this->post('/analyzer/bulk', ['action' => 'add', 'ids' => [$site->id]])->assertSessionHasNoErrors();
        $found = Lead::sole();
        $this->assertSame(['search', 'Acme Shipping'], [$found->source, $found->company]);
        $this->assertSame('added', $site->fresh()->status);

        $this->travel(1)->hours();
        app(CreateLead::class)->handle(['email' => 'hand@corp.com', 'send_choice' => 'office']);
        $office = Mailbox::firstWhere('key', 'office');
        $sender = app(Sender::class);
        $this->assertSame('hand@corp.com', $sender->nextDue($office)->lead->email, 'hand-added first, although it is newer');

        // One slot left today and a hand-added email due later: the searched lead waits.
        $office->update(['daily_limit' => 1]);
        Message::whereHas('lead', fn ($q) => $q->where('source', 'manual'))->where('step', 1)->update(['due_at' => now()->addHour()]);
        $this->assertNull($sender->nextDue($office->fresh()));

        $office->update(['daily_limit' => 2]);
        $this->assertSame('info@acme-shipping.com', $sender->nextDue($office->fresh())->lead->email);
    }

    public function test_adding_a_searched_address_by_hand_stops_the_searched_sequence(): void
    {
        $site = Site::create(['domain' => 'acme.com', 'status' => 'kept', 'email' => 'ops@acme.com']);
        $this->post('/analyzer/bulk', ['action' => 'add', 'ids' => [$site->id]]);

        $this->post('/vessels', ['vessel' => 'Akij Wave', 'eta' => '2026-12-20', 'contacts' => [['email' => 'ops@acme.com']]])->assertSessionHasNoErrors();

        $this->assertEquals(['search' => 'stopped', 'manual' => 'active'],
            Lead::orderBy('id')->get()->mapWithKeys(fn ($l) => [$l->source => $l->status->value])->all());
    }
}
