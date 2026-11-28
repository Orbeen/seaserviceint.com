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

    private function body(?string $company, ?string $department, string $template): string
    {
        SequenceStep::where('position', 1)->update(['subject' => 'Hi', 'body' => $template]);
        $lead = Lead::create([
            'email' => 'x'.random_int(1, 1_000_000).'@example.com', 'company' => $company, 'send_choice' => 'office',
            'mailbox_id' => Mailbox::where('key', 'office')->value('id'), 'unsubscribe_token' => bin2hex(random_bytes(32)),
            'department_id' => $department ? Department::firstOrCreate(['name' => $department])->id : null,
        ]);
        $body = app(Renderer::class)->render(SequenceStep::where('position', 1)->sole(), $lead, null)['body'];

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

    public function test_department_alone_renders_the_name_or_nothing(): void
    {
        $this->assertSame('For: Purchasing.', $this->body('Acme', 'Purchasing', 'For: {{department}}.'));
        $this->assertSame('For: .', $this->body('Acme', null, 'For: {{department}}.'));
    }
}
