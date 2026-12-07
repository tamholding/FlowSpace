<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceNote;
use App\Models\AttendanceRecord;
use App\Models\Holiday;
use App\Models\Payslip;
use App\Models\User;
use App\Models\WorkspaceSetting;
use App\Services\Attendance;
use App\Services\Notifier;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/** HR: everyone's attendance, notes to people, holidays, salaries and paying them. */
class HrController extends Controller
{
    private function hr(Request $r): User
    {
        abort_unless($r->user()->can_('manage_attendance'), 403, 'Only HR can do this.');
        return $r->user();
    }

    private function payrollAccess(Request $r): User
    {
        abort_unless($r->user()->can_('manage_payroll'), 403, 'Only HR can see and pay salaries.');
        return $r->user();
    }

    private function monthStart(Request $r): Carbon
    {
        $m = $r->input('month');
        return $m && preg_match('/^\d{4}-\d{2}$/', $m) ? Carbon::createFromFormat('Y-m', $m)->startOfMonth() : now()->startOfMonth();
    }

    /** Totals per person for a month, with optional name search. */
    public function people(Request $request)
    {
        $me = $this->hr($request);
        $start = $this->monthStart($request);
        $end = $start->copy()->endOfMonth();
        $q = trim((string) $request->input('q'));
        $users = Attendance::staff()->when($q !== '', fn ($c) => $c->filter(fn ($u) => mb_stripos($u->name.' '.$u->email.' '.$u->title, $q) !== false))->sortBy('name')->values();
        $records = AttendanceRecord::whereIn('user_id', $users->pluck('id'))->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])->get()->groupBy('user_id');
        $holidays = Attendance::holidays($start, $end);
        $showPay = $me->can_('manage_payroll');
        $rows = $users->map(function ($u) use ($records, $start, $holidays, $showPay) {
            $sum = Attendance::monthSummary($u, $start, $records[$u->id] ?? collect(), $holidays);
            unset($sum['holidays']);
            $row = ['user' => Present::user($u), 'summary' => $sum];
            if ($showPay) $row['pay'] = Attendance::payroll($u->salary, $sum);
            return $row;
        });
        return [
            'month' => $start->format('Y-m'),
            'holidays' => $holidays,
            'rows' => $rows,
            'totals' => [
                'people' => $rows->count(),
                'worked_minutes' => $rows->sum('summary.worked_minutes'),
                'late_minutes' => $rows->sum('summary.late_minutes'),
                'early_leave_minutes' => $rows->sum('summary.early_leave_minutes'),
                'absent' => $rows->sum('summary.absent'),
            ],
        ];
    }

    // ---- notes to a person
    public function addNote(Request $request, User $user)
    {
        $me = $this->hr($request);
        $data = $request->validate(['body' => 'required|string|max:2000', 'work_date' => 'nullable|date']);
        $note = AttendanceNote::create(['user_id' => $user->id, 'author_id' => $me->id, 'work_date' => $data['work_date'] ?? null, 'body' => $data['body']]);
        app()->setLocale(Attendance::settings()['locale']);
        Notifier::send($user, 'attendance', __('attendance.note_title'), $data['body'], '/attendance', $me, ['kind' => 'hr_note']);
        return $note->load('author:id,name');
    }

    public function deleteNote(Request $request, AttendanceNote $note)
    {
        $this->hr($request);
        $note->delete();
        return response()->noContent();
    }

    // ---- holidays
    public function holidays(Request $request)
    {
        $year = (int) $request->input('year', now()->year);
        return Holiday::whereYear('date', $year)->orderBy('date')->get();
    }

    public function addHoliday(Request $request)
    {
        $me = $this->hr($request);
        $data = $request->validate(['name' => 'required|string|max:120', 'from' => 'required|date', 'to' => 'nullable|date|after_or_equal:from']);
        $from = Carbon::parse($data['from']);
        $to = isset($data['to']) ? Carbon::parse($data['to']) : $from->copy();
        abort_if($from->diffInDays($to) > 60, 422, 'A holiday can be at most 60 days long.');
        $out = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $out[] = Holiday::updateOrCreate(['date' => $d->toDateString()], ['name' => $data['name'], 'created_by' => $me->id]);
        }
        return $out;
    }

    public function deleteHoliday(Request $request, Holiday $holiday)
    {
        $this->hr($request);
        $holiday->delete();
        return response()->noContent();
    }

    // ---- payroll
    public function setSalary(Request $request, User $user)
    {
        $this->payrollAccess($request);
        $data = $request->validate(['salary' => 'nullable|numeric|min:0|max:100000000']);
        $user->forceFill(['salary' => $data['salary']])->save();
        return ['user_id' => $user->id, 'salary' => $user->salary === null ? null : (float) $user->salary];
    }

    public function payroll(Request $request)
    {
        $this->payrollAccess($request);
        $start = $this->monthStart($request);
        $end = $start->copy()->endOfMonth();
        $users = Attendance::staff()->sortBy('name')->values();
        $records = AttendanceRecord::whereIn('user_id', $users->pluck('id'))->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])->get()->groupBy('user_id');
        $holidays = Attendance::holidays($start, $end);
        $slips = Payslip::where('month', $start->format('Y-m'))->get()->keyBy('user_id');
        $s = Attendance::settings();
        return [
            'month' => $start->format('Y-m'),
            'rules' => ['currency' => $s['currency'], 'daily_minutes' => Attendance::dailyMinutes(), 'late_multiplier' => $s['late_multiplier'], 'early_multiplier' => $s['early_multiplier'], 'deduct_absence' => $s['deduct_absence']],
            'mail_configured' => ! in_array(config('mail.default'), ['log', 'array'], true),
            'rows' => $users->map(function ($u) use ($records, $start, $holidays, $slips) {
                $sum = Attendance::monthSummary($u, $start, $records[$u->id] ?? collect(), $holidays);
                unset($sum['holidays']);
                return ['user' => Present::user($u), 'salary' => $u->salary === null ? null : (float) $u->salary, 'summary' => $sum, 'pay' => Attendance::payroll($u->salary, $sum), 'payslip' => $slips[$u->id] ?? null];
            }),
        ];
    }

    /** "Pay salary": saves the payslip and emails each person that their salary was paid. */
    public function pay(Request $request)
    {
        $me = $this->payrollAccess($request);
        $data = $request->validate(['month' => ['required', 'regex:/^\d{4}-\d{2}$/'], 'user_ids' => 'required|array|min:1', 'user_ids.*' => 'integer|exists:users,id', 'resend' => 'boolean']);
        $start = Carbon::createFromFormat('Y-m', $data['month'])->startOfMonth();
        $holidays = Attendance::holidays($start, $start->copy()->endOfMonth());
        $s = Attendance::settings();
        app()->setLocale($s['locale']);
        $monthLabel = $start->locale($s['locale'])->translatedFormat('F Y');
        $workspace = WorkspaceSetting::get('workspace.name', config('app.name'));
        $results = [];
        foreach (User::whereIn('id', $data['user_ids'])->where('is_active', true)->get() as $u) {
            $slip = Payslip::firstOrNew(['user_id' => $u->id, 'month' => $data['month']]);
            if ($slip->paid_at && ! ($data['resend'] ?? false)) {
                $results[] = ['user_id' => $u->id, 'status' => 'already_paid', 'payslip' => $slip];
                continue;
            }
            if (! $slip->paid_at) {
                if ($u->salary === null) {
                    $results[] = ['user_id' => $u->id, 'status' => 'no_salary'];
                    continue;
                }
                $sum = Attendance::monthSummary($u, $start, null, $holidays);
                $pay = Attendance::payroll($u->salary, $sum);
                $slip->fill([
                    'base_salary' => $pay['salary'], 'workdays' => $sum['workdays_in_month'], 'present_days' => $sum['present'], 'absent_days' => $sum['absent'],
                    'worked_minutes' => $sum['worked_minutes'], 'late_minutes' => $sum['late_minutes'], 'early_leave_minutes' => $sum['early_leave_minutes'],
                    'late_deduction' => $pay['late_deduction'], 'early_deduction' => $pay['early_deduction'], 'absence_deduction' => $pay['absence_deduction'],
                    'net_salary' => $pay['net_salary'], 'currency' => $pay['currency'], 'paid_at' => now(), 'paid_by' => $me->id,
                ])->save();
            }
            try {
                $html = view('mail.salary', ['slip' => $slip, 'name' => explode(' ', $u->name)[0], 'monthLabel' => $monthLabel, 'workspace' => $workspace, 'locale' => $s['locale']])->render();
                Mail::html($html, fn ($m) => $m->to($u->email, $u->name)->subject(__('attendance.salary_email_subject', ['month' => $monthLabel])));
                $slip->update(['emailed_at' => now(), 'email_error' => null]);
                $status = 'paid';
            } catch (\Throwable $e) {
                report($e);
                $slip->update(['email_error' => mb_substr($e->getMessage(), 0, 250)]);
                $status = 'paid_email_failed';
            }
            Notifier::send($u, 'attendance', __('attendance.salary_paid_title', ['month' => $monthLabel]), __('attendance.salary_paid_body', ['net' => number_format($slip->net_salary, 2), 'currency' => $slip->currency]), '/attendance', $me, ['kind' => 'salary']);
            $results[] = ['user_id' => $u->id, 'status' => $status, 'payslip' => $slip->fresh()];
        }
        return ['results' => $results];
    }
}
