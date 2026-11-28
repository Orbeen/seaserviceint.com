<?php

namespace App\Http\Controllers;

use App\Models\Department;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The department list in Settings: add, rename, delete (only when no lead uses it). */
class DepartmentController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        Department::create(['name' => $this->validName($request)]);

        return redirect()->route('settings.edit')->with('status', 'Department added.');
    }

    public function update(Request $request, Department $department): RedirectResponse
    {
        $department->update(['name' => $this->validName($request, $department)]);

        return redirect()->route('settings.edit')->with('status', 'Department renamed.');
    }

    public function destroy(Department $department): RedirectResponse
    {
        if ($department->leads()->exists()) {
            return redirect()->route('settings.edit')->with('error', 'Leads use this department. Rename it instead.');
        }
        $department->delete();

        return redirect()->route('settings.edit')->with('status', 'Department deleted.');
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
