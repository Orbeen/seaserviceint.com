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

class DepartmentSequenceTest extends TestCase
{
    use RefreshDatabase;

    private FakeTransport $office;

    private Department $ops;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret']);
        $this->office = new FakeTransport;
        $this->app->instance(OfficeTransport::class, $this->office);
        $this->app->instance(GmailTransport::class, new FakeTransport);
        $this->actingAs(User::factory()->create());
        $this->writeSet(null, 'General subject', ['G1', 'G2', 'G3'], [2, 4]);
        $this->ops = Department::create(['name' => 'Operations']);
    }

    private function writeSet(?int $dept, ?string $subject, array $bodies, array $days = [2, 4]): void
    {
        if ($dept !== null) {
            SequenceStep::ensureSet($dept);
        }
        SequenceStep::forSet($dept)->where('position', 1)->update(['subject' => $subject, 'body' => $bodies[0]]);
        SequenceStep::forSet($dept)->where('position', 2)->update(['body' => $bodies[1], 'day_offset' => $days[0]]);
        SequenceStep::forSet($dept)->where('position', 3)->update(['body' => $bodies[2], 'day_offset' => $days[1]]);
    }

    private function paste(string $line)
    {
        return $this->post('/leads', ['leads' => $line]);
    }

    private function sendAll(): void
    {
        app(Sender::class)->run();
    }

    public function test_lead_gets_its_departments_set_when_complete(): void
    {
        $this->writeSet($this->ops->id, 'Ops subject', ['O1', 'O2', 'O3'], [3, 6]);

        $this->paste('a@x.test, Ocean, Operations, office')->assertSessionHasNoErrors();

        $lead = Lead::sole();
        $this->assertSame($this->ops->id, $lead->sequence_department_id);
        $this->assertSame(['2026-12-01', '2026-12-04', '2026-12-07'],
            $lead->messages()->orderBy('step')->get()->map(fn ($m) => $m->due_at->format('Y-m-d'))->all());
    }

    public function test_partly_written_set_falls_back_to_general(): void
    {
        $this->writeSet($this->ops->id, 'Ops subject', ['O1', '', 'O3']);

        $this->paste('a@x.test, Ocean, Operations, office')->assertSessionHasNoErrors();

        $this->assertNull(Lead::sole()->sequence_department_id);
    }

    public function test_no_department_uses_general(): void
    {
        $this->writeSet($this->ops->id, 'Ops subject', ['O1', 'O2', 'O3']);

        $this->paste('a@x.test, Ocean, , office')->assertSessionHasNoErrors();

        $this->assertNull(Lead::sole()->sequence_department_id);
    }

    public function test_general_set_is_unchanged_by_a_department_set(): void
    {
        $this->writeSet($this->ops->id, 'Ops subject', ['O1', 'O2', 'O3']);

        $this->assertSame(['G1', 'G2', 'G3'], SequenceStep::forSet(null)->orderBy('position')->pluck('body')->all());
        $this->assertTrue(SequenceStep::allReady());
        $this->assertTrue(SequenceStep::allReady($this->ops->id));
    }

    public function test_department_set_text_and_gaps_are_used(): void
    {
        $this->writeSet($this->ops->id, 'Ops for {{company}}', ['O1', 'O2', 'O3'], [3, 6]);
        $this->paste('a@x.test, Ocean, Operations, office')->assertSessionHasNoErrors();

        $this->sendAll();
        $this->assertSame('Ops for Ocean', $this->office->sent[0]->subject);
        $this->assertStringStartsWith('O1', $this->office->sent[0]->body);
        $this->assertSame('2026-12-04', Lead::sole()->messages()->where('step', 2)->value('due_at')->format('Y-m-d'));

        $this->travelTo(Carbon::parse('2026-12-04 10:05', 'Asia/Dhaka'));
        $this->sendAll();
        $this->assertSame('Re: Ops for Ocean', $this->office->sent[1]->subject);
        $this->assertStringStartsWith('O2', $this->office->sent[1]->body);
        $this->assertSame('2026-12-07', Lead::sole()->messages()->where('step', 3)->value('due_at')->format('Y-m-d'));
    }

    public function test_follow_ups_use_the_set_chosen_at_add(): void
    {
        $this->paste('a@x.test, Ocean, Operations, office')->assertSessionHasNoErrors();
        $this->sendAll();
        // The Operations set is written after the lead started on General.
        $this->writeSet($this->ops->id, 'Ops subject', ['O1', 'O2', 'O3']);

        $this->travelTo(Carbon::parse('2026-12-03 10:05', 'Asia/Dhaka'));
        $this->sendAll();

        $this->assertSame(['General subject', 'Re: General subject'], array_map(fn ($m) => $m->subject, $this->office->sent));
        $this->assertStringStartsWith('G2', $this->office->sent[1]->body);
    }

    private function settings(array $over = [])
    {
        $set = $over['set'] ?? null;
        unset($over['set']);

        return $this->put($set ? "/settings/sequences/{$set}" : '/settings', $over + [
            'subject_1' => 'S', 'body_1' => 'B1', 'body_2' => 'B2', 'body_3' => 'B3', 'day_2' => 3, 'day_3' => 6,
        ]);
    }

    public function test_settings_refuses_a_name_the_app_does_not_fill(): void
    {
        $this->settings(['body_2' => 'Dear {{company}}, MV {vessel} at {{port}}'])
            ->assertSessionHasErrors(['body_2' => '{vessel}, {{port}} is not a name the app fills in. Use {{recipient}}, {{name}}, {{company}}, {{department}}, {{vessel}}, {{eta}}.']);
        $this->settings(['body_2' => 'Dear {{recipient}}, [[MV {{vessel}}, ]]ETA {{eta}}'])->assertSessionHasNoErrors();
    }

    public function test_settings_edits_a_department_set_without_touching_general(): void
    {
        $tab = '/settings/sequences/'.$this->ops->id;
        $this->get($tab)->assertOk()->assertSee('Emails for Operations')
            ->assertSeeInOrder(['General', 'Operations', '(not written, uses General)', 'Other settings'])
            ->assertDontSee('Sequence emails per day')->assertDontSee('New department');
        $this->get('/settings/sequences/999')->assertNotFound();

        $this->settings(['set' => (string) $this->ops->id])->assertRedirect($tab)->assertSessionHas('status', 'Operations emails saved.');
        $this->get($tab)->assertDontSee('(not written, uses General)');

        $this->assertSame(['B1', 'B2', 'B3'], SequenceStep::forSet($this->ops->id)->orderBy('position')->pluck('body')->all());
        $this->assertSame([0, 3, 6], SequenceStep::forSet($this->ops->id)->orderBy('position')->pluck('day_offset')->all());
        $this->assertSame(['G1', 'G2', 'G3'], SequenceStep::forSet(null)->orderBy('position')->pluck('body')->all());
        $this->assertSame('General subject', SequenceStep::forSet(null)->where('position', 1)->value('subject'));
        $this->get('/settings/other')->assertSee('Own emails')->assertSee($tab, false);
    }

    public function test_department_set_may_be_left_empty_until_leads_use_it(): void
    {
        $this->settings(['set' => (string) $this->ops->id, 'subject_1' => '', 'body_2' => ''])->assertSessionHasNoErrors();
        $this->assertFalse(SequenceStep::allReady($this->ops->id));
        $this->get('/settings/other')->assertSee('Uses General');

        $this->settings(['set' => (string) $this->ops->id])->assertSessionHasNoErrors();
        $this->paste('a@x.test, Ocean, Operations, office')->assertSessionHasNoErrors();
        $this->assertSame($this->ops->id, Lead::sole()->sequence_department_id);

        // Now a lead uses it: emptying a field would send it a blank email.
        $this->settings(['set' => (string) $this->ops->id, 'body_2' => ''])->assertSessionHasErrors('body_2');
        $this->assertSame('B2', SequenceStep::forSet($this->ops->id)->where('position', 2)->value('body'));
    }

    public function test_a_fourth_template_is_added_used_in_turn_and_removed_only_when_no_lead_waits_for_it(): void
    {
        $this->settings(['body_new' => '', 'day_new' => ''])->assertSessionHasNoErrors();
        $this->assertSame(3, SequenceStep::forSet(null)->count(), 'an empty "Add template" adds nothing');
        $this->settings(['body_new' => 'B4', 'day_new' => 5])->assertSessionHasErrors(['day_new' => 'Email 4 must come after email 3.']);

        $this->settings(['body_new' => 'B4', 'day_new' => 9])->assertSessionHas('status', 'General emails saved.');
        $this->assertSame(['B1', 'B2', 'B3', 'B4'], SequenceStep::forSet(null)->orderBy('position')->pluck('body')->all());
        $this->get('/settings')->assertSee('Email 4')->assertSee('Remove email 4')->assertSee('Add template (email 5)');
        $this->settings(['body_4' => '', 'day_4' => 9])->assertSessionHasErrors('body_4');

        // Vessel leads go on after the last template: 2 to the last take turns.
        $this->assertSame([1, 2, 3, 4, 2, 3, 4, 2], array_map(fn ($s) => SequenceStep::positionFor($s, 4), range(1, 8)));
        $this->assertSame([1, 2, 3, 2, 3, 2], array_map(fn ($s) => SequenceStep::positionFor($s), range(1, 6)));

        $this->paste('a@x.test, Ocean, , office')->assertSessionHasNoErrors();
        $this->assertSame([1, 2, 3, 4], Lead::sole()->messages()->orderBy('step')->pluck('step')->all());
        $this->put('/settings', ['remove' => 4])->assertSessionHas('error', 'Email 4 is still due for 1 lead, so it cannot be removed yet.');
        Lead::sole()->messages()->where('step', 4)->delete();
        $this->put('/settings', ['remove' => 4])->assertSessionHas('status', 'Email 4 removed.');
        $this->put('/settings', ['remove' => 3])->assertSessionHas('error', 'A set keeps at least three emails.');
        $this->assertSame(3, SequenceStep::forSet(null)->count());
    }

    public function test_general_set_still_requires_every_field(): void
    {
        $this->settings(['body_3' => ''])->assertSessionHasErrors('body_3');
        $this->assertSame('G3', SequenceStep::forSet(null)->where('position', 3)->value('body'));
    }

    public function test_an_empty_email_text_is_never_sent(): void
    {
        $this->writeSet($this->ops->id, 'Ops', ['O1', 'O2', 'O3']);
        $this->paste('a@x.test, Ocean, Operations, office')->assertSessionHasNoErrors();
        SequenceStep::forSet($this->ops->id)->where('position', 1)->update(['body' => '  ']);

        $this->sendAll();

        $this->assertSame([], $this->office->sent);
        $this->assertSame(\App\Enums\MessageStatus::Failed, Lead::sole()->messages()->where('step', 1)->first()->status);
    }

    public function test_paste_message_names_the_sets(): void
    {
        $this->writeSet($this->ops->id, 'Ops', ['O1', 'O2', 'O3']);
        Department::create(['name' => 'Crewing']);

        $this->paste("a@x.test, A, Operations, office\nb@x.test, B, Crewing, office\nc@x.test, C, , office")
            ->assertSessionHas('status', '3 leads added: 3 Office. Emails: Operations 1, General 2.');
    }

    public function test_deleting_a_department_deletes_its_set(): void
    {
        $this->writeSet($this->ops->id, 'Ops', ['O1', 'O2', 'O3']);

        $this->delete('/departments/'.$this->ops->id)->assertRedirect('/settings/other');

        $this->assertSame([3, 0], [SequenceStep::forSet(null)->count(), SequenceStep::whereNotNull('department_id')->count()]);
    }
}
