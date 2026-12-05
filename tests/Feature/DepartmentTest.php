<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepartmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_owner_adds_renames_and_deletes_a_department(): void
    {
        $this->post('/departments', ['name' => ' Operations '])->assertRedirect('/settings/other')->assertSessionHasNoErrors();
        $dept = Department::sole();
        $this->assertSame('Operations', $dept->name);

        $this->put("/departments/{$dept->id}", ['name' => 'Ops'])->assertRedirect('/settings/other')->assertSessionHasNoErrors();
        $this->assertSame('Ops', $dept->fresh()->name);

        $this->delete("/departments/{$dept->id}")->assertRedirect('/settings/other');
        $this->assertSame(0, Department::count());
    }

    public function test_duplicate_name_is_refused_ignoring_case(): void
    {
        Department::create(['name' => 'Operations']);
        $other = Department::create(['name' => 'Technical']);

        $this->post('/departments', ['name' => 'operations'])->assertSessionHasErrors('name');
        $this->put("/departments/{$other->id}", ['name' => 'OPERATIONS'])->assertSessionHasErrors('name');
        $this->assertSame(2, Department::count());
        $this->assertSame('Technical', $other->fresh()->name);
    }

    public function test_renaming_to_its_own_name_in_another_case_is_allowed(): void
    {
        $dept = Department::create(['name' => 'operations']);
        $this->put("/departments/{$dept->id}", ['name' => 'Operations'])->assertSessionHasNoErrors();
        $this->assertSame('Operations', $dept->fresh()->name);
    }

    public function test_department_with_leads_cannot_be_deleted(): void
    {
        $dept = Department::create(['name' => 'Purchasing']);
        Lead::create([
            'email' => 'a@example.com', 'send_choice' => 'office', 'mailbox_id' => Mailbox::where('key', 'office')->value('id'),
            'unsubscribe_token' => str_repeat('a', 64), 'department_id' => $dept->id,
        ]);

        $this->delete("/departments/{$dept->id}")->assertRedirect('/settings/other')
            ->assertSessionHas('error', 'Leads use this department. Rename it instead.');
        $this->assertTrue(Department::whereKey($dept->id)->exists());
    }

    public function test_settings_page_lists_departments(): void
    {
        Department::create(['name' => 'Crewing']);
        $this->get('/settings')->assertOk()->assertSee('Crewing')->assertSee('{{department}}');
    }
}
