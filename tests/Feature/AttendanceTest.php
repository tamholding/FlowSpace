<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function at(string $time): void
    {
        // 2026-12-01 is a Tuesday (a workday with the default Sun–Thu week)
        Carbon::setTestNow(Carbon::parse("2026-12-01 $time", 'Africa/Cairo'));
    }

    public function test_check_in_and_out(): void
    {
        $user = User::factory()->create(['role' => 'member']);
        Sanctum::actingAs($user);

        $this->at('09:15');
        $this->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('record.is_late', false);
        $this->postJson('/api/attendance/check-in')->assertStatus(422);

        $this->at('17:45');
        // leaving before 18:00 needs a reason
        $this->postJson('/api/attendance/check-out')->assertStatus(422)->assertJsonPath('code', 'early_reason_required')->assertJsonPath('early_minutes', 15);
        $this->postJson('/api/attendance/check-out', ['reason' => 'Doctor appointment'])->assertOk()
            ->assertJsonPath('record.worked_minutes', 510)->assertJsonPath('record.early_leave_minutes', 15)->assertJsonPath('record.early_leave_reason', 'Doctor appointment');
        $this->postJson('/api/attendance/check-out')->assertStatus(422);
    }

    public function test_check_in_after_10_30_is_marked_late(): void
    {
        $user = User::factory()->create(['role' => 'member']);
        Sanctum::actingAs($user);
        $this->at('10:45');
        $this->postJson('/api/attendance/check-in')->assertOk()
            ->assertJsonPath('record.is_late', true)->assertJsonPath('record.late_minutes', 15);
    }

    public function test_late_reminder_is_sent_once_after_10_30_only_to_people_who_have_not_checked_in(): void
    {
        $absent = User::factory()->create(['role' => 'member']);
        $present = User::factory()->create(['role' => 'member']);
        $guest = User::factory()->create(['role' => 'guest']);

        $this->at('08:50');
        AttendanceRecord::create(['user_id' => $present->id, 'work_date' => '2026-12-01', 'check_in_at' => now()]);

        $this->at('10:29');
        $this->artisan('attendance:late-reminders')->assertSuccessful();
        $this->assertSame(0, $absent->notifications()->count());

        $this->at('10:30');
        $this->artisan('attendance:late-reminders')->assertSuccessful();
        $this->assertSame(1, $absent->notifications()->count());
        $this->assertSame(0, $present->notifications()->count());
        $this->assertSame(0, $guest->notifications()->count());
        $this->assertStringContainsString('10:30', $absent->notifications()->first()->data['body']);

        $this->at('10:45');
        $this->artisan('attendance:late-reminders')->assertSuccessful();
        $this->assertSame(1, $absent->notifications()->count(), 'only one reminder per day');
    }

    public function test_no_late_reminder_on_weekend(): void
    {
        $user = User::factory()->create(['role' => 'member']);
        Carbon::setTestNow(Carbon::parse('2026-12-04 11:00', 'Africa/Cairo')); // Friday
        $this->artisan('attendance:late-reminders')->assertSuccessful();
        $this->assertSame(0, $user->notifications()->count());
    }

    public function test_end_of_day_message_at_6pm(): void
    {
        $left = User::factory()->create(['role' => 'member', 'name' => 'Omar Hassan']);
        $stillIn = User::factory()->create(['role' => 'member', 'name' => 'Nour Ali']);
        $absent = User::factory()->create(['role' => 'member']);

        $this->at('09:00');
        AttendanceRecord::create(['user_id' => $left->id, 'work_date' => '2026-12-01', 'check_in_at' => now(), 'check_out_at' => now()->addHours(8), 'worked_minutes' => 480]);
        AttendanceRecord::create(['user_id' => $stillIn->id, 'work_date' => '2026-12-01', 'check_in_at' => now()]);

        $this->at('17:59');
        $this->artisan('attendance:end-of-day')->assertSuccessful();
        $this->assertSame(0, $left->notifications()->count());

        $this->at('18:00');
        $this->artisan('attendance:end-of-day')->assertSuccessful();
        $this->artisan('attendance:end-of-day')->assertSuccessful();
        $this->assertSame(1, $left->notifications()->count());
        $this->assertSame(1, $stillIn->notifications()->count());
        $this->assertSame(0, $absent->notifications()->count());
        $this->assertStringContainsString('Omar', $left->notifications()->first()->data['body']);
        $this->assertStringContainsString('8:00', $left->notifications()->first()->data['body']);
    }

    public function test_admin_can_change_times_and_reminders_follow(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['role' => 'member']);
        Sanctum::actingAs($admin);
        $this->putJson('/api/attendance/settings', ['late_after' => '09:30', 'end_of_day' => '17:00'])->assertOk();
        $this->putJson('/api/attendance/settings', ['late_after' => '18:00', 'end_of_day' => '17:00'])->assertStatus(422);

        $this->at('09:31');
        $this->artisan('attendance:late-reminders');
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_members_cannot_see_team_report(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'member']));
        $this->getJson('/api/attendance/report')->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson('/api/attendance/report')->assertOk();
    }
}
