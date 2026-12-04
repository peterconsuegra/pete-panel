<!doctype html>
<html>
<body style="margin:0;padding:24px;background:#f5f6f8;font-family:Arial,Helvetica,sans-serif;color:#1f2933">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;margin:0 auto;background:#fff;border-radius:8px;border:1px solid #e3e6ea">
    <tr><td style="padding:20px 24px;background:#0D274D;color:#fff;border-radius:8px 8px 0 0;font-weight:bold">Pete Panel{{ $server !== '' ? ' · ' . $server : '' }}</td></tr>
    <tr><td style="padding:24px">
      <p style="margin:0 0 12px">Your code to {{ $purpose }}:</p>
      <p style="margin:0 0 16px;font-size:32px;letter-spacing:8px;font-weight:bold;font-family:Consolas,Menlo,monospace">{{ $code }}</p>
      <p style="margin:0 0 12px;color:#52606d">It works once and expires in {{ $minutes }} minutes. Requested from {{ $ip }}.</p>
      <p style="margin:0;color:#52606d">Didn't ask for it? Someone has your Pete Panel password: change it now.</p>
    </td></tr>
  </table>
</body>
</html>
