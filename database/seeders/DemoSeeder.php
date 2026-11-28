<?php

namespace Database\Seeders;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\SequenceStep;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Local preview data only: `php artisan db:seed --class=DemoSeeder`.
 * Login: demo@seaservint.test / demo-password-local. Refuses to run in production.
 * The Gmail "secret" is a fake value so the screens show a connected mailbox; nothing can be sent with it.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoSeeder is for local previews only.');
        }

        User::updateOrCreate(['email' => 'demo@seaservint.test'], ['name' => 'demo', 'password' => 'demo-password-local']);
        Mailbox::where('key', 'gmail')->sole()->update(['secret' => 'fake-local-token', 'last_synced_at' => now()]);

        SequenceStep::where('position', 1)->update(['subject' => 'Shipping partner for {{company}}?', 'body' => "Dear {{company}} {{department}} team,\n\nWe help companies like {{company}} move cargo between Chittagong and Singapore.\nWould a short call next week make sense?\n\nBest regards,\nSeaserv"]);
        SequenceStep::where('position', 2)->update(['body' => "Dear {{company}} {{department}} team,\n\nJust checking you saw my note below."]);
        SequenceStep::where('position', 3)->update(['body' => "Dear {{company}} {{department}} team,\n\nLast note from me. Reply any time if the timing is better later."]);

        $gmail = Mailbox::where('key', 'gmail')->sole();
        $make = function (string $email, string $name, string $company, LeadStatus $status) use ($gmail) {
            return Lead::create(['email' => $email, 'name' => $name, 'company' => $company, 'send_choice' => 'both',
                'mailbox_id' => $gmail->id, 'status' => $status, 'unsubscribe_token' => Str::random(64)]);
        };
        $sent = fn (Lead $l, int $step, int $daysAgo) => $l->messages()->create([
            'mailbox_id' => $gmail->id, 'direction' => 'out', 'step' => $step, 'status' => MessageStatus::Sent,
            'subject' => $step === 1 ? "Shipping partner for {$l->company}?" : "Re: Shipping partner for {$l->company}?",
            'body' => "Hi {$l->name},\n\nWe help companies like {$l->company} move cargo.", 'from_address' => $gmail->address,
            'message_id' => '<'.Str::uuid().'@seaservint.com>', 'thread_id' => 'demo-'.$l->id,
            'due_at' => now()->subDays($daysAgo), 'claimed_at' => now()->subDays($daysAgo), 'sent_at' => now()->subDays($daysAgo),
        ]);

        $a = $make('karim@oceanfreight.test', 'Karim', 'Ocean Freight Ltd', LeadStatus::Replied);
        $sent($a, 1, 3);
        $a->messages()->create(['mailbox_id' => $gmail->id, 'direction' => 'in', 'status' => MessageStatus::Received,
            'from_address' => 'karim@oceanfreight.test', 'subject' => 'Re: Shipping partner for Ocean Freight Ltd?',
            'body' => "Hello,\n\nYes, we are looking for a partner for Q1. Can you send your rates for 40ft containers?\n\nKarim", 'received_at' => now()->subHours(2)]);

        $b = $make('nadia@baylogistics.test', 'Nadia', 'Bay Logistics', LeadStatus::Active);
        $sent($b, 1, 1);
        $b->messages()->create(['mailbox_id' => $gmail->id, 'direction' => 'out', 'step' => 2, 'status' => MessageStatus::Scheduled, 'due_at' => now()->addDay()]);
        $b->messages()->create(['mailbox_id' => $gmail->id, 'direction' => 'out', 'step' => 3, 'status' => MessageStatus::Scheduled, 'due_at' => now()->addDays(3)]);

        $c = $make('ops@harbourline.test', 'Tanvir', 'Harbour Line', LeadStatus::Active);
        $c->messages()->create(['mailbox_id' => $gmail->id, 'direction' => 'out', 'step' => 1, 'status' => MessageStatus::Unknown,
            'error' => 'No answer from the mail server within 10 minutes. It may have been sent.', 'due_at' => now(), 'claimed_at' => now()->subMinutes(20)]);
        $c->messages()->create(['mailbox_id' => $gmail->id, 'direction' => 'out', 'step' => 2, 'status' => MessageStatus::Scheduled, 'due_at' => now()->addDays(2)]);
        $c->messages()->create(['mailbox_id' => $gmail->id, 'direction' => 'out', 'step' => 3, 'status' => MessageStatus::Scheduled, 'due_at' => now()->addDays(4)]);
    }
}
