<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MemberAccessTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function project(string $key, User ...$members): Project
    {
        $p = Project::create(['name' => "Project $key", 'key' => $key, 'manager_id' => $members[0]->id]);
        $p->forceFill(['task_counter' => 1])->save();
        $p->members()->attach(collect($members)->pluck('id'));
        return $p;
    }

    public function test_admin_adds_member_directly_without_any_email_or_notification(): void
    {
        Mail::fake();
        Notification::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $p = $this->project('ALP', $admin);
        Sanctum::actingAs($admin);
        $this->postJson('/api/users', ['name' => 'Mona Samir', 'email' => 'mona@co.test', 'password' => 'secret123', 'role' => 'member', 'project_ids' => [$p->id]])
            ->assertCreated()->assertJsonPath('role', 'member');

        $mona = User::where('email', 'mona@co.test')->firstOrFail();
        $this->assertTrue($p->hasMember($mona));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
        $this->assertDatabaseCount('invitations', 0);
        $this->assertSame(0, $mona->notifications()->count());

        $this->postJson('/api/auth/login', ['email' => 'mona@co.test', 'password' => 'secret123'])->assertOk();
    }

    public function test_members_cannot_add_people_and_public_signup_is_closed(): void
    {
        User::factory()->create(['role' => 'owner']);
        $this->postJson('/api/auth/register', ['name' => 'X', 'email' => 'x@co.test', 'password' => 'secret123'])->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'member']));
        $this->postJson('/api/users', ['name' => 'Y', 'email' => 'y@co.test', 'password' => 'secret123', 'role' => 'member'])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'y@co.test']);
    }

    public function test_member_only_sees_their_own_projects_tasks_and_data(): void
    {
        $pm = User::factory()->create(['role' => 'project_manager']);
        $member = User::factory()->create(['role' => 'member']);
        $mine = $this->project('MIN', $pm, $member);
        $other = $this->project('OTH', $pm);
        $t1 = Task::create(['project_id' => $mine->id, 'number' => 1, 'title' => 'Visible', 'assignee_id' => $pm->id, 'created_by' => $pm->id]);
        $t2 = Task::create(['project_id' => $other->id, 'number' => 1, 'title' => 'Hidden', 'assignee_id' => $pm->id, 'created_by' => $pm->id]);

        Sanctum::actingAs($member);
        $this->assertSame([$mine->id], collect($this->getJson('/api/projects')->assertOk()->json())->pluck('id')->all());
        $this->assertSame([$mine->id], collect($this->getJson('/api/bootstrap')->json('projects'))->pluck('id')->all());
        $this->assertSame([$t1->id], collect($this->getJson('/api/tasks')->json())->pluck('id')->all());
        $this->getJson("/api/projects/{$other->id}")->assertForbidden();
        $this->getJson("/api/tasks/{$t2->id}")->assertForbidden();
        $this->getJson("/api/tasks?project_id={$other->id}")->assertForbidden();
        $this->assertSame(['Visible'], collect($this->getJson('/api/search?q=i')->json('tasks'))->pluck('title')->all());

        // someone else's profile only shows work from shared projects, and no workload
        $profile = $this->getJson("/api/users/{$pm->id}")->assertOk();
        $this->assertSame([$t1->id], collect($profile->json('tasks'))->pluck('id')->all());
        $this->assertNull($profile->json('workload'));
        $this->assertSame(1, $profile->json('stats.projects'));

        // team admin areas are closed
        $users = collect($this->getJson('/api/users')->json());
        $this->assertArrayNotHasKey('workload', $users->firstWhere('id', $pm->id));
        $this->assertArrayHasKey('workload', $users->firstWhere('id', $member->id));
        $this->getJson('/api/permissions')->assertForbidden();
        $this->getJson('/api/attendance/report')->assertForbidden();
        $this->getJson("/api/attendance/users/{$pm->id}")->assertForbidden();
        $this->putJson('/api/workspace', ['name' => 'Hacked'])->assertForbidden();
        $this->putJson("/api/users/{$pm->id}/role", ['role' => 'guest'])->assertForbidden();

        // can't delete a task someone else created
        $this->deleteJson("/api/tasks/{$t1->id}")->assertForbidden();
        $own = $this->postJson('/api/tasks', ['project_id' => $mine->id, 'title' => 'My own'])->assertSuccessful()->json();
        $this->deleteJson("/api/tasks/{$own['id']}")->assertNoContent();
    }
}
