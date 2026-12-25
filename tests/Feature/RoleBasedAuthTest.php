<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Workflow: guest -> register/login -> role dashboard -> role middleware
 * guards employees/tasks -> employee sees only own tasks -> logout.
 */
class RoleBasedAuthTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $roleName, array $attributes = []): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);

        $user = User::create([
            'name' => ucfirst($roleName).' User',
            'email' => str_replace(' ', '-', $roleName).'@example.com',
            'password' => Hash::make('secret-password'),
            'role_id' => $role->id,
            ...$attributes,
        ]);

        Employee::create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'name' => $user->name,
            'email' => $user->email,
        ]);

        return $user;
    }

    public function test_guest_is_redirected_to_login_from_home_and_dashboards(): void
    {
        $this->get('/')->assertRedirect(route('manual.login.form'));
        $this->get('/dashboard/admin')->assertRedirect(route('manual.login.form'));
        $this->get('/employees')->assertRedirect(route('manual.login.form'));
        $this->get('/my-tasks')->assertRedirect(route('manual.login.form'));
    }

    public function test_registration_creates_employee_account_and_opens_employee_dashboard(): void
    {
        Role::create(['name' => 'employee']);

        $this->post('/register', [
            'name' => 'New Employee',
            'email' => 'new@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ])->assertRedirect(route('dashboard.employee'));

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'new@example.com']);
        $this->assertDatabaseHas('employees', ['email' => 'new@example.com']);
        $this->assertSame('employee', User::where('email', 'new@example.com')->first()->role->name);
    }

    public function test_registration_rejects_duplicate_email_and_short_password(): void
    {
        $this->makeUser('employee');

        $this->post('/register', [
            'name' => 'Copy',
            'email' => 'employee@example.com',
            'password' => '123',
            'password_confirmation' => '123',
        ])->assertSessionHasErrors(['email', 'password']);

        $this->assertGuest();
    }

    public function test_each_role_is_redirected_to_its_own_dashboard_after_login(): void
    {
        foreach (['admin' => 'dashboard.admin', 'hr manager' => 'dashboard.hr', 'employee' => 'dashboard.employee'] as $role => $route) {
            $user = $this->makeUser($role);

            $this->post('/login', ['email' => $user->email, 'password' => 'secret-password'])
                ->assertRedirect(route($route));

            $this->assertAuthenticatedAs($user);
            $this->post('/logout')->assertRedirect(route('manual.login.form'));
            $this->assertGuest();
        }
    }

    public function test_login_rejects_wrong_password(): void
    {
        $user = $this->makeUser('admin');

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_home_redirects_logged_in_user_to_role_dashboard(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->get('/')->assertRedirect(route('dashboard.admin'));
    }

    public function test_employee_cannot_open_admin_hr_or_management_pages(): void
    {
        $employee = $this->makeUser('employee');

        $this->actingAs($employee)->get('/dashboard/admin')->assertForbidden();
        $this->actingAs($employee)->get('/dashboard/hr')->assertForbidden();
        $this->actingAs($employee)->get('/employees')->assertForbidden();
        $this->actingAs($employee)->get('/tasks')->assertForbidden();
        $this->actingAs($employee)->get('/dashboard/employee')->assertOk();
        $this->actingAs($employee)->get('/my-profile')->assertOk();
    }

    public function test_admin_and_hr_can_list_employees_and_tasks(): void
    {
        $admin = $this->makeUser('admin');
        $hr = $this->makeUser('hr manager');
        $employee = $this->makeUser('employee');
        Task::create(['title' => 'Prepare report', 'status' => 'pending', 'assigned_to' => $employee->id]);

        foreach ([$admin, $hr] as $manager) {
            $this->actingAs($manager)->get('/employees')->assertOk()->assertSee($employee->name);
            $this->actingAs($manager)->get('/tasks')->assertOk()->assertSee('Prepare report');
        }
    }

    public function test_hr_employee_list_only_shows_employees(): void
    {
        $this->makeUser('admin');
        $hr = $this->makeUser('hr manager');
        $employee = $this->makeUser('employee');

        $this->actingAs($hr)->get('/employees')
            ->assertOk()
            ->assertSee($employee->email)
            ->assertDontSee('admin@example.com');
    }

    public function test_admin_can_create_employee_and_assign_task(): void
    {
        $admin = $this->makeUser('admin');
        $employeeRole = Role::firstOrCreate(['name' => 'employee']);

        $this->actingAs($admin)->post('/employees', [
            'name' => 'Created Employee',
            'email' => 'created@example.com',
            'phone' => '01700000000',
            'role_id' => $employeeRole->id,
        ])->assertRedirect(route('employees.index'));

        $created = User::where('email', 'created@example.com')->first();
        $this->assertNotNull($created);
        $this->assertDatabaseHas('employees', ['user_id' => $created->id]);

        $this->actingAs($admin)->post('/tasks', [
            'title' => 'Finish onboarding',
            'description' => 'Documents and setup',
            'status' => 'pending',
            'due_date' => now()->addDay()->toDateString(),
            'assigned_to' => $created->id,
        ])->assertRedirect(route('tasks.index'));

        $this->assertDatabaseHas('tasks', ['title' => 'Finish onboarding', 'assigned_to' => $created->id]);
    }

    public function test_task_creation_validates_status_and_assignee(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->post('/tasks', [
            'title' => 'Bad task',
            'status' => 'unknown',
            'assigned_to' => 9999,
        ])->assertSessionHasErrors(['status', 'assigned_to']);

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_employee_my_tasks_only_shows_own_tasks(): void
    {
        $employee = $this->makeUser('employee');
        $other = $this->makeUser('employee', ['email' => 'other@example.com']);
        Task::create(['title' => 'My own task', 'status' => 'pending', 'assigned_to' => $employee->id]);
        Task::create(['title' => 'Someone else task', 'status' => 'pending', 'assigned_to' => $other->id]);

        $this->actingAs($employee)->get('/my-tasks')
            ->assertOk()
            ->assertSee('My own task')
            ->assertDontSee('Someone else task');
    }

    public function test_role_permissions_are_checked_through_the_role(): void
    {
        $hr = $this->makeUser('hr manager');
        $permission = Permission::create(['name' => 'view employees']);
        $hr->role->permissions()->attach($permission);

        $this->assertTrue($hr->fresh()->hasRole('hr manager'));
        $this->assertTrue($hr->fresh()->hasPermission('view employees'));
        $this->assertFalse($hr->fresh()->hasPermission('delete everything'));

        $admin = $this->makeUser('admin');
        $this->assertTrue($admin->hasPermission('anything'));
    }
}
