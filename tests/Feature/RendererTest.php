<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\SequenceStep;
use App\Sequence\Renderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RendererTest extends TestCase
{
    use RefreshDatabase;

    private function body(?string $company, ?string $department, string $template, ?string $name = null, ?string $vessel = null, bool $subject = false): string
    {
        SequenceStep::where('position', 1)->update(['subject' => $subject ? $template : 'Hi', 'body' => $template]);
        $lead = Lead::create([
            'email' => 'x'.random_int(1, 1_000_000).'@example.com', 'company' => $company, 'send_choice' => 'office',
            'name' => $name, 'vessel' => $vessel,
            'mailbox_id' => Mailbox::where('key', 'office')->value('id'), 'unsubscribe_token' => bin2hex(random_bytes(32)),
            'department_id' => $department ? Department::firstOrCreate(['name' => $department])->id : null,
        ]);
        $body = app(Renderer::class)->render(SequenceStep::forSet(null)->where('position', 1)->sole(), $lead, null)['body'];

        return strstr($body, "\n\n--\n", true);
    }

    public function test_greeting_uses_company_and_department(): void
    {
        $template = "Dear {{company}} {{department}} team,\n{{company}}'s ships";

        $this->assertSame("Dear Ocean Line Operations team,\nOcean Line's ships", $this->body('Ocean Line', 'Operations', $template));
        $this->assertSame("Dear Ocean Line team,\nOcean Line's ships", $this->body('Ocean Line', null, $template));
        $this->assertSame("Dear team,\nyour company's ships", $this->body(null, null, $template));
        $this->assertSame("Dear Operations team,\nyour company's ships", $this->body(null, 'Operations', $template));
    }

    public function test_eta_is_the_arrival_day_and_drops_out_without_one(): void
    {
        $this->assertSame('MV X', $this->body('Acme', null, 'MV X[[ - ETA {{eta}}]]'));
        $lead = Lead::latest('id')->first();
        $lead->update(['vessel_call_id' => \App\Models\VesselCall::create(['vessel' => 'X', 'vessel_key' => 'x', 'eta' => '2026-12-07 14:00'])->id]);
        $this->assertStringStartsWith('MV X - ETA 7 Dec 2026', app(Renderer::class)->render(SequenceStep::forSet(null)->where('position', 1)->sole(), $lead->fresh(), null)['body']);
        SequenceStep::where('position', 1)->update(['subject' => 'MV X - ETA {{eta}}']);
        $second = fn (string $first) => app(Renderer::class)->render(SequenceStep::forSet(null)->where('position', 2)->sole(), $lead->fresh(), $first)['subject'];
        $this->assertSame('Re: MV X - ETA 7 Dec 2026', $second('MV {vessel} at {port} - ETA {eta}'));
        $this->assertSame('Re: As sent', $second('As sent'));
    }

    public function test_department_alone_renders_the_name_or_nothing(): void
    {
        $this->assertSame('For: Purchasing.', $this->body('Acme', 'Purchasing', 'For: {{department}}.'));
        $this->assertSame('For: .', $this->body('Acme', null, 'For: {{department}}.'));
    }

    public function test_optional_parts_drop_out_when_their_value_is_missing(): void
    {
        $subject = '[[{{vessel}}, ]][[K/att: {{name}}, ]]OPA appointment at Chittagong.';

        $this->assertSame('MV Star, K/att: Mr. Lee, OPA appointment at Chittagong.', $this->body('Ocean', null, $subject, 'Mr. Lee', 'MV Star', subject: true));
        $this->assertSame('MV Star, OPA appointment at Chittagong.', $this->body('Ocean', null, $subject, null, 'MV Star', subject: true));
        $this->assertSame('OPA appointment at Chittagong.', $this->body('Ocean', null, $subject, subject: true));
    }

    public function test_recipient_is_the_contact_or_the_team(): void
    {
        $this->assertSame('Dear Mr. Lee,', $this->body('Ocean Line', 'Operations', 'Dear {{recipient}},', 'Mr. Lee'));
        $this->assertSame('Dear Ocean Line Operations team,', $this->body('Ocean Line', 'Operations', 'Dear {{recipient}},'));
        $this->assertSame('Dear team,', $this->body(null, null, 'Dear {{recipient}},'));
    }

    public function test_text_with_square_brackets_but_no_placeholder_is_kept(): void
    {
        $this->assertSame('See [[note]] and [x]', $this->body('Ocean', null, 'See [[note]] and [x]'));
    }
}
