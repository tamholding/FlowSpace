@php($rtl = $locale === 'ar')
<!doctype html>
<html lang="{{ $locale }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<body style="margin:0;background:#F5F7F7;font-family:Segoe UI,Tahoma,Arial,sans-serif;color:#101818">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:24px 12px">
    <tr><td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#fff;border-radius:14px;border:1px solid #E3E8E8;padding:28px;text-align:{{ $rtl ? 'right' : 'left' }}">
        <tr><td style="font-size:14px;color:#0E7469;font-weight:700;padding-bottom:6px">{{ $workspace }}</td></tr>
        <tr><td style="font-size:20px;font-weight:700;padding-bottom:14px">{{ __('attendance.salary_email_subject', ['month' => $monthLabel]) }}</td></tr>
        <tr><td style="font-size:15px;line-height:1.7;padding-bottom:16px">{{ __('attendance.salary_email_hi', ['name' => $name]) }}<br>{{ __('attendance.salary_email_line', ['month' => $monthLabel]) }}</td></tr>
        <tr><td>
          <table role="presentation" width="100%" cellpadding="8" cellspacing="0" style="font-size:14px;border-collapse:collapse">
            <tr><td>{{ __('attendance.salary_base') }}</td><td align="{{ $rtl ? 'left' : 'right' }}">{{ number_format($slip->base_salary, 2) }} {{ $slip->currency }}</td></tr>
            @if ($slip->late_deduction > 0)
            <tr style="color:#B4351F"><td>{{ __('attendance.salary_late', ['minutes' => $slip->late_minutes]) }}</td><td align="{{ $rtl ? 'left' : 'right' }}">-{{ number_format($slip->late_deduction, 2) }}</td></tr>
            @endif
            @if ($slip->early_deduction > 0)
            <tr style="color:#B4351F"><td>{{ __('attendance.salary_early', ['minutes' => $slip->early_leave_minutes]) }}</td><td align="{{ $rtl ? 'left' : 'right' }}">-{{ number_format($slip->early_deduction, 2) }}</td></tr>
            @endif
            @if ($slip->absence_deduction > 0)
            <tr style="color:#B4351F"><td>{{ __('attendance.salary_absence', ['days' => $slip->absent_days]) }}</td><td align="{{ $rtl ? 'left' : 'right' }}">-{{ number_format($slip->absence_deduction, 2) }}</td></tr>
            @endif
            <tr style="font-weight:700;font-size:16px;border-top:1px solid #E3E8E8"><td>{{ __('attendance.salary_net') }}</td><td align="{{ $rtl ? 'left' : 'right' }}">{{ number_format($slip->net_salary, 2) }} {{ $slip->currency }}</td></tr>
          </table>
        </td></tr>
        <tr><td style="font-size:13px;color:#5B6B6C;padding-top:18px">{{ __('attendance.salary_email_footer') }}</td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
