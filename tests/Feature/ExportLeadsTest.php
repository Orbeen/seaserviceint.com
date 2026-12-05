<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\SequenceStep;
use App\Models\User;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\OfficeTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class ExportLeadsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret']);
        $this->app->instance(OfficeTransport::class, new FakeTransport);
        $this->app->instance(GmailTransport::class, new FakeTransport);
        $this->actingAs(User::factory()->create());
        SequenceStep::where('position', 1)->update(['subject' => 'Hi', 'body' => 'One']);
        SequenceStep::where('position', 2)->update(['body' => 'Two']);
        SequenceStep::where('position', 3)->update(['body' => 'Three']);
        Department::create(['name' => 'Operations']);
    }

    private function csv(string $query = ''): array
    {
        $response = $this->get('/leads/export'.$query)->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename=leads-2026-12-01.csv', $response->headers->get('Content-Disposition'));
        $body = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body); // so Excel reads UTF-8

        return array_map('str_getcsv', array_filter(explode("\n", substr($body, 3))));
    }

    public function test_export_lists_leads_with_their_emails_and_replies(): void
    {
        $this->post('/leads', ['leads' => "ops@ocean.test\tOcean Line\tOperations\toffice\tMr. Lee\tMV Star\nbuy@blue.test\t=HYPERLINK(\"x\")\t\toffice"])->assertSessionHasNoErrors();
        app(Sender::class)->run();

        $rows = $this->csv();

        $this->assertSame(['Email', 'Company', 'Contact', 'Vessel', 'Department', 'Send from', 'Status', 'Email 1 sent', 'Email 2 sent', 'Email 3 sent', 'Replied', 'Last reply', 'Added', 'ETA', 'Phone', 'Department as listed'], $rows[0]);
        $ops = collect($rows)->firstWhere(0, 'ops@ocean.test');
        $this->assertSame(['ops@ocean.test', 'Ocean Line', 'Mr. Lee', 'MV Star', 'Operations', 'operations@seaserviceint.com', 'Active', '2026-12-01 10:00', '', '', 'No', '', '2026-12-01 10:00', '', '', ''], $ops);
        // A formula from a pasted list must not run when the file is opened.
        $this->assertSame("'=HYPERLINK(\"x\")", collect($rows)->firstWhere(0, 'buy@blue.test')[1]);
    }

    public function test_export_follows_the_page_filters(): void
    {
        $this->post('/leads', ['leads' => "ops@ocean.test, Ocean, Operations, office\nother@x.test, X, , office"])->assertSessionHasNoErrors();
        $ops = Department::named('operations');

        $emails = array_column(array_slice($this->csv('?department='.$ops->id), 1), 0);
        $this->assertSame(['ops@ocean.test'], $emails);
        $this->assertSame([], array_slice($this->csv('?status=replied'), 1));
    }

    public function test_leads_page_links_to_the_export_with_its_filters(): void
    {
        $this->get('/leads?status=active')->assertSee(route('leads.export', ['status' => 'active']), false);
    }

    public function test_export_only_the_ticked_leads(): void
    {
        $this->post('/leads', ['leads' => "a@x.test, A, , office\nb@x.test, B, , office\nc@x.test, C, , office"])->assertSessionHasNoErrors();
        $ids = Lead::whereIn('email', ['a@x.test', 'c@x.test'])->pluck('id')->all();

        $emails = array_column(array_slice($this->csv('?'.http_build_query(['ids' => $ids])), 1), 0);

        sort($emails);
        $this->assertSame(['a@x.test', 'c@x.test'], $emails);
        $this->get('/leads')->assertSee('name="ids[]"', false)->assertSee('Export selected');
    }

    public function test_ticked_ids_that_are_not_numbers_are_ignored(): void
    {
        $this->post('/leads', ['leads' => 'a@x.test, A, , office'])->assertSessionHasNoErrors();

        $this->assertSame([], array_slice($this->csv('?ids[]=abc&ids[]=99'), 1));
    }

    public function test_guest_cannot_export(): void
    {
        auth()->logout();
        $this->get('/leads/export')->assertRedirect('/login');
    }
}
