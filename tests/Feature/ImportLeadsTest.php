<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Leads\CreateLead;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\SequenceStep;
use App\Models\User;
use App\Sequence\Sender;
use App\Transport\OfficeTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class ImportLeadsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret', 'mailboxes.agency.password' => 'secret']);
        Mailbox::where('key', 'gmail')->update(['secret' => encrypt('refresh-token', false)]);
        SequenceStep::where('position', 1)->update(['subject' => 'Hi', 'body' => 'One']);
        SequenceStep::where('position', 2)->update(['body' => 'Two']);
        SequenceStep::where('position', 3)->update(['body' => 'Three']);
        Department::create(['name' => 'Operations']);
        Department::create(['name' => 'Purchasing']);
    }

    private function paste(string $text)
    {
        return $this->post('/leads', ['leads' => $text]);
    }

    private function keys(): array
    {
        return Lead::orderBy('id')->with('mailbox')->get()->map(fn ($l) => $l->mailbox->key)->all();
    }

    public function test_tab_and_comma_lines_are_added_with_department_and_mailbox(): void
    {
        $this->paste("Email\tCompany\tDepartment\tMailbox\nops@ocean.test\tOcean Line\toperations\tOffice\n Buy@Blue.test , Blue Fleet, , \n")
            ->assertRedirect('/leads')->assertSessionHasNoErrors()
            ->assertSessionHas('status', '2 leads added: 1 Gmail, 1 Office. Emails: General 2.');

        [$ocean, $blue] = Lead::orderBy('id')->get()->all();
        $this->assertSame(['ops@ocean.test', 'Ocean Line', 'Operations', 'office', 'office'],
            [$ocean->email, $ocean->company, $ocean->department->name, $ocean->send_choice, $ocean->mailbox->key]);
        $this->assertSame(['buy@blue.test', 'Blue Fleet', null, 'both', 'gmail'],
            [$blue->email, $blue->company, $blue->department_id, $blue->send_choice, $blue->mailbox->key]);
        $this->assertSame(3, $ocean->messages()->count());
    }

    public function test_auto_lines_take_turns_and_continue_the_rotation(): void
    {
        $this->paste('first@x.test, X')->assertSessionHasNoErrors();
        $this->paste("a@x.test, X, , auto\nb@x.test, X, , AGENCY\nc@x.test, X\nd@x.test, X")->assertSessionHasNoErrors();

        // Turn order is key order (agency, gmail, office): after gmail comes office, then agency, then gmail.
        $this->assertSame(['gmail', 'office', 'agency', 'agency', 'gmail'], $this->keys());
    }

    public function test_any_bad_line_saves_nothing_and_lists_every_problem(): void
    {
        $text = "ok@x.test, X\nbad@x.test, X, Opertions\nnocompany@x.test\nOK@X.test, X\nnot-an-email, X\nz@x.test, X, , fax";

        $this->from('/leads')->paste($text)->assertRedirect('/leads')->assertSessionHasErrors('leads');

        $errors = session('errors')->get('leads');
        $this->assertSame("Line 2: no department called 'Opertions'.", $errors[0]);
        $this->assertStringStartsWith('Line 3: ', $errors[1]);
        $this->assertSame('Line 4: the same email is on line 1.', $errors[2]);
        $this->assertStringStartsWith('Line 5: ', $errors[3]);
        $this->assertSame("Line 6: unknown mailbox 'fax' (use auto, gmail, office or agency).", $errors[4]);
        $this->assertCount(5, $errors);
        $this->assertSame(0, Lead::count());
        $this->assertSame($text, session()->getOldInput('leads'));
    }

    public function test_too_many_columns_is_an_error_but_trailing_empty_cells_are_fine(): void
    {
        $this->paste("a@x.test, Ocean Line, Inc., Operations, office, Mr. Lee, MV Star\n")->assertSessionHasErrors('leads');
        $this->assertStringStartsWith('Line 1: too many columns.', session('errors')->first('leads'));

        $this->paste("a@x.test\tOcean Line\tOperations\toffice\t\t")->assertSessionHasNoErrors();
        $this->assertSame(1, Lead::count());
    }

    public function test_named_mailbox_not_connected_is_an_error(): void
    {
        config(['mailboxes.agency.password' => null]);

        $this->paste('a@x.test, X, , agency')->assertSessionHasErrors(['leads' => 'Line 1: the Agency mailbox is not connected.']);
        $this->assertSame(0, Lead::count());
    }

    public function test_existing_lead_and_own_mailbox_addresses_are_errors(): void
    {
        $this->paste('a@x.test, X')->assertSessionHasNoErrors();

        $this->paste("A@x.test, X\noperations@seaserviceint.com, X")->assertSessionHasErrors('leads');
        $this->assertSame(['Line 1: This email is already a lead.', 'Line 2: This is one of our own mailboxes.'], session('errors')->get('leads'));
        $this->assertSame(1, Lead::count());
    }

    public function test_more_than_1000_lines_is_refused(): void
    {
        $text = implode("\n", array_map(fn ($i) => "l{$i}@x.test, X", range(1, 1001)));

        $this->paste($text)->assertSessionHasErrors(['leads' => 'At most 1000 leads at a time. This paste has 1001.']);
        $this->assertSame(0, Lead::count());
    }

    public function test_empty_paste_is_refused(): void
    {
        $this->paste(" \n\n")->assertSessionHasErrors(['leads' => 'Paste at least one lead.']);
    }

    public function test_templates_must_be_written_first(): void
    {
        SequenceStep::where('position', 3)->update(['body' => '']);

        $this->paste('a@x.test, X')->assertSessionHasErrors(['leads' => 'Write the three emails in Settings first.']);
        $this->assertSame(0, Lead::count());
    }

    public function test_create_lead_still_rejects_a_name_with_a_line_break(): void
    {
        $this->expectException(ValidationException::class);
        app(CreateLead::class)->handle(['email' => 'a@x.test', 'name' => "Rahim\r\nBcc: x@evil.test", 'send_choice' => 'office']);
    }

    public function test_leads_page_filters_by_department(): void
    {
        $this->paste('ops@x.test, Ocean, Operations
buy@x.test, Blue, Purchasing
none@x.test, Grey')->assertSessionHasNoErrors();
        $ops = Department::named('operations');

        $this->get('/leads?department='.$ops->id)->assertOk()->assertSee('ops@x.test')->assertDontSee('aria-label="Export buy@x.test"', false)->assertDontSee('aria-label="Export none@x.test"', false);
        $this->get('/leads?department=none')->assertOk()->assertSee('none@x.test')->assertDontSee('aria-label="Export ops@x.test"', false)->assertDontSee('aria-label="Export buy@x.test"', false);
        $this->get('/leads?department=none&status=replied')->assertOk()->assertDontSee('aria-label="Export none@x.test"', false);
        $this->get('/leads')->assertOk()->assertSee('ops@x.test')->assertSee('buy@x.test')->assertSee('none@x.test');
    }

    public function test_cells_the_spreadsheet_wrapped_in_quotes_are_unquoted(): void
    {
        $this->paste("a@x.test\t\"Ocean \"\"Blue\"\" Line\"\t\"Operations\"\tauto")->assertSessionHasNoErrors();
        $lead = Lead::sole();
        $this->assertSame('Ocean "Blue" Line', $lead->company);
        $this->assertSame('Operations', $lead->department->name);
    }

    public function test_a_long_paste_needs_few_queries_per_line(): void
    {
        $text = implode("\n", array_map(fn ($i) => "l{$i}@x.test\tX\tOperations\tauto", range(1, 50)));
        \DB::enableQueryLog();
        $this->paste($text)->assertSessionHasNoErrors();
        $this->assertSame(50, Lead::count());
        // 4 inserts per lead (lead + 3 emails) plus the rotation lookups; was about 9 per line before.
        $this->assertLessThan(50 * 8, count(\DB::getQueryLog()));
    }

    public function test_contact_and_vessel_columns_are_saved(): void
    {
        $this->paste("a@x.test\tOcean Line\tOperations\toffice\tMr. Lee\tMV Star\nb@x.test, Blue")->assertSessionHasNoErrors();

        [$a, $b] = Lead::orderBy('id')->get()->all();
        $this->assertSame(['Mr. Lee', 'MV Star'], [$a->name, $a->vessel]);
        $this->assertSame([null, null], [$b->name, $b->vessel]);
    }

    public function test_auto_uses_the_departments_own_mailbox(): void
    {
        Department::named('operations')->update(['mailbox_id' => Mailbox::where('key', 'agency')->value('id')]);

        $this->paste("a@x.test, A, Operations\nb@x.test, B, Operations, gmail\nc@x.test, C")->assertSessionHasNoErrors();

        $this->assertSame(['agency', 'gmail', 'gmail'], $this->keys());
        $this->assertSame(['agency', 'gmail', 'both'], Lead::orderBy('id')->pluck('send_choice')->all());
    }

    public function test_departments_mailbox_not_connected_is_an_error(): void
    {
        config(['mailboxes.agency.password' => null]);
        Department::named('operations')->update(['mailbox_id' => Mailbox::where('key', 'agency')->value('id')]);

        $this->paste('a@x.test, A, Operations')->assertSessionHasErrors(['leads' => 'Line 1: the Agency mailbox (set for Operations) is not connected.']);
    }

    public function test_department_mailbox_is_chosen_in_settings(): void
    {
        $ops = Department::named('operations');

        $this->put("/departments/{$ops->id}", ['name' => 'Operations', 'mailbox' => 'agency'])->assertSessionHasNoErrors();
        $this->assertSame('agency', $ops->fresh()->mailbox->key);

        $this->put("/departments/{$ops->id}", ['name' => 'Operations', 'mailbox' => ''])->assertSessionHasNoErrors();
        $this->assertNull($ops->fresh()->mailbox_id);

        $this->put("/departments/{$ops->id}", ['name' => 'Operations', 'mailbox' => 'fax'])->assertSessionHasErrors('mailbox');
    }

    public function test_a_list_can_start_at_a_chosen_time(): void
    {
        $this->post('/leads', ['leads' => 'a@x.test, A, , office', 'start_at' => '2026-12-01T18:30'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', '1 lead added: 1 Office. The first email goes from 1 Dec, 18:30.');

        $due = Lead::sole()->messages()->orderBy('step')->pluck('due_at')->map->format('Y-m-d H:i')->all();
        $this->assertSame(['2026-12-01 18:30', '2026-12-03 18:30', '2026-12-05 18:30'], $due);

        $office = new FakeTransport;
        $this->app->instance(OfficeTransport::class, $office);
        app(Sender::class)->run();
        $this->assertSame([], $office->sent); // 10:00 is before 18:30

        $this->travelTo(Carbon::parse('2026-12-01 18:31', 'Asia/Dhaka'));
        app(Sender::class)->run();
        $this->assertCount(1, $office->sent);
    }

    public function test_start_time_must_be_in_the_future_and_within_60_days(): void
    {
        $this->post('/leads', ['leads' => 'a@x.test, A', 'start_at' => '2026-12-01T09:00'])->assertSessionHasErrors('start_at');
        $this->post('/leads', ['leads' => 'a@x.test, A', 'start_at' => '2027-03-01T09:00'])->assertSessionHasErrors('start_at');
        $this->post('/leads', ['leads' => 'a@x.test, A', 'start_at' => 'tomorrow evening'])->assertSessionHasErrors('start_at');
        $this->assertSame(0, Lead::count());
    }

    public function test_a_bounced_lead_can_be_deleted_with_its_emails(): void
    {
        $this->paste("a@x.test, A, , office\nb@x.test, B, , office")->assertSessionHasNoErrors();
        [$a, $b] = Lead::orderBy('id')->get()->all();
        $a->halt(LeadStatus::Bounced);

        $this->delete(route('leads.destroy', $b))->assertSessionHas('error');
        $this->delete(route('leads.destroy', $a))->assertSessionHas('status', 'a@x.test deleted.');

        $this->assertSame(['b@x.test'], Lead::pluck('email')->all());
        $this->assertSame(0, Message::where('lead_id', $a->id)->count());
    }

    public function test_all_bounced_leads_can_be_deleted_at_once(): void
    {
        $this->paste("a@x.test, A, , office\nb@x.test, B, , office\nc@x.test, C, , office")->assertSessionHasNoErrors();
        Lead::whereIn('email', ['a@x.test', 'c@x.test'])->get()->each->halt(LeadStatus::Bounced);

        $this->get('/leads?status=bounced')->assertSee('Delete all 2 bounced');
        $this->delete(route('leads.destroyBounced'))->assertSessionHas('status', '2 bounced leads deleted.');

        $this->assertSame(['b@x.test'], Lead::pluck('email')->all());
    }

    public function test_the_same_address_can_be_added_again_for_another_vessel(): void
    {
        $this->paste("ops@ocean.test\tOcean\t\toffice\tMr. Lee\tMV Star")->assertSessionHasNoErrors();
        $this->paste("ops@ocean.test\tOcean\t\toffice\tMr. Lee\tMV Moon")->assertSessionHasNoErrors();
        $this->assertSame(['MV Star', 'MV Moon'], Lead::orderBy('id')->pluck('vessel')->all());

        $this->paste("OPS@ocean.test\tOcean\t\toffice\t\tMV Star")->assertSessionHasErrors(['leads' => 'Line 1: This email is already a lead for this vessel.']);
        // Two vessels in one paste are fine; the same vessel twice is not.
        $this->paste("x@y.test\tY\t\toffice\t\tMV A\nx@y.test\tY\t\toffice\t\tMV B")->assertSessionHasNoErrors();
        $this->paste("z@y.test\tY\t\toffice\t\tMV A\nz@y.test\tY\t\toffice\t\tmv a")->assertSessionHasErrors(['leads' => 'Line 2: the same email and vessel are on line 1.']);
        // Without a vessel the address can be added once.
        $this->paste('n@y.test, Y')->assertSessionHasNoErrors();
        $this->paste('n@y.test, Y')->assertSessionHasErrors('leads');
    }

    public function test_an_address_that_unsubscribed_or_bounced_cannot_be_added_again(): void
    {
        $this->paste("ops@ocean.test\tOcean\t\toffice\t\tMV Star\nold@ocean.test\tOcean\t\toffice\t\tMV Star")->assertSessionHasNoErrors();
        Lead::where('email', 'ops@ocean.test')->sole()->halt(LeadStatus::Unsubscribed);
        Lead::where('email', 'old@ocean.test')->sole()->halt(LeadStatus::Bounced);

        $this->paste("ops@ocean.test\tOcean\t\toffice\t\tMV Moon\nold@ocean.test\tOcean\t\toffice\t\tMV Moon")->assertSessionHasErrors('leads');
        $this->assertSame([
            'Line 1: ops@ocean.test asked not to be emailed.',
            'Line 2: emails to old@ocean.test bounce.',
        ], session('errors')->get('leads'));
    }

    public function test_unsubscribing_stops_every_lead_of_that_address(): void
    {
        $this->paste("ops@ocean.test\tOcean\t\toffice\t\tMV Star\nops@ocean.test\tOcean\t\toffice\t\tMV Moon")->assertSessionHasNoErrors();
        [$star, $moon] = Lead::orderBy('id')->get()->all();

        $this->post('/unsubscribe/'.$star->unsubscribe_token)->assertOk();

        $this->assertSame([LeadStatus::Unsubscribed, LeadStatus::Unsubscribed], [$star->fresh()->status, $moon->fresh()->status]);
        $this->assertSame(0, Message::where('status', 'scheduled')->count());
    }

    public function test_a_list_cannot_be_added_twice_at_the_same_moment(): void
    {
        $lock = Cache::lock('add-leads', 120);
        $this->assertTrue($lock->get()); // another submit of the list is still running

        $this->paste('a@x.test, A, , office')->assertSessionHasErrors(['leads' => 'This list is already being added. Wait a moment and look at the list below.']);
        $this->assertSame(0, Lead::count());

        $lock->release();
        $this->paste('a@x.test, A, , office')->assertSessionHasNoErrors();
    }

    public function test_a_bounced_lead_emailed_today_is_kept_so_the_daily_limit_still_counts_it(): void
    {
        $this->paste("a@x.test, A, , office\nb@x.test, B, , office")->assertSessionHasNoErrors();
        [$a, $b] = Lead::orderBy('id')->get()->all();
        $a->messages()->where('step', 1)->update(['status' => 'sent', 'claimed_at' => now(), 'sent_at' => now()]);
        $a->halt(LeadStatus::Bounced);
        $b->halt(LeadStatus::Bounced);

        $this->delete(route('leads.destroy', $a))->assertSessionHas('error', 'a@x.test was emailed today. It can be deleted tomorrow.');
        $this->delete(route('leads.destroyBounced'))->assertSessionHas('status', '1 bounced lead deleted. 1 emailed today can be deleted tomorrow.');

        $this->assertSame(['a@x.test'], Lead::pluck('email')->all());
    }

    public function test_delete_all_bounced_keeps_to_the_department_shown(): void
    {
        $supply = Department::create(['name' => 'Supply']);
        $this->paste("a@x.test, A, Supply, office\nb@x.test, B, , office")->assertSessionHasNoErrors();
        Lead::all()->each->halt(LeadStatus::Bounced);

        $this->get('/leads?status=bounced&department='.$supply->id)->assertSee('Delete all 1 bounced');
        $this->delete(route('leads.destroyBounced'), ['department' => (string) $supply->id])->assertSessionHas('status', '1 bounced lead deleted.');

        $this->assertSame(['b@x.test'], Lead::pluck('email')->all());
    }

    public function test_a_deleted_bounced_address_still_cannot_be_added_again(): void
    {
        $this->paste('a@x.test, A, , office')->assertSessionHasNoErrors();
        Lead::first()->halt(LeadStatus::Bounced);
        $this->delete(route('leads.destroyBounced'));
        $this->assertSame(0, Lead::count());

        $this->paste('A@x.test, A, , office')->assertSessionHasErrors(['leads' => 'Line 1: emails to a@x.test bounce.']);
        $this->assertSame(0, Lead::count());
    }
}
