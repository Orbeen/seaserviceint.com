<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Department;
use App\Models\Lead;
use App\Models\SequenceStep;
use App\Models\User;
use App\Models\VesselCall;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\OfficeTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class VesselLeadsPageTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'ETA,Vessel,Company,Phone:,Country,Department All,Department,Contact,Email,Lisitng Date,Lisitng Note,Pramary Department';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret']);
        SequenceStep::where('position', 1)->update(['subject' => 'Hello', 'body' => 'One']);
        SequenceStep::where('position', '>', 1)->update(['body' => 'More']);
        $this->app->instance(OfficeTransport::class, new FakeTransport);
        $this->app->instance(GmailTransport::class, new FakeTransport);
        Department::create(['name' => 'Operations Department']);
        $this->actingAs(User::factory()->create());
    }

    private function sheet(): string
    {
        return implode("\n", [
            "\xEF\xBB\xBF".self::HEADER,
            '2026-12-07 14:00,AKIJ WAVE,Akij Shipping,+880 1,Bangladesh,Port Ops:,operations department,,"Ops@Akij.test, ops2@akij.test",1-Dec-26,Website,Port Ops:',
            '2026-12-07 14:00,Akij  Wave,Akij Shipping,,Bangladesh,,Dept not found,Mr Karim,info@akij.test,1-Dec-26,Website,',
            '2026-12-07 14:00,AKIJ WAVE,Akij Shipping,,Bangladesh,,"Marine, Safety & Compliance Department; Operations Department",,safety@akij.test,,,',
            '2026-12-07 14:00,AKIJ WAVE,Akij Shipping,"01711-000000',
            'WhatsApp 01811",Bangladesh,,,,,,,',
            '2026-12-07 14:00,AKIJ WAVE,Akij Shipping,,Bangladesh,,,,ops@akij.test,,,', // General this time: its own sequence
            '',
            '2026-11-20 09:00,OLD SHIP,Old Co,,,,,,old@old.test,,,',
            '2026-12-09 08:00,MIRELA,Mirela Co,,,,,,"not-an-email, operations@seaserviceint.com",,,',
            'soon,NO DATE,X,,,,,,x@x.test,,,',
            '2026-12-09 08:00,MIRELA,Mirela Co,,Greece,,,,crew@mirela.test,,,',
        ]);
    }

    public function test_preview_saves_nothing_and_says_what_is_added_and_left_out(): void
    {
        $this->post('/leads/import', ['text' => $this->sheet()])->assertOk()
            ->assertSee('2')->assertSee('8')
            ->assertSee('Marine, Safety &amp; Compliance Department', false)
            ->assertSee('Row 8: OLD SHIP, the ETA (20 Nov 2026) has already passed.')
            ->assertSee('Row 9: &quot;not-an-email&quot; is not an email address.', false)
            ->assertSee('Row 9: operations@seaserviceint.com is our own mailbox.')
            ->assertSee('Row 9: MIRELA, no usable email and no phone number.')
            ->assertSee('Row 10: the ETA &quot;soon&quot; is not a date', false);
        $this->assertSame(0, VesselCall::count());
        $this->assertSame(1, Department::count());
    }

    public function test_confirm_saves_vessels_contacts_and_new_departments(): void
    {
        $file = UploadedFile::fake()->createWithContent('contacts.csv', $this->sheet());
        $this->post('/leads/import', ['sheet' => $file, 'confirm' => '1'])
            ->assertRedirect('/leads')->assertSessionHas('status', '8 contacts added for 2 vessels.');

        $akij = VesselCall::where('vessel_key', 'akij wave')->sole();
        $this->assertSame('Akij Shipping', $akij->company);
        $ops = Department::named('Operations Department');
        $safety = Department::named('Marine, Safety & Compliance Department');
        $rows = $akij->leads()->orderBy('id')->get()->map(fn ($l) => [$l->email, $l->department_id, $l->status])->all();
        $this->assertEquals([
            ['ops@akij.test', $ops->id, LeadStatus::Active], ['ops2@akij.test', $ops->id, LeadStatus::Active],
            ['info@akij.test', null, LeadStatus::Active],
            ['safety@akij.test', $safety->id, LeadStatus::Active], ['safety@akij.test', $ops->id, LeadStatus::Active],
            [null, null, LeadStatus::NoEmail],
            ['ops@akij.test', null, LeadStatus::Active],
        ], $rows);
        $first = $akij->leads()->orderBy('id')->first();
        $this->assertSame(['+880 1', 'Port Ops:', 'Akij Shipping'], [$first->phone, $first->department_label, $first->company]);
        $this->assertSame("01711-000000\nWhatsApp 01811", $akij->leads()->whereNull('email')->value('phone'));
        $this->assertSame('Mr Karim', Lead::where('email', 'info@akij.test')->value('name'));

        // The same sheet again adds nothing.
        $this->post('/leads/import', ['text' => $this->sheet(), 'confirm' => '1'])->assertSessionHas('status', '0 contacts added for 2 vessels.');
        $this->assertSame(8, Lead::count());
    }

    public function test_a_sheet_without_the_needed_columns_or_empty_is_refused(): void
    {
        $this->post('/leads/import', ['text' => "Vessel,Email\nA,a@a.test"])->assertRedirect('/leads')
            ->assertSessionHas('error', 'The first row must be the column titles, and the "ETA" column is missing.');
        $this->post('/leads/import', ['text' => '  '])->assertSessionHas('error');
        // Pasted from the spreadsheet: tabs.
        $this->post('/leads/import', ['text' => "ETA\tVessel\tEmail\n2026-12-05 10:00\tStar, North\ta@a.test", 'confirm' => '1'])
            ->assertSessionHas('status', '1 contact added for 1 vessel.');
        $this->assertSame('Star, North', VesselCall::sole()->vessel);
    }

    public function test_confirm_with_the_emails_not_written_goes_back_to_leads_with_the_reason(): void
    {
        SequenceStep::query()->update(['body' => '']);
        $this->post('/leads/import', ['text' => $this->sheet(), 'confirm' => '1'])
            ->assertRedirect('/leads')->assertSessionHas('error', 'Write the three emails in Settings first.');
        $this->assertSame(0, VesselCall::count());
    }

    public function test_add_a_vessel_form(): void
    {
        $ops = Department::named('Operations Department');
        $this->post('/vessels', ['vessel' => 'MV Star', 'eta' => '2026-12-10T08:30', 'company' => 'Star Co', 'contacts' => [
            ['email' => 'a@star.test', 'phone' => '', 'name' => 'Lee', 'department_id' => (string) $ops->id],
            ['email' => '', 'phone' => '', 'name' => '', 'department_id' => ''], // an empty row is ignored
            ['email' => '', 'phone' => '0171', 'name' => '', 'department_id' => ''],
        ]])->assertRedirect()->assertSessionHas('status', 'MV Star: 2 contacts added.');

        $call = VesselCall::sole();
        $this->assertSame('2026-12-10 08:30:00', $call->eta->toDateTimeString());
        $this->assertSame([$ops->id, null], $call->leads()->orderBy('id')->pluck('department_id')->all());

        $this->from('/leads')->post('/vessels', ['vessel' => 'MV Star', 'eta' => '2026-11-01T08:30', 'contacts' => [['email' => 'b@star.test']]])
            ->assertSessionHasErrors('eta');
        $this->from('/leads')->post('/vessels', ['vessel' => 'MV Moon', 'eta' => '2026-12-10T08:30', 'contacts' => [['email' => '', 'phone' => '']]])
            ->assertSessionHasErrors('contacts');
        $this->get('/leads')->assertOk()->assertSee('MV Star')->assertSee('a@star.test')->assertSee('in 9 days');
    }

    public function test_list_shows_second_time_and_filters(): void
    {
        $this->post('/vessels', ['vessel' => 'MV Star', 'eta' => '2026-12-02T08:00', 'contacts' => [['email' => 'a@star.test']]]);
        $this->post('/vessels', ['vessel' => 'mv  star', 'eta' => '2026-12-20T08:00', 'contacts' => [['email' => 'a@star.test']]]);
        $this->post('/vessels', ['vessel' => 'Mirela', 'eta' => '2026-12-05T08:00', 'company' => 'Greek Co', 'contacts' => [['email' => 'm@mirela.test']]]);

        $this->get('/leads')->assertOk()->assertSee('2nd time')->assertSeeInOrder(['MV Star', 'Mirela', 'mv star']);
        $this->get('/leads?q=greek')->assertSee('Mirela')->assertDontSee('aria-label="Export a@star.test"', false);
        $this->get('/leads?q=m@mirela')->assertSee('Mirela')->assertDontSee('aria-label="Export a@star.test"', false);
        $this->get('/leads?eta=week')->assertSee('Mirela')->assertDontSee('2nd time');

        $this->travelTo(Carbon::parse('2026-12-04 10:00', 'Asia/Dhaka'));
        $this->get('/leads')->assertDontSee('ETA 2 Dec 2026')->assertSee('Mirela');
        $this->get('/leads?eta=passed')->assertSee('MV Star')->assertDontSee('Mirela');
        $this->get('/leads?status=replied')->assertDontSee('Mirela');
    }

    public function test_a_later_eta_restarts_sequences_that_stopped(): void
    {
        $this->post('/vessels', ['vessel' => 'MV Star', 'eta' => '2026-12-02T08:00', 'contacts' => [['email' => 'a@star.test']]]);
        $call = VesselCall::sole();
        $lead = $call->leads()->sole();
        app(Sender::class)->run();
        $this->travelTo(Carbon::parse('2026-12-04 10:00', 'Asia/Dhaka'));
        app(Sender::class)->run();
        $this->assertSame(LeadStatus::EtaPassed, $lead->fresh()->status);

        $this->put("/vessels/{$call->id}/eta", ['eta' => '2026-12-08T06:00'])
            ->assertSessionHas('status', 'MV Star: ETA is now 8 Dec 2026, 06:00. Emails restarted for 1 contact.');
        $this->assertSame(LeadStatus::Active, $lead->fresh()->status);
        $this->assertSame([MessageStatus::Sent, MessageStatus::Scheduled, MessageStatus::Scheduled], $lead->messages()->orderBy('step')->pluck('status')->all());
        app(Sender::class)->run();
        $this->assertSame(MessageStatus::Sent, $lead->messages()->where('step', 2)->value('status'));

        $this->put("/vessels/{$call->id}/eta", ['eta' => '2026-12-01T06:00'])->assertSessionHas('status');
        app(Sender::class)->run();
        $this->assertSame(LeadStatus::EtaPassed, $lead->fresh()->status);
    }

    public function test_sample_sheet_downloads_and_reads_back(): void
    {
        $csv = $this->get('/leads/template')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Pramary', $csv);
        $this->assertStringContainsString(',Country,', $csv);
        $this->post('/leads/import', ['text' => $csv, 'confirm' => '1'])->assertSessionMissing('error')->assertSessionHas('status', '2 contacts added for 1 vessel.');
    }

    public function test_each_role_has_its_own_company_and_details_and_the_table_has_a_column_per_role(): void
    {
        Department::create(['name' => 'Registered owner']);
        // The Main Contacts tab: two "IMO number" columns (ship, then company), one row per role.
        $main = fn (string $owner) => "ETA,Vessel,IMO number,IMO number,Role,Company,Address,Date of effect,Web site,Department,Contact person,Email,Phone:,Country\n"
            ."2026-12-07 14:00,AKIJ WAVE,9876543,IMO 6145904,Operations Department,Akij Ship Mgmt,\"Road 1, Ctg\",since 01/01/2025,www.akij.test,,,ops@akij.test,+880 1,Bangladesh\n"
            ."2026-12-07 14:00,AKIJ WAVE,9876543,,Registered owner,{$owner},,,javascript://%0Aalert(1),,,owner@akij.test,,Unknown\n"
            ."2026-12-07 14:00,AKIJ WAVE,9876543,,ISM Manager,Akij ISM,,,Nothing found,,,Nothing found,Not Found,#ERROR!\n"
            .'2026-12-07 14:00,AKIJ WAVE,9876543,Wrong vessel,Wrong vessel,,,,,,,,,';
        $this->post('/leads/import', ['text' => $main('Akij Owners')])->assertOk()->assertSee('Main Contacts: the Vessels tab')
            ->assertSee('Row 4: AKIJ WAVE, no usable email and no phone number.')->assertSee('Row 5: marked "Wrong vessel".');
        $this->post('/leads/import', ['text' => $main('Akij Owners'), 'confirm' => '1'])->assertSessionMissing('error')->assertSessionHas('status', '2 contacts added for 1 vessel.');

        $ops = Lead::firstWhere('email', 'ops@akij.test');
        $this->assertSame(['Akij Ship Mgmt', '6145904', 'https://www.akij.test', 'Road 1, Ctg', 'Bangladesh', false], [$ops->company, $ops->company_imo, $ops->website, $ops->address, $ops->country, $ops->dept_wise]);
        $this->assertSame(['Akij Owners', null, null], [Lead::firstWhere('email', 'owner@akij.test')->company, Lead::firstWhere('email', 'owner@akij.test')->website, Lead::firstWhere('email', 'owner@akij.test')->country], 'a bad website and "Unknown" are left out');

        $page = $this->get('/leads?phase=1')->assertOk()->assertSee('>ops@akij.test</a>', false)->getContent();
        $this->assertMatchesRegularExpression('#<th[^>]*>Operations Department</th><th[^>]*>Registered owner</th>#', $page, 'one column per role, in department order');
        $this->assertStringContainsString('Akij Owners', $page);
        $this->assertStringNotContainsString('{{', $page);

        // The same sheet again corrects a role's company; nothing is added twice.
        $this->post('/leads/import', ['text' => $main('Akij Owning Co'), 'confirm' => '1'])
            ->assertSessionHas('status', '0 contacts added for 1 vessel. 1 contact already there got the details from the sheet.');
        $this->assertSame('Akij Owning Co', Lead::firstWhere('email', 'owner@akij.test')->company);

        // The Dept Wise tab: a date-only ETA joins the same arrival, and its contacts are on the Companies tab only.
        $dept = "Company,Vessel,ETA,Port,Phone:,Country,Department All,Department,Contact,Email,Lisitng Date,Lisitng Note,Pramary Department\n"
            .'AKIJ GROUP,AKIJ WAVE,7-Dec-26,"Chittagong, Bangladesh (BDCGP)",+880 2,Bangladesh,Crewing,Crewing & Manning Department,Mr Karim,crew@akij.test,1-Dec-26,Google,Crewing';
        $this->post('/leads/import', ['text' => $dept])->assertOk()->assertSee('value="dept" checked', false)->assertDontSee('already has an arrival');
        $this->post('/leads/import', ['text' => $dept, 'confirm' => '1'])->assertSessionHas('status', '1 contact added for 1 vessel.');
        $this->assertSame(1, VesselCall::count());
        $this->assertSame(['AKIJ GROUP', 'Bangladesh', true], [Lead::firstWhere('email', 'crew@akij.test')->company, Lead::firstWhere('email', 'crew@akij.test')->country, Lead::firstWhere('email', 'crew@akij.test')->dept_wise]);
        $this->get('/leads?phase=1')->assertDontSee('>crew@akij.test</a>', false)->assertDontSee('<th class="px-3 py-2 font-medium">Crewing', false);
        $this->get('/leads?view=companies')->assertOk()->assertSeeInOrder(['AKIJ GROUP', 'Bangladesh', 'Crewing &amp; Manning Department', 'Crewing', 'Mr Karim', 'crew@akij.test', 'Copy'], false)
            ->assertDontSee('>ops@akij.test</a>', false)->assertDontSee('Tick every contact');
    }

    public function test_edit_changes_only_the_shown_details(): void
    {
        $this->post('/vessels', ['vessel' => 'Akij Wave', 'eta' => '2026-12-07T14:00', 'contacts' => [['email' => 'ops@akij.test']]]);
        $lead = Lead::firstWhere('email', 'ops@akij.test');

        $this->from('/leads')->put("/leads/{$lead->id}/contact", ['company' => 'Akij Mgmt', 'company_imo' => '123', 'phone' => '+880 2', 'whatsapp' => '1',
            'website' => 'akij.test', 'address' => 'Ctg', 'email' => 'other@x.test', 'status' => 'stopped', 'mailbox_id' => 99])
            ->assertRedirect('/leads')->assertSessionHas('status', 'ops@akij.test saved.');
        $lead->refresh();
        $this->assertSame(['Akij Mgmt', '123', '+880 2', true, 'https://akij.test', 'Ctg', 'ops@akij.test', LeadStatus::Active],
            [$lead->company, $lead->company_imo, $lead->phone, $lead->whatsapp, $lead->website, $lead->address, $lead->email, $lead->status]);

        $this->from('/leads')->put("/leads/{$lead->id}/contact", ['website' => 'javascript:alert(1)', 'company_imo' => 'IMO1'])
            ->assertSessionHasErrorsIn('contact', ['website', 'company_imo']);
        $this->assertSame('https://akij.test', $lead->fresh()->website);
        $this->from('/leads')->followingRedirects()->put("/leads/{$lead->id}/contact", ['company_imo' => 'IMO1', 'company' => 'Typed'])
            ->assertSee('The company IMO number is digits only.')->assertSee('value="Typed"', false); // the popup opens again with what was typed
    }

    public function test_guest_is_sent_to_login(): void
    {
        auth()->logout();
        $this->post('/leads/import', ['text' => $this->sheet()])->assertRedirect('/login');
        $this->post('/vessels', [])->assertRedirect('/login');
    }

    public function test_sheet_reads_slash_dates_day_first_skips_bounced_and_warns_about_a_changed_eta(): void
    {
        $this->post('/leads/import', ['confirm' => '1', 'text' => self::HEADER."\n07/12/2026 14:00,AKIJ WAVE,Akij,,,,,,dead@akij.test,,,"])->assertRedirect('/leads');
        $this->assertSame('2026-12-07 14:00:00', VesselCall::sole()->eta->toDateTimeString());
        Lead::sole()->halt(LeadStatus::Bounced);

        $page = $this->post('/leads/import', ['text' => implode("\n", [self::HEADER,
            '9/12/26,Akij Wave,Akij,,,,,,"dead@akij.test, new@akij.test",,,', // same vessel, another ETA
            '31/12/2026,MIRELA,Mirela Co,,,,,,crew@mirela.test,,,',
            '13/13/2026,BAD DAY,X,,,,,,x@x.test,,,',
        ])])->assertOk();
        $page->assertSee('9 Dec 2026, 00:00')->assertSee('31 Dec 2026, 00:00')
            ->assertSee('Row 2: dead@akij.test bounced earlier (the address does not work).')
            ->assertSee('Row 4: the ETA "13/13/2026" is not a date')
            ->assertSee('Check before saving')->assertSee('Akij Wave already has an arrival with ETA 7 Dec 2026, 14:00.')
            ->assertDontSee('MIRELA already has');
    }

    public function test_sheet_reads_month_first_dates_when_a_row_shows_it_and_warns_when_none_does(): void
    {
        $page = $this->post('/leads/import', ['text' => implode("\n", [self::HEADER,
            '12/15/2026  2:00:00 PM,ONE,X,,,,,,a@x.test,,,', // Excel's month/day, with its double space
            '12/16/2026 14:00,TWO,X,,,,,,b@x.test,,,',
            '12/05/2026 09:00,THREE,X,,,,,,c@x.test,,,', // month first too, because the rows above say so
            '21-Dec-26,FOUR,X,,,,,,d@x.test,,,',
        ])])->assertOk();
        $page->assertSee('15 Dec 2026, 14:00')->assertSee('16 Dec 2026, 14:00')->assertSee('5 Dec 2026, 09:00')->assertSee('21 Dec 2026, 00:00')
            ->assertDontSee('were read as day/month');

        $this->post('/leads/import', ['text' => self::HEADER."\n05/12/2026 09:00,THREE,X,,,,,,c@x.test,,,"])->assertOk()
            ->assertSee('5 Dec 2026, 09:00')->assertSee('Dates like 5/12 were read as day/month.');
    }
}
