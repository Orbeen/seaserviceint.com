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
}
