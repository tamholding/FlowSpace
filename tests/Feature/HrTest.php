<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Holiday;
use App\Models\Payslip;
use App\Models\User;
use App\Services\Attendance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HrTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function at(string $when): void
    {
        Carbon::setTestNow(Carbon::parse($when, 'Africa/Cairo'));
    }

    public function test_check_in_and_out_only_inside_the_office(): void
    {
        $hr = User::factory()->create(['role' => 'hr']);
        $member = User::factory()->create(['role' => 'member']);
        Sanctum::actingAs($member);
        $this->putJson('/api/attendance/settings', ['geofence_enabled' => true, 'office_lat' => 30.0444, 'office_lng' => 31.2357])->assertForbidden();

        Sanctum::actingAs($hr);
        $this->putJson('/api/attendance/settings', ['geofence_enabled' => true, 'office_lat' => 30.0444, 'office_lng' => 31.2357, 'office_radius' => 100])->assertOk();

        $this->at('2026-12-01 09:00');
        Sanctum::actingAs($member);
        $this->postJson('/api/attendance/check-in')->assertStatus(422);
        $this->postJson('/api/attendance/check-in', ['lat' => 30.0600, 'lng' => 31.2500, 'accuracy' => 20])->assertStatus(422);
        $this->postJson('/api/attendance/check-in', ['lat' => 30.0446, 'lng' => 31.2359, 'accuracy' => 15])->assertOk()->assertJsonPath('record.check_in_distance', 29);
        $this->at('2026-12-01 18:05');
        $this->postJson('/api/attendance/check-out', ['lat' => 31.2, 'lng' => 29.9])->assertStatus(422); // Alexandria
        $this->postJson('/api/attendance/check-out', ['lat' => 30.0444, 'lng' => 31.2357])->assertOk();
        // everyone sees that the check is on, but not the office coordinates
        $this->assertTrue($this->getJson('/api/attendance/today')->json('settings.geofence_enabled'));
        $this->assertNull($this->getJson('/api/attendance/today')->json('settings.office_lat'));
    }

    public function test_holidays_skip_reminders_and_absence(): void
    {
        $hr = User::factory()->create(['role' => 'hr']);
        $member = User::factory()->create(['role' => 'member', 'created_at' => '2026-11-01 09:00:00']);
        Sanctum::actingAs($member);
        $this->postJson('/api/attendance/holidays', ['name' => 'X', 'from' => '2026-12-01'])->assertForbidden();

        Sanctum::actingAs($hr);
        $this->postJson('/api/attendance/holidays', ['name' => 'Company day off', 'from' => '2026-12-01', 'to' => '2026-12-02'])->assertOk()->assertJsonCount(2);
        $this->at('2026-12-01 11:00');
        $this->assertSame(0, Attendance::sendLateReminders());
        $this->at('2026-12-03 19:00');
        Sanctum::actingAs($member);
        $sum = $this->getJson('/api/attendance/me?month=2026-12')->json('summary');
        $this->assertSame(1, $sum['workdays']); // Dec 1–2 are holidays, Dec 3 is a workday
        $this->assertSame(1, $sum['absent']);
        $this->assertCount(2, $this->getJson('/api/attendance/holidays?year=2026')->json());
    }

    public function test_early_leave_reason_reaches_hr_and_hr_notes_reach_the_person(): void
    {
        $hr = User::factory()->create(['role' => 'hr', 'name' => 'Rana HR']);
        $member = User::factory()->create(['role' => 'member', 'name' => 'Omar Said']);
        $other = User::factory()->create(['role' => 'member', 'name' => 'Laila Nabil']);
        Sanctum::actingAs($member);
        $this->at('2026-12-01 09:00');
        $this->postJson('/api/attendance/check-in')->assertOk();
        $this->at('2026-12-01 16:00');
        $this->postJson('/api/attendance/check-out', ['reason' => 'Family emergency'])->assertOk();
        $this->assertSame('Family emergency', $hr->notifications()->first()->data['body']);
        $this->postJson("/api/hr/users/{$other->id}/notes", ['body' => 'x'])->assertForbidden();
        $this->getJson('/api/hr/people')->assertForbidden();

        Sanctum::actingAs($hr);
        $people = $this->getJson('/api/hr/people?month=2026-12&q=omar')->assertOk();
        $this->assertCount(1, $people->json('rows'));
        $this->assertSame(120, $people->json('rows.0.summary.early_leave_minutes'));
        $detail = $this->getJson("/api/attendance/users/{$member->id}?month=2026-12")->assertOk();
        $this->assertSame('Family emergency', $detail->json('records.0.early_leave_reason'));

        $this->postJson("/api/hr/users/{$member->id}/notes", ['body' => 'Please tell me earlier next time.'])->assertSuccessful();
        $this->assertSame(1, $member->notifications()->count());
        Sanctum::actingAs($member);
        $this->assertSame('Please tell me earlier next time.', $this->getJson('/api/attendance/me?month=2026-12')->json('notes.0.body'));
    }

    public function test_salary_with_late_deductions_and_pay_button_emails_people(): void
    {
        config(['mail.default' => 'array']);
        $hr = User::factory()->create(['role' => 'hr']);
        $member = User::factory()->create(['role' => 'member', 'name' => 'Omar Said', 'email' => 'omar@co.test', 'created_at' => '2026-11-01 09:00:00']);

        // one late day (60 min), one early leave (30 min); the rest of December absent unless recorded
        AttendanceRecord::create(['user_id' => $member->id, 'work_date' => '2026-12-01', 'check_in_at' => '2026-12-01 11:30:00', 'check_out_at' => '2026-12-01 18:00:00', 'is_late' => true, 'late_minutes' => 60, 'worked_minutes' => 390]);
        AttendanceRecord::create(['user_id' => $member->id, 'work_date' => '2026-12-02', 'check_in_at' => '2026-12-02 10:00:00', 'check_out_at' => '2026-12-02 17:30:00', 'early_leave_minutes' => 30, 'early_leave_reason' => 'x', 'worked_minutes' => 450]);
        $this->at('2027-01-05 10:00');

        Sanctum::actingAs($member);
        $this->getJson('/api/hr/payroll?month=2026-12')->assertForbidden();
        $this->putJson("/api/hr/users/{$member->id}/salary", ['salary' => 99999])->assertForbidden();
        $this->assertArrayNotHasKey('salary', collect($this->getJson('/api/users')->json())->firstWhere('id', $member->id));

        Sanctum::actingAs($hr);
        $this->putJson('/api/attendance/settings', ['deduct_absence' => false])->assertOk();
        $this->putJson("/api/hr/users/{$member->id}/salary", ['salary' => 15000])->assertOk();
        $row = collect($this->getJson('/api/hr/payroll?month=2026-12')->assertOk()->json('rows'))->firstWhere('user.id', $member->id);
        $days = $row['summary']['workdays_in_month'];
        $perMinute = 15000 / $days / 450; // 10:30 → 18:00 = 450 minutes a day
        $this->assertEqualsWithDelta(round(60 * $perMinute, 2), $row['pay']['late_deduction'], 0.01);
        $this->assertEqualsWithDelta(round(30 * $perMinute, 2), $row['pay']['early_deduction'], 0.01);
        $this->assertEqualsWithDelta(15000 - $row['pay']['late_deduction'] - $row['pay']['early_deduction'], $row['pay']['net_salary'], 0.01);
        $this->assertSame(60, $row['summary']['late_minutes']);
        $this->assertSame(840, $row['summary']['worked_minutes']);

        $res = $this->postJson('/api/hr/payroll/pay', ['month' => '2026-12', 'user_ids' => [$member->id]])->assertOk();
        $this->assertSame('paid', $res->json('results.0.status'));
        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertSame('omar@co.test', $sent[0]->getOriginalMessage()->getTo()[0]->getAddress());
        $this->assertStringContainsString(number_format($row['pay']['net_salary'], 2), $sent[0]->getOriginalMessage()->getHtmlBody());
        $this->assertSame(1, $member->notifications()->count());
        $this->assertSame('already_paid', $this->postJson('/api/hr/payroll/pay', ['month' => '2026-12', 'user_ids' => [$member->id]])->json('results.0.status'));
        $this->assertSame(1, Payslip::count());

        Sanctum::actingAs($member);
        $this->assertCount(1, $this->getJson('/api/attendance/me?month=2026-12')->json('payslips'));
    }
}
