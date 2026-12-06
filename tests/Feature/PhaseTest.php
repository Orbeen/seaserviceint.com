<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\SequenceStep;
use App\Models\User;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\OfficeTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class PhaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->app->instance(OfficeTransport::class, new FakeTransport);
        $this->app->instance(GmailTransport::class, new FakeTransport);
        config(['mailboxes.office.password' => 'secret']);
        SequenceStep::forSet(null)->update(['subject' => 'Your vessel', 'body' => 'Vessel text']);
    }

    public function test_phase_2_leads_wait_for_their_own_emails_then_get_them_after_phase_1(): void
    {
        $this->post('/leads', ['leads' => 'ops@abroad.com, Abroad Lines', 'phase' => 2])
            ->assertSessionHasErrors(['leads' => 'Write the three Phase 2 emails in Settings first.']);

        $this->put('/settings/phase-2', ['subject_1' => 'Agent in Bangladesh', 'body_1' => 'Agent text', 'body_2' => 'Two', 'body_3' => 'Three', 'day_2' => 3, 'day_3' => 7])
            ->assertRedirect('/settings/phase-2');
        $this->assertSame('Your vessel', SequenceStep::forSet(null)->where('position', 1)->value('subject'), 'Phase 1 untouched');

        $this->post('/leads', ['leads' => 'ops@abroad.com, Abroad Lines', 'phase' => 2])->assertRedirect('/leads?phase=2');
        $this->post('/leads', ['leads' => 'ops@owner.com, Owner Ltd']);
        [$agent, $vessel] = [Lead::firstWhere('email', 'ops@abroad.com'), Lead::firstWhere('email', 'ops@owner.com')];
        $this->assertSame([2, 1], [$agent->phase, $vessel->phase]);

        $sender = app(Sender::class);
        $first = $sender->nextDue($agent->mailbox);
        $this->assertSame($vessel->id, $first->lead_id, 'Phase 1 goes first even though it was added later');
        $this->assertSame('Agent in Bangladesh', $sender->preview($agent->messages()->where('step', 1)->sole())['subject']);
        $this->assertSame('Your vessel', $sender->preview($first)['subject']);

        // ">email</a>": the lead's row; the address suggestions list every address on any filter.
        $this->get('/leads?phase=2')->assertOk()->assertSee('>ops@abroad.com</a>', false)->assertDontSee('>ops@owner.com</a>', false);
        $page = $this->get('/leads?phase=1')->assertOk()->assertSee('>ops@owner.com</a>', false)->assertDontSee('>ops@abroad.com</a>', false)->getContent();
        $this->assertMatchesRegularExpression('/aria-current="page"\s*>Vessel leads/', $page, 'the menu marks Phase 1');
        $this->assertDoesNotMatchRegularExpression('/aria-current="page"\s*>Agent leads/', $page);
    }
}
