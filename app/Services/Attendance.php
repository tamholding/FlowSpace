<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\User;
use App\Models\WorkspaceSetting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class Attendance
{
    public static function settings(): array
    {
        return [
            'late_after' => WorkspaceSetting::get('attendance.late_after', config('attendance.late_after')),
            'end_of_day' => WorkspaceSetting::get('attendance.end_of_day', config('attendance.end_of_day')),
            'workdays' => WorkspaceSetting::get('attendance.workdays', config('attendance.workdays')),
            'locale' => WorkspaceSetting::get('attendance.locale', config('attendance.locale')),
            'timezone' => config('app.timezone'),
        ];
    }

    public static function isWorkday(?CarbonInterface $day = null): bool
    {
        $day ??= now();
        return in_array($day->dayOfWeek, array_map('intval', static::settings()['workdays']), true);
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

    public static function checkIn(User $user, ?string $ip = null, ?string $note = null): AttendanceRecord
    {
        $now = now();
        $record = AttendanceRecord::firstOrNew(['user_id' => $user->id, 'work_date' => $now->toDateString()]);
        if ($record->check_in_at) {
            app()->setLocale(static::settings()['locale']);
            abort(422, __('attendance.already_in', ['time' => $record->check_in_at->format('H:i')]));
        }
        $lateAt = static::at(static::settings()['late_after'], $now);
        $record->fill([
            'check_in_at' => $now,
            'check_in_ip' => $ip,
            'note' => $note,
            'is_late' => $now->gt($lateAt),
            'late_minutes' => $now->gt($lateAt) ? (int) $lateAt->diffInMinutes($now) : 0,
        ])->save();
        Realtime::emit('workspace', 'attendance.updated', ['user_id' => $user->id, 'state' => 'in']);
        return $record;
    }

    public static function checkOut(User $user, ?string $ip = null): AttendanceRecord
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
        $now = now();
        $record->update([
            'check_out_at' => $now,
            'check_out_ip' => $ip,
            'worked_minutes' => (int) $record->check_in_at->diffInMinutes($now),
        ]);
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
}
