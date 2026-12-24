<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:24px;background:#e6f1f8;font-family:Arial,Helvetica,sans-serif;color:#0b1e4a">
<table role="presentation" align="center" width="100%" style="max-width:440px;background:#ffffff;border-radius:16px">
    <tr>
        <td style="padding:32px">
            <p style="margin:0 0 20px;font-size:20px;font-weight:bold">ScanDoc</p>
            <p style="margin:0 0 16px;font-size:16px;line-height:1.5">Hi {{ $firstName }}, enter this code in the app to finish signing up:</p>
            <p style="margin:0 0 16px;font-size:34px;font-weight:bold;letter-spacing:8px;color:#075f87">{{ $code }}</p>
            <p style="margin:0 0 16px;font-size:14px;line-height:1.5;color:#47597a">It works for {{ $minutes }} minutes. Don’t share it with anyone; ScanDoc staff never ask for it.</p>
            <p style="margin:0;font-size:14px;line-height:1.5;color:#47597a">If you didn’t sign up, ignore this email and no account is made.</p>
        </td>
    </tr>
</table>
</body>
</html>
