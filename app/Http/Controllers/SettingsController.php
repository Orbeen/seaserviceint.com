<?php

namespace App\Http\Controllers;

use App\Enums\MessageStatus;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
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
        $size = max(3, SequenceStep::forSet($department?->id, $phase)->count());
        $page = $phase === 2 ? route('settings.phase2') : ($department ? route('settings.sequence', $department) : route('settings.edit'));
        $setName = $phase === 2 ? 'Phase 2' : ($department?->name ?? 'General');
        if ($request->has('remove')) {
            return $this->removeLast($department, $phase, $size, $page);
        }

        $rules = ['subject_1' => [$text, 'string', 'max:200', 'not_regex:/[\r\n]/', $names], 'body_1' => [$text, 'string', 'max:20000', $names]];
        $messages = ['subject_1.not_regex' => 'The subject must be on one line.'];
        for ($n = 2; $n <= $size + 1; $n++) {
            $last = $n === $size + 1; // the "Add template" fields: saved only when its text is written
            $rules[$last ? 'body_new' : "body_{$n}"] = [$last ? 'nullable' : $text, 'string', 'max:20000', $names];
            $rules[$last ? 'day_new' : "day_{$n}"] = [$last ? 'required_with:body_new' : 'required', 'nullable', 'integer', $n === 2 ? 'min:1' : 'gt:day_'.($n - 1), 'max:60'];
            $messages[($last ? 'day_new' : "day_{$n}").'.gt'] = "Email {$n} must come after email ".($n - 1).'.';
        }
        $v = $request->validate($rules, $messages + ['day_new.required_with' => 'Write the days after email 1 for the new email.']);

        DB::transaction(function () use ($v, $department, $phase, $size) {
            if ($department !== null) {
                SequenceStep::ensureSet($department->id);
            }
            $steps = fn (int $position) => SequenceStep::forSet($department?->id, $phase)->where('position', $position);
            $steps(1)->update(['subject' => $v['subject_1'], 'body' => $v['body_1']]);
            for ($n = 2; $n <= $size; $n++) {
                $steps($n)->update(['body' => $v["body_{$n}"], 'day_offset' => $v["day_{$n}"]]);
            }
            if (filled($v['body_new'] ?? null)) {
                SequenceStep::create(['department_id' => $department?->id, 'phase' => $phase, 'position' => $size + 1, 'day_offset' => $v['day_new'], 'body' => $v['body_new']]);
            }
        });

        return redirect()->to($page)->with('status', "{$setName} emails saved.");
    }

    /** Removes the last email of a set, never one of the first three, nor one a lead without a vessel still waits for. */
    private function removeLast(?Department $department, int $phase, int $size, string $page): RedirectResponse
    {
        if ($size <= 3) {
            return redirect()->to($page)->with('error', 'A set keeps at least three emails.');
        }
        $waiting = Message::where('step', $size)->where('status', MessageStatus::Scheduled->value)
            ->whereHas('lead', fn ($q) => $q->where('phase', $phase)->whereNull('vessel_call_id')->where('sequence_department_id', $department?->id))->count();
        if ($waiting > 0) {
            return redirect()->to($page)->with('error', "Email {$size} is still due for {$waiting} ".Str::plural('lead', $waiting).', so it cannot be removed yet.');
        }
        SequenceStep::forSet($department?->id, $phase)->where('position', $size)->delete();

        return redirect()->to($page)->with('status', "Email {$size} removed.");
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
