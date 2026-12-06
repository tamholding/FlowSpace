<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\User;
use App\Models\WorkspaceSetting;
use App\Services\Attendance;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AttendanceController extends Controller
{
    public function today(Request $request)
    {
        return ['record' => Attendance::today($request->user()), 'settings' => Attendance::settings(), 'is_workday' => Attendance::isWorkday(), 'server_time' => now()->toIso8601String()];
    }

    public function checkIn(Request $request)
    {
        $data = $request->validate(['note' => 'nullable|string|max:255']);
        $rec = Attendance::checkIn($request->user(), $request->ip(), $data['note'] ?? null);
        app()->setLocale(Attendance::settings()['locale']);
        return ['record' => $rec, 'message' => __('attendance.checked_in', ['time' => $rec->check_in_at->format('H:i')])];
    }

    public function checkOut(Request $request)
    {
        $rec = Attendance::checkOut($request->user(), $request->ip());
        app()->setLocale(Attendance::settings()['locale']);
        return ['record' => $rec, 'message' => __('attendance.checked_out', ['hours' => Attendance::hours($rec->worked_minutes)])];
    }

    /** My history for a month: YYYY-MM */
    public function mine(Request $request)
    {
        return $this->month($request->user(), $request->input('month'));
    }

    public function user(Request $request, User $user)
    {
        abort_unless($request->user()->id === $user->id || $request->user()->can_('view_attendance_report'), 403);
        return $this->month($user, $request->input('month'));
    }

    private function month(User $user, ?string $month): array
    {
        $start = $month ? Carbon::createFromFormat('Y-m', $month)->startOfMonth() : now()->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $records = AttendanceRecord::where('user_id', $user->id)->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])->orderBy('work_date')->get();
        $workdays = 0;
        for ($d = $start->copy(); $d->lte(min($end, now())); $d->addDay()) {
            if (Attendance::isWorkday($d)) $workdays++;
        }
        $present = $records->whereNotNull('check_in_at');
        return [
            'month' => $start->format('Y-m'),
            'records' => $records->values(),
            'summary' => [
                'workdays' => $workdays,
                'present' => $present->count(),
                'absent' => max(0, $workdays - $present->count() - (Attendance::isWorkday() && ! Attendance::today($user)?->check_in_at && now()->lt(Attendance::at(Attendance::settings()['end_of_day'])) ? 1 : 0)),
                'late' => $present->where('is_late', true)->count(),
                'worked_minutes' => (int) $present->sum('worked_minutes'),
                'avg_minutes' => $present->whereNotNull('check_out_at')->count() ? (int) round($present->whereNotNull('check_out_at')->avg('worked_minutes')) : 0,
            ],
        ];
    }

    /** Team board for one day. */
    public function report(Request $request)
    {
        abort_unless($request->user()->can_('view_attendance_report'), 403, 'Your role can’t view team attendance.');
        $date = $request->input('date', now()->toDateString());
        $records = AttendanceRecord::whereDate('work_date', $date)->get()->keyBy('user_id');
        $lateAt = Attendance::at(Attendance::settings()['late_after'], Carbon::parse($date));
        $rows = Attendance::staff()->sortBy('name')->values()->map(function ($u) use ($records, $lateAt) {
            $r = $records[$u->id] ?? null;
            $state = $r?->check_out_at ? 'checked_out' : ($r?->check_in_at ? 'checked_in' : (now()->gt($lateAt) ? 'absent' : 'not_yet'));
            return ['user_id' => $u->id, 'state' => $state, 'record' => $r];
        });
        return [
            'date' => $date,
            'is_workday' => Attendance::isWorkday(Carbon::parse($date)),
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
        abort_unless($request->user()->can_('view_attendance_report'), 403);
        $start = Carbon::createFromFormat('Y-m', $request->input('month', now()->format('Y-m')))->startOfMonth();
        $rows = AttendanceRecord::with('user')->whereBetween('work_date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])->orderBy('work_date')->get();
        $csv = "Date,Name,Email,Check in,Check out,Late,Late minutes,Worked hours\n";
        foreach ($rows as $r) {
            $csv .= implode(',', [$r->work_date->toDateString(), '"'.str_replace('"', '""', $r->user->name).'"', $r->user->email, $r->check_in_at?->format('H:i'), $r->check_out_at?->format('H:i'), $r->is_late ? 'yes' : 'no', $r->late_minutes, round($r->worked_minutes / 60, 2)])."\n";
        }
        return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="attendance-'.$start->format('Y-m').'.csv"']);
    }

    public function settings(Request $request)
    {
        abort_unless($request->user()->can_('manage_workspace'), 403, 'Only admins can change attendance rules.');
        $request->merge(array_merge(Attendance::settings(), $request->only(['late_after', 'end_of_day', 'workdays', 'locale'])));
        $data = $request->validate([
            'late_after' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'end_of_day' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'workdays' => 'required|array|min:1', 'workdays.*' => 'integer|between:0,6',
            'locale' => 'required|in:ar,en',
        ]);
        if ($data['end_of_day'] <= $data['late_after']) {
            return response()->json(['message' => 'The end of day must be after the late time.', 'errors' => ['end_of_day' => ['The end of day must be after the late time.']]], 422);
        }
        $data['workdays'] = array_values(array_map('intval', $data['workdays']));
        foreach ($data as $k => $v) WorkspaceSetting::put("attendance.$k", $v);
        return Attendance::settings();
    }
}
