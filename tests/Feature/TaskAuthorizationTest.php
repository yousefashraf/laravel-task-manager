<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Http\Middleware\CheckClientCredentials;
use Laravel\Passport\Passport;
use Tests\TestCase;

class TaskAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $assignee;

    private User $otherUser;

    protected function setUp(): void
    {
        parent::setUp();

        // Passport needs a key pair to boot, so use a throwaway one
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $privateKey);
        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($key)['key'],
        ]);

        // Passport::actingAs() fakes the user, not a signed token, so skip the raw token check.
        // The auth:api middleware and the policies still run.
        $this->withoutMiddleware(CheckClientCredentials::class);

        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->manager = User::factory()->create()->assignRole(RoleName::MANAGER);
        $this->assignee = User::factory()->create()->assignRole(RoleName::USER);
        $this->otherUser = User::factory()->create()->assignRole(RoleName::USER);
    }

    private function task(array $attributes = []): Task
    {
        return Task::create($attributes + [
            'title' => 'Write report',
            'status' => 'pending',
            'user_id' => $this->assignee->id,
            'created_by' => $this->manager->id,
        ]);
    }

    public function test_guests_cannot_assign_tasks(): void
    {
        $task = $this->task();

        $this->postJson("/api/tasks/{$task->id}/assign", ['assigned_user_id' => $this->otherUser->id])
            ->assertUnauthorized();
    }

    public function test_managers_can_assign_tasks(): void
    {
        $task = $this->task();
        Passport::actingAs($this->manager);

        $this->postJson("/api/tasks/{$task->id}/assign", ['assigned_user_id' => $this->otherUser->id])
            ->assertOk();

        $this->assertSame($this->otherUser->id, $task->fresh()->user_id);
    }

    public function test_regular_users_cannot_assign_tasks(): void
    {
        $task = $this->task();
        Passport::actingAs($this->otherUser);

        $this->postJson("/api/tasks/{$task->id}/assign", ['assigned_user_id' => $this->otherUser->id])
            ->assertForbidden();

        $this->assertSame($this->assignee->id, $task->fresh()->user_id);
    }

    public function test_assigning_returns_404_for_a_missing_user_or_task(): void
    {
        $task = $this->task();
        Passport::actingAs($this->manager);

        $this->postJson("/api/tasks/{$task->id}/assign", ['assigned_user_id' => 9999])->assertNotFound();
        $this->postJson('/api/tasks/9999/assign', ['assigned_user_id' => $this->otherUser->id])->assertNotFound();
    }

    public function test_assignees_and_managers_can_view_a_task(): void
    {
        $task = $this->task();

        foreach ([$this->assignee, $this->manager] as $user) {
            Passport::actingAs($user);
            $this->getJson("/api/tasks/{$task->id}")->assertOk()->assertJsonPath('id', $task->id);
        }
    }

    public function test_other_users_cannot_view_a_task(): void
    {
        $task = $this->task();
        Passport::actingAs($this->otherUser);

        $this->getJson("/api/tasks/{$task->id}")->assertForbidden();
    }

    public function test_assignees_and_managers_can_update_the_status(): void
    {
        foreach ([$this->assignee, $this->manager] as $user) {
            $task = $this->task();
            Passport::actingAs($user);

            $this->patchJson("/api/tasks/{$task->id}/status", ['status' => 'completed'])->assertOk();

            $this->assertSame('completed', $task->fresh()->status);
        }
    }

    public function test_other_users_cannot_update_the_status(): void
    {
        $task = $this->task();
        Passport::actingAs($this->otherUser);

        $this->patchJson("/api/tasks/{$task->id}/status", ['status' => 'completed'])->assertForbidden();

        $this->assertSame('pending', $task->fresh()->status);
    }

    public function test_a_task_cannot_be_completed_before_its_dependencies(): void
    {
        $task = $this->task();
        $task->dependencies()->attach($this->task(['title' => 'Collect data']));
        Passport::actingAs($this->assignee);

        $this->patchJson("/api/tasks/{$task->id}/status", ['status' => 'completed'])->assertStatus(400);

        $this->assertSame('pending', $task->fresh()->status);
    }

    public function test_managers_can_list_all_tasks(): void
    {
        $this->task();
        $this->task(['user_id' => $this->otherUser->id]);
        Passport::actingAs($this->manager);

        $this->getJson('/api/tasks')->assertOk()->assertJsonCount(2);
    }

    public function test_regular_users_only_list_their_own_tasks(): void
    {
        $own = $this->task();
        $this->task(['user_id' => $this->otherUser->id]);
        $this->task(['user_id' => null]);
        Passport::actingAs($this->assignee);

        $this->getJson('/api/tasks')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $own->id);
    }

    public function test_regular_users_cannot_list_other_users_tasks_with_a_filter(): void
    {
        $this->task(['user_id' => $this->otherUser->id]);
        Passport::actingAs($this->assignee);

        $this->getJson("/api/tasks?assigned_user={$this->otherUser->id}")->assertOk()->assertJsonCount(0);
    }

    public function test_regular_users_cannot_create_or_edit_tasks(): void
    {
        $task = $this->task();
        $dependency = $this->task(['title' => 'Collect data']);
        Passport::actingAs($this->assignee);

        $this->postJson('/api/tasks', ['title' => 'New'])->assertForbidden();
        $this->putJson("/api/tasks/{$task->id}", ['title' => 'Changed'])->assertForbidden();
        $this->postJson("/api/tasks/{$task->id}/dependencies", ['dependency_id' => $dependency->id])->assertForbidden();
        $this->deleteJson("/api/tasks/{$task->id}/dependencies", ['dependency_id' => $dependency->id])->assertForbidden();
    }

    public function test_managers_can_create_a_task_with_only_a_title(): void
    {
        Passport::actingAs($this->manager);

        $this->postJson('/api/tasks', ['title' => 'New task'])->assertCreated();

        $this->assertDatabaseHas('tasks', [
            'title' => 'New task',
            'user_id' => null,
            'created_by' => $this->manager->id,
        ]);
    }

    public function test_managers_can_reassign_a_task_when_updating_it(): void
    {
        $task = $this->task();
        Passport::actingAs($this->manager);

        $this->putJson("/api/tasks/{$task->id}", ['title' => 'Changed', 'assigned_user_id' => $this->otherUser->id])
            ->assertOk();

        $this->assertSame('Changed', $task->fresh()->title);
        $this->assertSame($this->otherUser->id, $task->fresh()->user_id);
    }
}
