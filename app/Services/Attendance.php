<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Holiday;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\WorkspaceSetting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class Attendance
{
    /** Cached per request (the container is fresh for every request and test). */
    public static function settings(): array
    {
        if (app()->bound('attendance.settings')) {
            return app('attendance.settings');
        }
        $s = static::loadSettings();
        app()->instance('attendance.settings', $s);
        return $s;
    }

    public static function forgetSettings(): void
    {
        app()->forgetInstance('attendance.settings');
    }

    private static function loadSettings(): array
    {
        return [
            'late_after' => WorkspaceSetting::get('attendance.late_after', config('attendance.late_after')),
            'end_of_day' => WorkspaceSetting::get('attendance.end_of_day', config('attendance.end_of_day')),
            'workdays' => WorkspaceSetting::get('attendance.workdays', config('attendance.workdays')),
            'locale' => WorkspaceSetting::get('attendance.locale', config('attendance.locale')),
            'timezone' => config('app.timezone'),
            // office location check
            'geofence_enabled' => (bool) WorkspaceSetting::get('attendance.geofence_enabled', false),
            'office_lat' => WorkspaceSetting::get('attendance.office_lat'),
            'office_lng' => WorkspaceSetting::get('attendance.office_lng'),
            'office_radius' => (int) WorkspaceSetting::get('attendance.office_radius', 150),
            // payroll
            'currency' => WorkspaceSetting::get('attendance.currency', 'EGP'),
            'late_multiplier' => (float) WorkspaceSetting::get('attendance.late_multiplier', 1),
            'early_multiplier' => (float) WorkspaceSetting::get('attendance.early_multiplier', 1),
            'deduct_absence' => (bool) WorkspaceSetting::get('attendance.deduct_absence', true),
        ];
    }

    /** Settings everyone may see (no payroll rules, office coordinates rounded off). */
    public static function publicSettings(): array
    {
        $s = static::settings();
        return array_intersect_key($s, array_flip(['late_after', 'end_of_day', 'workdays', 'locale', 'timezone', 'geofence_enabled', 'office_radius']));
    }

    /** Dates (Y-m-d => name) of company holidays between two days. */
    public static function holidays(CarbonInterface $from, CarbonInterface $to): array
    {
        return Holiday::whereBetween('date', [$from->toDateString(), $to->toDateString()])->get()
            ->mapWithKeys(fn ($h) => [$h->date->toDateString() => $h->name])->all();
    }

    public static function holidayOn(?CarbonInterface $day = null): ?string
    {
        return Holiday::whereDate('date', ($day ?? now())->toDateString())->value('name');
    }

    /** A work week day that is not a company holiday. Pass $holidays (from holidays()) when looping over many days. */
    public static function isWorkday(?CarbonInterface $day = null, ?array $holidays = null): bool
    {
        $day ??= now();
        if (! in_array($day->dayOfWeek, array_map('intval', static::settings()['workdays']), true)) {
            return false;
        }
        return $holidays === null ? static::holidayOn($day) === null : ! isset($holidays[$day->toDateString()]);
    }

    /** Minutes in a full workday: from the check-in time to the end of day. */
    public static function dailyMinutes(): int
    {
        $s = static::settings();
        return max(60, (int) static::at($s['late_after'])->diffInMinutes(static::at($s['end_of_day'])));
    }

    /** Great-circle distance in meters. */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return (int) round(2 * $r * asin(min(1, sqrt($a))));
    }

    /**
     * When the office check is on, the person must send their location and be inside the radius
     * (GPS accuracy is forgiven up to 50 m). Returns [lat, lng, distance] to store.
     */
    public static function checkLocation(?float $lat, ?float $lng, ?float $accuracy): array
    {
        $s = static::settings();
        if (! $s['geofence_enabled'] || $s['office_lat'] === null || $s['office_lng'] === null) {
            return [$lat, $lng, null];
        }
        app()->setLocale($s['locale']);
        if ($lat === null || $lng === null) {
            abort(422, __('attendance.location_required'));
        }
        $d = static::distance($lat, $lng, (float) $s['office_lat'], (float) $s['office_lng']);
        if ($d > $s['office_radius'] + min(50, max(0, (float) $accuracy))) {
            abort(422, __('attendance.outside_office', ['distance' => $d, 'radius' => $s['office_radius']]));
        }
        return [$lat, $lng, $d];
    }

    /** People who may manage attendance (they get early-leave alerts). */
    public static function hrPeople()
    {
        $roles = RolePermission::where('permission', 'manage_attendance')->where('allowed', true)->pluck('role')->push('owner')->unique();
        return User::where('is_active', true)->whereIn('role', $roles)->get();
    }

    public static function at(string $hhmm, ?CarbonInterface $day = null): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        return Carbon::parse(($day ?? now())->toDateString())->setTime($h, $m);
    }

    public static function today(User $user): ?AttendanceRecord
    {
        return AttendanceRecord::where('user_id', $user->id)->whereDate('work_date', now()->toDateString())->first();
    }

    public static function checkIn(User $user, ?string $ip = null, ?string $note = null, array $loc = []): AttendanceRecord
    {
        $now = now();
        $record = AttendanceRecord::firstOrNew(['user_id' => $user->id, 'work_date' => $now->toDateString()]);
        if ($record->check_in_at) {
            app()->setLocale(static::settings()['locale']);
            abort(422, __('attendance.already_in', ['time' => $record->check_in_at->format('H:i')]));
        }
        [$lat, $lng, $dist] = static::checkLocation($loc['lat'] ?? null, $loc['lng'] ?? null, $loc['accuracy'] ?? null);
        $lateAt = static::at(static::settings()['late_after'], $now);
        $late = $now->gt($lateAt) && static::isWorkday($now);
        $record->fill([
            'check_in_lat' => $lat, 'check_in_lng' => $lng, 'check_in_distance' => $dist,
            'check_in_at' => $now,
            'check_in_ip' => $ip,
            'note' => $note,
            'is_late' => $late,
            'late_minutes' => $late ? (int) $lateAt->diffInMinutes($now) : 0,
        ])->save();
        Realtime::emit('workspace', 'attendance.updated', ['user_id' => $user->id, 'state' => 'in']);
        return $record;
    }

    public static function checkOut(User $user, ?string $ip = null, array $loc = [], ?string $reason = null): AttendanceRecord
    {
        $record = static::today($user);
        if (! $record || ! $record->check_in_at) {
            app()->setLocale(static::settings()['locale']);
            abort(422, __('attendance.check_in_first'));
        }
        if ($record->check_out_at) {
            app()->setLocale(static::settings()['locale']);
            abort(422, __('attendance.already_out', ['time' => $record->check_out_at->format('H:i')]));
        }
        [$lat, $lng, $dist] = static::checkLocation($loc['lat'] ?? null, $loc['lng'] ?? null, $loc['accuracy'] ?? null);
        $now = now();
        $s = static::settings();
        $eod = static::at($s['end_of_day'], $now);
        $early = static::isWorkday($now) && $now->lt($eod) ? (int) $now->diffInMinutes($eod) : 0;
        $reason = trim((string) $reason);
        if ($early > 0 && $reason === '') {
            app()->setLocale($s['locale']);
            abort(response()->json(['message' => __('attendance.early_reason_required', ['time' => $s['end_of_day']]), 'code' => 'early_reason_required', 'early_minutes' => $early], 422));
        }
        $record->update([
            'check_out_at' => $now,
            'check_out_ip' => $ip,
            'check_out_lat' => $lat, 'check_out_lng' => $lng, 'check_out_distance' => $dist,
            'worked_minutes' => (int) $record->check_in_at->diffInMinutes($now),
            'early_leave_minutes' => $early,
            'early_leave_reason' => $early > 0 ? $reason : null,
        ]);
        if ($early > 0) {
            app()->setLocale($s['locale']);
            Notifier::send(static::hrPeople(), 'attendance', __('attendance.early_leave_title', ['name' => $user->name, 'minutes' => $early]), $reason, '/attendance/people?user='.$user->id, $user, ['kind' => 'early_leave']);
        }
        Realtime::emit('workspace', 'attendance.updated', ['user_id' => $user->id, 'state' => 'out']);
        return $record;
    }

    public static function hours(int $minutes): string
    {
        return sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** Users the attendance rules apply to: active, non-guest members. */
    public static function staff()
    {
        return User::where('is_active', true)->where('role', '!=', 'guest')->get();
    }

    /** Sends "you're late" notifications. Safe to run every minute: each person is notified once a day. */
    public static function sendLateReminders(): int
    {
        $s = static::settings();
        $now = now();
        if (! static::isWorkday($now) || $now->lt(static::at($s['late_after'], $now))) {
            return 0;
        }
        $sent = 0;
        foreach (static::staff() as $user) {
            $record = AttendanceRecord::firstOrNew(['user_id' => $user->id, 'work_date' => $now->toDateString()]);
            if ($record->check_in_at || $record->late_notified_at) {
                continue;
            }
            $record->late_notified_at = $now;
            $record->save();
            app()->setLocale($s['locale']);
            Notifier::send($user, 'attendance', __('attendance.late_title'), __('attendance.late_body', ['name' => explode(' ', $user->name)[0], 'time' => $s['late_after']]), '/attendance', null, ['kind' => 'late']);
            $sent++;
        }
        return $sent;
    }

    /** Sends the friendly end-of-day message to everyone who came in today. Once per person per day. */
    public static function sendEndOfDay(): int
    {
        $s = static::settings();
        $now = now();
        if (! static::isWorkday($now) || $now->lt(static::at($s['end_of_day'], $now))) {
            return 0;
        }
        $sent = 0;
        $records = AttendanceRecord::with('user')->whereDate('work_date', $now->toDateString())
            ->whereNotNull('check_in_at')->whereNull('end_of_day_notified_at')->get();
        app()->setLocale($s['locale']);
        foreach ($records as $record) {
            if (! $record->user?->is_active) {
                continue;
            }
            $first = explode(' ', $record->user->name)[0];
            $body = $record->check_out_at
                ? __('attendance.eod_body_checked_out', ['name' => $first, 'hours' => static::hours($record->worked_minutes)])
                : __('attendance.eod_body_open', ['name' => $first, 'time' => $s['end_of_day']]);
            $record->update(['end_of_day_notified_at' => $now]);
            Notifier::send($record->user, 'attendance', __('attendance.eod_title'), $body, '/attendance', null, ['kind' => 'end_of_day']);
            $sent++;
        }
        return $sent;
    }

    /**
     * Attendance totals for one person and one month (counted up to today for the current month).
     */
    public static function monthSummary(User $user, Carbon $start, $records = null, ?array $holidays = null): array
    {
        $end = $start->copy()->endOfMonth();
        $holidays ??= static::holidays($start, $end);
        $records ??= AttendanceRecord::where('user_id', $user->id)->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])->get();
        $present = $records->whereNotNull('check_in_at');
        $presentDates = $present->map(fn ($r) => $r->work_date->toDateString())->all();
        $workdaysInMonth = 0;
        $workdaysSoFar = 0;
        $absent = 0;
        $today = now()->toDateString();
        $s = static::settings();
        // nobody is absent before they joined (or before their first recorded day, for imported history)
        $joined = collect([$user->created_at?->toDateString(), $present->min(fn ($r) => $r->work_date->toDateString())])->filter()->min();
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            if (! static::isWorkday($d, $holidays)) continue;
            $workdaysInMonth++;
            $ds = $d->toDateString();
            if ($ds > $today || ($joined && $ds < $joined)) continue;
            // today only counts as absent once the day is over
            if ($ds === $today && now()->lt(static::at($s['end_of_day']))) continue;
            $workdaysSoFar++;
            if (! in_array($ds, $presentDates, true)) $absent++;
        }
        return [
            'workdays' => $workdaysSoFar,
            'workdays_in_month' => $workdaysInMonth,
            'present' => $present->count(),
            'absent' => $absent,
            'late' => $present->where('is_late', true)->count(),
            'late_minutes' => (int) $present->sum('late_minutes'),
            'early_leaves' => $present->where('early_leave_minutes', '>', 0)->count(),
            'early_leave_minutes' => (int) $present->sum('early_leave_minutes'),
            'worked_minutes' => (int) $present->sum('worked_minutes'),
            'avg_minutes' => $present->whereNotNull('check_out_at')->count() ? (int) round($present->whereNotNull('check_out_at')->avg('worked_minutes')) : 0,
            'holidays' => $holidays,
        ];
    }

    /**
     * Salary for the month: hourly rate = salary / (workdays in month x hours per day).
     * Late and early-leave minutes are deducted at that rate (times the multipliers), absent days at a day's pay.
     */
    public static function payroll(?float $salary, array $sum): array
    {
        $s = static::settings();
        $salary = (float) ($salary ?? 0);
        $days = max(1, $sum['workdays_in_month']);
        $daily = $salary / $days;
        $perMinute = $daily / static::dailyMinutes();
        $late = round($sum['late_minutes'] * $perMinute * $s['late_multiplier'], 2);
        $early = round($sum['early_leave_minutes'] * $perMinute * $s['early_multiplier'], 2);
        $absence = $s['deduct_absence'] ? round($sum['absent'] * $daily, 2) : 0.0;
        return [
            'salary' => round($salary, 2),
            'hourly_rate' => round($perMinute * 60, 2),
            'daily_rate' => round($daily, 2),
            'late_deduction' => $late,
            'early_deduction' => $early,
            'absence_deduction' => $absence,
            'total_deduction' => round($late + $early + $absence, 2),
            'net_salary' => round(max(0, $salary - $late - $early - $absence), 2),
            'currency' => $s['currency'],
        ];
    }
}
