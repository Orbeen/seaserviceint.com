<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\SequenceStep;
use App\Models\User;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\OfficeTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class LeadEmailsTest extends TestCase
{
    use RefreshDatabase;

    private FakeTransport $office;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret']);
        $this->office = new FakeTransport;
        $this->app->instance(OfficeTransport::class, $this->office);
        $this->app->instance(GmailTransport::class, new FakeTransport);
        $this->actingAs(User::factory()->create());
        SequenceStep::where('position', 1)->update(['subject' => 'Agency at Chittagong for {{company}}', 'body' => "Dear {{recipient}},\nWe are an agent."]);
        SequenceStep::where('position', 2)->update(['body' => "Dear {{recipient}},\nFollowing up."]);
        SequenceStep::where('position', 3)->update(['body' => "Dear {{recipient}},\nLast note."]);
        $this->post('/leads', ['leads' => "cap@ocean.test\tOcean Line\t\toffice\tMr. Lee"])->assertSessionHasNoErrors();
        $this->lead = Lead::sole();
    }

    private function step(int $n)
    {
        return $this->lead->messages()->where('step', $n)->sole();
    }

    public function test_lead_page_shows_where_each_email_goes_and_its_text(): void
    {
        $this->get('/leads')->assertSee(route('leads.show', $this->lead), false);

        $this->get(route('leads.show', $this->lead))->assertOk()
            ->assertSee('operations@seaserviceint.com')
            ->assertSee('cap@ocean.test')
            ->assertSee('Agency at Chittagong for Ocean Line')
            ->assertSee('Re: Agency at Chittagong for Ocean Line')
            ->assertSee('Dear Mr. Lee,')
            ->assertSee('Following up.')
            ->assertSee('Last note.');
    }

    public function test_an_unsent_email_can_be_edited_for_this_lead_only(): void
    {
        $this->put(route('messages.text', $this->step(1)), ['subject' => 'MV Star, K/att: Mr. Lee, special offer', 'body' => "Dear Mr. Lee,\nA special rate for you."])
            ->assertRedirect(route('leads.show', $this->lead))->assertSessionHasNoErrors();

        app(Sender::class)->run();

        $sent = $this->office->sent[0];
        $this->assertSame('MV Star, K/att: Mr. Lee, special offer', $sent->subject);
        $this->assertStringStartsWith("Dear Mr. Lee,\nA special rate for you.\n\n--\n", $sent->body);
        $this->assertSame("Dear {{recipient}},\nWe are an agent.", SequenceStep::where('position', 1)->value('body'));
        $this->get(route('leads.show', $this->lead))->assertSee('Re: MV Star, K/att: Mr. Lee, special offer');
    }

    public function test_an_edited_email_can_be_reset_to_the_department_text(): void
    {
        $this->put(route('messages.text', $this->step(2)), ['body' => 'Custom follow up'])->assertSessionHasNoErrors();
        $this->get(route('leads.show', $this->lead))->assertSee('Custom follow up')->assertSee('Edited for this lead');

        $this->delete(route('messages.text', $this->step(2)))->assertRedirect(route('leads.show', $this->lead));

        $this->assertNull($this->step(2)->override_body);
        $this->get(route('leads.show', $this->lead))->assertDontSee('Custom follow up')->assertSee('Following up.');
    }

    public function test_a_sent_email_cannot_be_edited(): void
    {
        app(Sender::class)->run();
        $this->assertSame(MessageStatus::Sent, $this->step(1)->status);

        $this->put(route('messages.text', $this->step(1)), ['body' => 'Too late'])->assertSessionHas('error');
        $this->assertNull($this->step(1)->override_body);
    }

    public function test_edited_text_must_not_be_empty_and_subject_one_line(): void
    {
        $this->put(route('messages.text', $this->step(1)), ['subject' => "Hi\nBcc: x@evil.test", 'body' => 'x'])->assertSessionHasErrors('subject');
        $this->put(route('messages.text', $this->step(2)), ['body' => ' '])->assertSessionHasErrors('body');
    }
}
