<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\SequenceStep;
use App\Transport\Transports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * The three templates, the day gaps and the daily limits. A changed gap applies
 * to every lead whose previous email has not gone out yet.
 */
class SettingsController extends Controller
{
    public function edit(Request $request): View
    {
        $set = $this->set($request);
        if ($set !== null) {
            SequenceStep::ensureSet($set->id);
        }
        $departments = Department::withCount('leads')->orderBy('name')->get()
            ->each(fn ($d) => $d->own_emails = SequenceStep::allReady($d->id));

        return view('settings', [
            'set' => $set,
            'setReady' => $set !== null && SequenceStep::allReady($set->id),
            'setInUse' => $set !== null && Lead::where('sequence_department_id', $set->id)->exists(),
            'steps' => SequenceStep::forSet($set?->id)->orderBy('position')->get()->keyBy('position'),
            'mailboxes' => Mailbox::orderBy('key')->get(),
            'departments' => $departments,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $set = $this->set($request);
        // A department's set may stay empty (its leads get General) until a lead uses it: then a blank would go out.
        $text = $set === null || Lead::where('sequence_department_id', $set->id)->exists() ? 'required' : 'nullable';
        $v = $request->validate([
            'subject_1' => [$text, 'string', 'max:200', 'not_regex:/[\r\n]/'],
            'body_1' => [$text, 'string', 'max:20000'],
            'body_2' => [$text, 'string', 'max:20000'],
            'body_3' => [$text, 'string', 'max:20000'],
            'day_2' => ['required', 'integer', 'min:1', 'max:59'],
            'day_3' => ['required', 'integer', 'gt:day_2', 'max:60'],
        ] + Mailbox::pluck('key')->mapWithKeys(fn ($key) => ["limit_{$key}" => ['required', 'integer', 'min:1', 'max:200']])->all(), [
            'subject_1.not_regex' => 'The subject must be on one line.',
            'day_3.gt' => 'Email 3 must come after email 2.',
        ]);

        DB::transaction(function () use ($v, $set) {
            if ($set !== null) {
                SequenceStep::ensureSet($set->id);
            }
            $steps = fn (int $position) => SequenceStep::forSet($set?->id)->where('position', $position);
            $steps(1)->update(['subject' => $v['subject_1'], 'body' => $v['body_1']]);
            $steps(2)->update(['body' => $v['body_2'], 'day_offset' => $v['day_2']]);
            $steps(3)->update(['body' => $v['body_3'], 'day_offset' => $v['day_3']]);
            foreach (Mailbox::all() as $mailbox) {
                $mailbox->update(['daily_limit' => $v["limit_{$mailbox->key}"]]);
            }
        });

        return redirect()->route('settings.edit', array_filter(['set' => $set?->id]))->with('status', 'Settings saved.');
    }

    /** The email set chosen in the picker: a department, or null for General. */
    private function set(Request $request): ?Department
    {
        $id = $request->input('set');

        return is_string($id) && ctype_digit($id) ? Department::find((int) $id) : null;
    }

    /** Sign in to the mailbox without sending anything. */
    public function testMailbox(Mailbox $mailbox): RedirectResponse
    {
        if (! $mailbox->isConnected()) {
            return redirect()->route('settings.edit')->with('error', "{$mailbox->label()} is not connected.");
        }
        try {
            Transports::for($mailbox)->test($mailbox);
        } catch (Throwable $e) {
            return redirect()->route('settings.edit')->with('error', "{$mailbox->label()} test failed: ".Str::limit($e->getMessage(), 400));
        }

        return redirect()->route('settings.edit')->with('status', "{$mailbox->label()}: sending and reading both work.");
    }
}
