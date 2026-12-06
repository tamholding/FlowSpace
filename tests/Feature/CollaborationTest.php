<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CollaborationTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_login_returns_token(): void
    {
        User::factory()->create(['email' => 'a@b.co', 'password' => 'secret123']);
        $this->postJson('/api/auth/login', ['email' => 'a@b.co', 'password' => 'secret123'])->assertOk()->assertJsonStructure(['token', 'user']);
        $this->postJson('/api/auth/login', ['email' => 'a@b.co', 'password' => 'nope'])->assertStatus(422);
    }

    public function test_project_task_and_kanban_move(): void
    {
        $pm = User::factory()->create(['role' => 'project_manager']);
        Sanctum::actingAs($pm);
        $project = $this->postJson('/api/projects', ['name' => 'Atlas Mobile'])->assertSuccessful()->json();
        $this->assertSame('AMX', $project['key']);
        $this->assertNotNull(Conversation::where('project_id', $project['id'])->first(), 'project channel is created');

        $a = $this->postJson('/api/tasks', ['project_id' => $project['id'], 'title' => 'First'])->assertSuccessful()->json();
        $b = $this->postJson('/api/tasks', ['project_id' => $project['id'], 'title' => 'Second'])->assertSuccessful()->json();
        $this->assertSame('AMX-2', $b['key']);

        $this->postJson('/api/tasks/move', ['task_id' => $b['id'], 'status' => 'in_progress', 'ordered_ids' => [$b['id']]])->assertOk()->assertJsonPath('status', 'in_progress');
        $this->postJson('/api/tasks/move', ['task_id' => $a['id'], 'status' => 'done', 'ordered_ids' => [$a['id']]])->assertOk();
        $this->assertNotNull(Task::find($a['id'])->completed_at);
    }

    public function test_non_members_cannot_see_project(): void
    {
        $owner = User::factory()->create(['role' => 'project_manager']);
        $project = Project::create(['name' => 'Secret', 'key' => 'SEC', 'manager_id' => $owner->id]);
        $project->members()->attach($owner->id);
        Sanctum::actingAs(User::factory()->create(['role' => 'member']));
        $this->getJson("/api/projects/{$project->id}")->assertForbidden();
    }

    public function test_chat_send_react_edit_delete_and_read(): void
    {
        $a = User::factory()->create(['role' => 'member', 'name' => 'Sara Adel']);
        $b = User::factory()->create(['role' => 'member', 'name' => 'Karim Fathy']);
        Sanctum::actingAs($a);
        $conv = $this->postJson('/api/conversations/direct', ['user_ids' => [$b->id]])->assertSuccessful()->json();

        $msg = $this->postJson("/api/conversations/{$conv['id']}/messages", ['body' => 'Hi @Karim'])->assertSuccessful()->json();
        $this->assertSame(1, $b->notifications()->count());

        $this->postJson("/api/messages/{$msg['id']}/reactions", ['emoji' => '👍'])->assertOk()->assertJsonPath('reactions.0.emoji', '👍');
        $this->patchJson("/api/messages/{$msg['id']}", ['body' => 'Hi @Karim!'])->assertOk()->assertJsonPath('body', 'Hi @Karim!');

        Sanctum::actingAs($b);
        $this->patchJson("/api/messages/{$msg['id']}", ['body' => 'hacked'])->assertForbidden();
        $this->postJson("/api/conversations/{$conv['id']}/read")->assertSuccessful();
        $this->getJson('/api/conversations')->assertOk()->assertJsonPath('0.unread', 0);

        Sanctum::actingAs($a);
        $this->deleteJson("/api/messages/{$msg['id']}")->assertSuccessful();

        Sanctum::actingAs(User::factory()->create(['role' => 'member']));
        $this->getJson("/api/conversations/{$conv['id']}/messages")->assertForbidden();
    }
}
