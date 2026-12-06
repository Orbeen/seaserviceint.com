<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\SequenceStep;
use App\Models\User;
use App\Sequence\Renderer;
use App\Transport\Transports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * Settings in tabs: the three templates and day gaps of each email set, then Other settings.
 * A changed gap applies to every lead whose previous email has not gone out yet.
 */
class SettingsController extends Controller
{
    /** One tab per email set: General (no department), a department's own three emails, or Phase 2's. */
    public function edit(?Department $department = null, int $phase = 1): View
    {
        if ($department !== null) {
            SequenceStep::ensureSet($department->id);
        }

        return view('settings', [
            'set' => $department,
            'phase' => $phase,
            'setName' => $phase === 2 ? 'Phase 2' : ($department?->name ?? 'General'),
            'setReady' => $department !== null && SequenceStep::allReady($department->id),
            'setInUse' => $department !== null && Lead::where('sequence_department_id', $department->id)->exists(),
            'steps' => SequenceStep::forSet($department?->id, $phase)->orderBy('position')->get()->keyBy('position'),
            'departments' => $this->departments(),
        ]);
    }

    public function editPhase2(): View
    {
        return $this->edit(null, 2);
    }

    public function updatePhase2(Request $request): RedirectResponse
    {
        return $this->update($request, null, 2);
    }

    public function update(Request $request, ?Department $department = null, int $phase = 1): RedirectResponse
    {
        // A department's set may stay empty (its leads get General) until a lead uses it: then a blank would go out.
        $text = $department === null || Lead::where('sequence_department_id', $department->id)->exists() ? 'required' : 'nullable';
        // A mistyped name ("{vessel}", "{{port}}") would reach every lead as typed.
        $names = function (string $attribute, mixed $value, \Closure $fail) {
            if ($bad = Renderer::unknown((string) $value)) {
                $fail(implode(', ', $bad).' is not a name the app fills in. Use {{'.implode('}}, {{', Renderer::NAMES).'}}.');
            }
        };
        $v = $request->validate([
            'subject_1' => [$text, 'string', 'max:200', 'not_regex:/[\r\n]/', $names],
            'body_1' => [$text, 'string', 'max:20000', $names],
            'body_2' => [$text, 'string', 'max:20000', $names],
            'body_3' => [$text, 'string', 'max:20000', $names],
            'day_2' => ['required', 'integer', 'min:1', 'max:59'],
            'day_3' => ['required', 'integer', 'gt:day_2', 'max:60'],
        ], [
            'subject_1.not_regex' => 'The subject must be on one line.',
            'day_3.gt' => 'Email 3 must come after email 2.',
        ]);

        DB::transaction(function () use ($v, $department, $phase) {
            if ($department !== null) {
                SequenceStep::ensureSet($department->id);
            }
            $steps = fn (int $position) => SequenceStep::forSet($department?->id, $phase)->where('position', $position);
            $steps(1)->update(['subject' => $v['subject_1'], 'body' => $v['body_1']]);
            $steps(2)->update(['body' => $v['body_2'], 'day_offset' => $v['day_2']]);
            $steps(3)->update(['body' => $v['body_3'], 'day_offset' => $v['day_3']]);
        });

        return redirect()->to($phase === 2 ? route('settings.phase2') : ($department ? route('settings.sequence', $department) : route('settings.edit')))
            ->with('status', ($phase === 2 ? 'Phase 2' : ($department?->name ?? 'General')).' emails saved.');
    }

    /** The last tab: daily limits, departments, users (admins only) and the mailbox test. */
    public function other(Request $request): View
    {
        return view('settings.other', [
            'mailboxes' => Mailbox::orderBy('key')->get(),
            'departments' => $this->departments(),
            'users' => $request->user()->is_admin ? User::orderBy('email')->get() : null,
        ]);
    }

    public function updateOther(Request $request): RedirectResponse
    {
        $v = $request->validate(Mailbox::pluck('key')->mapWithKeys(fn ($key) => ["limit_{$key}" => ['required', 'integer', 'min:1', 'max:2000']])->all());
        foreach (Mailbox::all() as $mailbox) {
            $mailbox->update(['daily_limit' => $v["limit_{$mailbox->key}"]]);
        }
        \App\Models\Setting::updateOrCreate(['key' => 'address_check_stops'], ['value' => $request->boolean('address_check_stops') ? '1' : '0']);

        return redirect()->route('settings.other')->with('status', 'Saved.');
    }

    private function departments()
    {
        return Department::withCount('leads')->orderBy('name')->get()->each(fn ($d) => $d->own_emails = SequenceStep::allReady($d->id));
    }

    /** Sign in to the mailbox without sending anything. */
    public function testMailbox(Mailbox $mailbox): RedirectResponse
    {
        if (! $mailbox->isConnected()) {
            return redirect()->route('settings.other')->with('error', "{$mailbox->label()} is not connected.");
        }
        try {
            Transports::for($mailbox)->test($mailbox);
        } catch (Throwable $e) {
            return redirect()->route('settings.other')->with('error', "{$mailbox->label()} test failed: ".Str::limit($e->getMessage(), 400));
        }

        return redirect()->route('settings.other')->with('status', "{$mailbox->label()}: sending and reading both work.");
    }
}
