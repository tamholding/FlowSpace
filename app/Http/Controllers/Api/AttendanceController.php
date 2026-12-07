<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceNote;
use App\Models\AttendanceRecord;
use App\Models\Payslip;
use App\Models\User;
use App\Models\WorkspaceSetting;
use App\Services\Attendance;
use App\Services\Realtime;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AttendanceController extends Controller
{
    private const LOC = ['lat' => 'nullable|numeric|between:-90,90', 'lng' => 'nullable|numeric|between:-180,180', 'accuracy' => 'nullable|numeric|min:0'];

    public function today(Request $request)
    {
        return ['record' => Attendance::today($request->user()), 'settings' => Attendance::publicSettings(), 'is_workday' => Attendance::isWorkday(), 'holiday' => Attendance::holidayOn(), 'server_time' => now()->toIso8601String()];
    }

    public function checkIn(Request $request)
    {
        $data = $request->validate(['note' => 'nullable|string|max:255'] + self::LOC);
        $rec = Attendance::checkIn($request->user(), $request->ip(), $data['note'] ?? null, $data);
        app()->setLocale(Attendance::settings()['locale']);
        return ['record' => $rec, 'message' => __('attendance.checked_in', ['time' => $rec->check_in_at->format('H:i')])];
    }

    public function checkOut(Request $request)
    {
        $data = $request->validate(['reason' => 'nullable|string|max:1000'] + self::LOC);
        $rec = Attendance::checkOut($request->user(), $request->ip(), $data, $data['reason'] ?? null);
        app()->setLocale(Attendance::settings()['locale']);
        return ['record' => $rec, 'message' => __('attendance.checked_out', ['hours' => Attendance::hours($rec->worked_minutes)])];
    }

    /** My history for a month: YYYY-MM */
    public function mine(Request $request)
    {
        return $this->mineFull($request);
    }

    public function user(Request $request, User $user)
    {
        $me = $request->user();
        abort_unless($me->id === $user->id || $me->can_('view_attendance_report') || $me->can_('manage_attendance'), 403);
        $out = $this->month($user, $request->input('month'));
        if ($me->can_('manage_attendance')) {
            $out['notes'] = AttendanceNote::with('author:id,name')->where('user_id', $user->id)->latest()->take(50)->get();
        }
        return $out;
    }

    private function month(User $user, ?string $month): array
    {
        $start = $month ? Carbon::createFromFormat('Y-m', $month)->startOfMonth() : now()->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $records = AttendanceRecord::where('user_id', $user->id)->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])->orderBy('work_date')->get();
        $sum = Attendance::monthSummary($user, $start, $records);
        return [
            'month' => $start->format('Y-m'),
            'records' => $records->values(),
            'holidays' => $sum['holidays'],
            'summary' => collect($sum)->except('holidays')->all(),
        ];
    }

    /** My month plus HR notes and payslips for me. */
    public function mineFull(Request $request)
    {
        $me = $request->user();
        $out = $this->month($me, $request->input('month'));
        $out['notes'] = AttendanceNote::with('author:id,name')->where('user_id', $me->id)->latest()->take(30)->get();
        $out['payslips'] = Payslip::where('user_id', $me->id)->whereNotNull('paid_at')->latest('month')->take(12)->get();
        AttendanceNote::where('user_id', $me->id)->whereNull('read_at')->update(['read_at' => now()]);
        return $out;
    }

    /** Team board for one day. */
    public function report(Request $request)
    {
        abort_unless($request->user()->can_('view_attendance_report') || $request->user()->can_('manage_attendance'), 403, 'Your role can’t view team attendance.');
        $date = $request->input('date', now()->toDateString());
        $records = AttendanceRecord::whereDate('work_date', $date)->get()->keyBy('user_id');
        $lateAt = Attendance::at(Attendance::settings()['late_after'], Carbon::parse($date));
        $workday = Attendance::isWorkday(Carbon::parse($date));
        $rows = Attendance::staff()->sortBy('name')->values()->map(function ($u) use ($records, $lateAt, $workday) {
            $r = $records[$u->id] ?? null;
            $state = $r?->check_out_at ? 'checked_out' : ($r?->check_in_at ? 'checked_in' : ($workday && now()->gt($lateAt) ? 'absent' : 'not_yet'));
            return ['user_id' => $u->id, 'state' => $state, 'record' => $r];
        });
        return [
            'date' => $date,
            'is_workday' => Attendance::isWorkday(Carbon::parse($date)),
            'holiday' => Attendance::holidayOn(Carbon::parse($date)),
            'rows' => $rows,
            'totals' => [
                'staff' => $rows->count(),
                'present' => $rows->whereIn('state', ['checked_in', 'checked_out'])->count(),
                'late' => $rows->filter(fn ($r) => $r['record']?->is_late)->count(),
                'absent' => $rows->where('state', 'absent')->count(),
                'not_yet' => $rows->where('state', 'not_yet')->count(),
            ],
        ];
    }

    public function export(Request $request)
    {
        abort_unless($request->user()->can_('view_attendance_report') || $request->user()->can_('manage_attendance'), 403);
        $start = Carbon::createFromFormat('Y-m', $request->input('month', now()->format('Y-m')))->startOfMonth();
        $rows = AttendanceRecord::with('user')->whereBetween('work_date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])->orderBy('work_date')->get();
        $csv = "\u{FEFF}Date,Name,Email,Check in,Check out,Late,Late minutes,Early leave minutes,Early leave reason,Worked hours,Distance in (m),Distance out (m)\n";
        foreach ($rows as $r) {
            $csv .= implode(',', [$r->work_date->toDateString(), '"'.str_replace('"', '""', $r->user->name).'"', $r->user->email, $r->check_in_at?->format('H:i'), $r->check_out_at?->format('H:i'), $r->is_late ? 'yes' : 'no', $r->late_minutes, $r->early_leave_minutes, '"'.str_replace('"', '""', (string) $r->early_leave_reason).'"', round($r->worked_minutes / 60, 2), $r->check_in_distance, $r->check_out_distance])."\n";
        }
        return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="attendance-'.$start->format('Y-m').'.csv"']);
    }

    public function settings(Request $request)
    {
        abort_unless($request->user()->can_('manage_attendance'), 403, 'Only HR or admins can change attendance rules.');
        $keys = ['late_after', 'end_of_day', 'workdays', 'locale', 'geofence_enabled', 'office_lat', 'office_lng', 'office_radius', 'currency', 'late_multiplier', 'early_multiplier', 'deduct_absence'];
        $request->merge(array_merge(Attendance::settings(), $request->only($keys)));
        $data = $request->validate([
            'late_after' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'end_of_day' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'workdays' => 'required|array|min:1', 'workdays.*' => 'integer|between:0,6',
            'locale' => 'required|in:ar,en',
            'geofence_enabled' => 'boolean',
            'office_lat' => 'nullable|numeric|between:-90,90|required_if:geofence_enabled,true',
            'office_lng' => 'nullable|numeric|between:-180,180|required_if:geofence_enabled,true',
            'office_radius' => 'integer|between:20,5000',
            'currency' => 'string|max:8',
            'late_multiplier' => 'numeric|between:0,10',
            'early_multiplier' => 'numeric|between:0,10',
            'deduct_absence' => 'boolean',
        ]);
        if ($data['end_of_day'] <= $data['late_after']) {
            return response()->json(['message' => 'The end of day must be after the check-in time.', 'errors' => ['end_of_day' => ['The end of day must be after the check-in time.']]], 422);
        }
        $data['workdays'] = array_values(array_map('intval', $data['workdays']));
        foreach (['geofence_enabled', 'deduct_absence'] as $b) $data[$b] = (bool) $data[$b];
        foreach (['office_lat', 'office_lng'] as $f) $data[$f] = $data[$f] === null ? null : (float) $data[$f];
        foreach ($data as $k => $v) WorkspaceSetting::put("attendance.$k", $v);
        Realtime::emit('workspace', 'attendance.settings', Attendance::publicSettings());
        return Attendance::settings();
    }
}
