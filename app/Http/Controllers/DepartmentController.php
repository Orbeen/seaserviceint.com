<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Mailbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The department list in Settings: add, rename, delete (only when no lead uses it). */
class DepartmentController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        Department::create(['name' => $this->validName($request), 'mailbox_id' => $this->validMailbox($request)]);

        return redirect()->route('settings.other')->with('status', 'Department added.');
    }

    public function update(Request $request, Department $department): RedirectResponse
    {
        $department->update(['name' => $this->validName($request, $department), 'mailbox_id' => $this->validMailbox($request)]);

        return redirect()->route('settings.other')->with('status', 'Department saved.');
    }

    public function destroy(Department $department): RedirectResponse
    {
        if ($department->leads()->exists()) {
            return redirect()->route('settings.other')->with('error', 'Leads use this department. Rename it instead.');
        }
        $department->delete();

        return redirect()->route('settings.other')->with('status', 'Department deleted.');
    }

    /** The "Sends from" choice: a mailbox key, or empty for take turns. */
    private function validMailbox(Request $request): ?int
    {
        $key = $request->validate(['mailbox' => ['nullable', 'string', Rule::in(Mailbox::pluck('key')->all())]])['mailbox'] ?? null;

        return $key ? Mailbox::where('key', $key)->value('id') : null;
    }

    private function validName(Request $request, ?Department $self = null): string
    {
        $name = trim($request->validate([
            'name' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
        ], ['name.not_regex' => 'The name must be on one line.'])['name']);

        $same = Department::named($name);
        if ($same && $same->id !== $self?->id) {
            throw ValidationException::withMessages(['name' => "There is already a department called {$same->name}."]);
        }

        return $name;
    }
}
