<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $subjectLine }}</title>
</head>
<body style="margin:0;padding:24px;background:#f4f6f8;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2933;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;margin:0 auto;background:#ffffff;border-radius:8px;border:1px solid #e3e8ee;">
    <tr>
        <td style="padding:20px 24px;border-bottom:1px solid #e3e8ee;">
            <div style="font-size:13px;color:#52606d;">Pete Panel{{ $server !== '' ? ' · ' . $server : '' }}</div>
            <div style="font-size:18px;font-weight:600;margin-top:4px;">{{ count($alerts) > 1 ? count($alerts) . ' critical alerts' : 'Critical alert' }}</div>
        </td>
    </tr>
    @foreach($alerts as $alert)
    <tr>
        <td style="padding:18px 24px;border-bottom:1px solid #eef1f4;">
            <div style="font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#b42318;font-weight:600;">{{ $alert->label() }}</div>
            <div style="font-size:16px;font-weight:600;margin:4px 0 8px;">{{ $alert->title }}</div>
            <div style="font-size:14px;line-height:1.5;white-space:pre-line;">{{ $alert->body }}</div>
            <div style="font-size:12px;color:#7b8794;margin-top:8px;">{{ optional($alert->created_at)->toDateTimeString() }} UTC</div>
        </td>
    </tr>
    @endforeach
    <tr>
        <td style="padding:16px 24px;font-size:13px;color:#52606d;">
            @if($panelUrl !== '')
                See and clear these alerts in <a href="{{ $panelUrl }}/admin/notifications" style="color:#0b6bcb;">Pete Panel → Notifications</a>.
            @else
                See and clear these alerts in Pete Panel → Notifications.
            @endif
        </td>
    </tr>
</table>
</body>
</html>
