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
use Illuminate\Http\UploadedFile;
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
        $run = Keyword::create(['keyword' => 'ship chandler'])->runs()->create(['status' => 'searching', 'started_at' => now()]);
        Keyword::create(['keyword' => 'port agent'])->runs()->create(['status' => 'done', 'searched_at' => now(), 'ingest_report' => ['added' => 1, 'blocked' => 2]]);
        Site::create(['domain' => 'acme.com', 'status' => 'kept', 'email' => 'info@acme.com', 'keyword_run_id' => $run->id]);

        foreach (['/keywords', '/keywords?status=searching&search=ship&date_from=2026-12-01&member=1&per_page=25', '/keywords-kpi', '/keywords/research', '/analyzer', '/analyzer?status=pending&q=acme&date_from=2026-12-01&member=1&per_page=25', "/analyzer?run={$run->id}",
            '/analyzer-kpi', '/analyzer-kpi?view=month&month=2026-12', '/analyzer-kpi?view=total&from=2026-12-01&to=2026-12-31', '/settings/other'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_a_keyword_is_searched_and_its_results_become_pending_sites_once(): void
    {
        $this->post('/keywords', ['keywords' => "Ship  Chandler\nship chandler"]);
        $keyword = Keyword::sole();
        $this->assertSame('ship chandler', $keyword->keyword);

        $run = $keyword->runs()->sole();
        $this->postJson("/keywords/{$keyword->id}/search")->assertOk()->assertJson(['run_id' => $run->id]);
        $this->postJson("/keywords/{$keyword->id}/search")->assertStatus(409);

        $body = ['domains' => [['domain' => 'https://www.Acme.com/x'], ['domain' => 'acme.com'], ['domain' => 'm.facebook.com'], ['domain' => 'nonsense']]];
        $this->postJson("/keywords/runs/{$run->id}/results", $body)->assertOk();
        $this->postJson("/keywords/runs/{$run->id}/results", $body)->assertOk();

        $this->assertSame(['acme.com'], Site::pluck('domain')->all());
        $run->refresh();
        $this->assertSame([4, 1, 'done'], [$run->results_count, $run->added_count, $run->status]);
        $this->assertSame(['added' => 1, 'blocked' => 1, 'lead' => 0, 'known' => 0, 'duplicate' => 1, 'invalid' => 1], $run->ingest_report);
        $this->assertSame($run->id, Site::sole()->keyword_run_id);
    }

    public function test_a_finished_keyword_moves_to_kpi_and_searching_again_is_a_new_row(): void
    {
        $this->post('/keywords', ['keywords' => "ship chandler\nport agent"]);
        $keyword = Keyword::firstWhere('keyword', 'ship chandler');
        $first = $keyword->runs()->sole();
        $this->postJson("/keywords/{$keyword->id}/search");
        $this->postJson("/keywords/runs/{$first->id}/results", ['domains' => [['domain' => 'acme.com']]]);

        $this->get('/keywords')->assertDontSee('ship chandler')->assertSee('port agent');
        $this->get('/keywords-kpi')->assertSee('ship chandler')->assertDontSee('port agent');

        $second = $this->postJson("/keywords/{$keyword->id}/search")->assertOk()->json('run_id');
        $this->assertNotSame($first->id, $second);
        $this->assertSame(['done', 'searching'], $keyword->runs()->orderBy('id')->pluck('status')->all());
        $this->assertSame(1, $first->fresh()->added_count, 'the first search keeps its own numbers');
    }

    public function test_urgent_delete_and_a_late_stop_never_undo_a_finished_search(): void
    {
        $this->post('/keywords', ['keywords' => "ship chandler\nport agent"]);
        [$a, $b] = \App\Models\KeywordRun::orderBy('id')->get()->all();
        $this->postJson('/keywords/urgent', ['ids' => [$b->id], 'urgent' => true])->assertOk();
        $this->assertTrue($b->keyword->fresh()->urgent);
        $this->assertSame([$b->id, $a->id], array_map(fn ($r) => $r->id, $this->get('/keywords')->viewData('runs')->items()));

        // Stop asked, then the results arrive: the grace-period close must not turn it into an error.
        $this->postJson("/keywords/{$a->keyword_id}/search");
        $this->postJson("/keywords/runs/{$a->id}/control", ['action' => 'stop'])->assertOk();
        $this->postJson("/keywords/runs/{$a->id}/results", ['domains' => []]);
        $this->travel(1)->minutes();
        $this->getJson("/keywords/state?ids[]={$a->id}")->assertJsonPath('runs.0.status', 'done');

        // A running search is kept; deleting a keyword's last row deletes the keyword.
        $this->postJson("/keywords/{$b->keyword_id}/search");
        $this->deleteJson('/keywords', ['ids' => [$a->id, $b->id]])->assertOk();
        $this->assertSame(['port agent'], Keyword::pluck('keyword')->all());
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

    public function test_the_checker_keeps_phone_social_pages_and_contact_form_even_without_an_email(): void
    {
        Site::create(['domain' => 'quiet.com']);
        Http::fake(['checker.test/*' => Http::response(['results' => [[
            'Domain' => 'quiet.com', 'Status' => 'OK', 'Contact Email' => '-', 'Phone' => '+880 1711', 'Facebook' => 'https://facebook.com/quiet',
            'LinkedIn' => '-', 'YouTube' => '', 'Contact Form' => 'Yes', 'Contact Form Page' => 'https://quiet.com/contact',
        ]]])]);
        (new CheckSites)->run();

        $site = Site::sole();
        $this->assertSame(['no_email', '+880 1711', 'https://facebook.com/quiet', null, 'https://quiet.com/contact'],
            [$site->status, $site->phone, $site->facebook, $site->linkedin, $site->contact_form]);
    }

    public function test_a_row_is_corrected_and_added_and_bulk_actions_can_take_every_filtered_website(): void
    {
        $site = Site::create(['domain' => 'acme.com', 'status' => 'no_email']);
        $this->patch("/analyzer/{$site->id}", ['email' => 'ops@acme.com', 'company' => 'Acme Lines', 'add' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['ops@acme.com', 'Acme Lines', 'search'], [Lead::sole()->email, Lead::sole()->company, Lead::sole()->source]);
        $this->assertSame('added', $site->fresh()->status);

        foreach (['a-one.com', 'a-two.com', 'other.com'] as $domain) {
            Site::create(['domain' => $domain, 'status' => 'rejected']);
        }
        $this->post('/analyzer/bulk', ['action' => 'block', 'all' => 1, 'status' => 'rejected', 'q' => 'a-', 'reason' => 'Agency'])->assertSessionHasNoErrors();
        $this->assertEquals(['a-one.com' => 'dismissed', 'a-two.com' => 'dismissed', 'other.com' => 'rejected'],
            Site::where('domain', '!=', 'acme.com')->pluck('status', 'domain')->all());
        $this->assertSame('Blocked: Agency', Site::firstWhere('domain', 'a-one.com')->note);
        $this->assertContains('a-two.com', \App\Models\Setting::lines('blocked_domains'));
    }

    public function test_check_by_list_and_update_by_csv(): void
    {
        Site::create(['domain' => 'known.com', 'status' => 'no_email']);
        $this->post('/analyzer/check', ['domains' => "known.com\nnew.com\nfacebook.com\nnot a site"])
            ->assertOk()->assertSeeInOrder(['No email', 'Not in Analyzer', 'Blocked', 'Not a website']);
        $this->assertSame(1, Site::count(), 'checking changes nothing');

        $csv = UploadedFile::fake()->createWithContent('sites.csv', "\xEF\xBB\xBFWebsite,Email,Phone\nhttps://known.com/,Sales@Known.com,123\nnew.com,x@new.com,\nknown.com,not-an-email,\n");
        $this->post('/analyzer/csv', ['file' => $csv])->assertSessionHas('status', '1 website(s) updated, 1 not in Analyzer (or already leads), 1 email(s) not valid.');
        $site = Site::sole();
        $this->assertSame(['kept', 'sales@known.com', '123'], [$site->status, $site->email, $site->phone]);
    }

    public function test_analyzer_kpi_counts_per_person_and_the_batch_size_setting(): void
    {
        $me = auth()->user();
        Site::create(['domain' => 'a.com', 'status' => 'kept', 'user_id' => $me->id, 'checked_at' => now()]);
        Site::create(['domain' => 'b.com', 'status' => 'failed', 'user_id' => $me->id]);
        Site::create(['domain' => 'c.com']);
        $rows = $this->get('/analyzer-kpi')->assertOk()->viewData('rows');
        $mine = $rows->firstWhere('name', $me->name);
        $this->assertSame([2, 1, ['failed' => 1, 'kept' => 1]], [$mine['found'], $mine['checked'], collect($mine['statuses'])->sortKeys()->all()]);
        $this->assertSame(1, $rows->firstWhere('name', 'Pasted or unknown')['found']);

        $this->put('/settings/analyzer', ['relevance_words' => 'ship', 'blocked_domains' => '', 'checker_batch' => 20]);
        $this->assertSame(20, \App\Models\Setting::batchSize());
    }

    public function test_a_snippet_email_is_used_only_when_it_belongs_to_the_site(): void
    {
        Site::create(['domain' => 'acme.com', 'snippet_email' => 'sales@directory.com logo@2x.png']);
        Site::create(['domain' => 'port.co', 'snippet_email' => 'see info@other.com or ops@mail.port.co']);
        Http::fake(['checker.test/*' => function ($request) {
            $this->assertEquals(['port.co' => 'ops@mail.port.co'], (array) $request['known_emails']);

            return Http::response(['results' => [
                ['Domain' => 'acme.com', 'Status' => 'OK', 'Contact Email' => '-'],
                ['Domain' => 'port.co', 'Status' => 'OK', 'Contact Email' => '-'],
            ]]);
        }]);
        $check = new CheckSites;
        $check->fetch = fn () => [200, [], 'shipping'];
        $check->run();

        $this->assertEquals(['acme.com' => 'no_email', 'port.co' => 'kept'], Site::pluck('status', 'domain')->all());
        $this->assertSame('ops@mail.port.co', Site::firstWhere('domain', 'port.co')->email);
    }

    public function test_a_site_found_twice_at_once_is_skipped_not_an_error(): void
    {
        Site::create(['domain' => 'old.com']);
        $report = \App\Analyzer\Ingest::run([['domain' => 'acme.com'], ['domain' => 'www.acme.com'], ['domain' => 'old.com']]);
        $this->assertSame([1, 1, 1], [$report['added'], $report['duplicate'], $report['known']]);
        $this->assertSame(2, Site::count());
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
