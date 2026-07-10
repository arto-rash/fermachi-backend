<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <title>{{ config('app.name') }}</title>
</head>
<body style="margin:0; padding:0; background-color:#f2f4ef; -webkit-font-smoothing:antialiased;">
    {{-- Preheader: shown as the inbox preview line, hidden in the body. --}}
    <div style="display:none; max-height:0; overflow:hidden; opacity:0; color:#f2f4ef;">
        {{ $preheader }}
    </div>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f2f4ef;">
        <tr>
            <td align="center" style="padding:32px 16px;">
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:600px; max-width:100%; background-color:#ffffff; border-radius:16px; overflow:hidden; border:1px solid #e3e6dd;">
                    {{-- Brand band --}}
                    <tr>
                        <td style="background-color:#1f6b3a; padding:24px 32px;">
                            <span style="font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif; font-size:22px; font-weight:700; letter-spacing:-0.02em; color:#ffffff;">Fermachi</span>
                        </td>
                    </tr>

                    {{-- Body --}}
                    <tr>
                        <td style="padding:36px 32px 8px 32px; font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif; color:#0f1a14;">
                            <h1 style="margin:0 0 12px 0; font-size:22px; font-weight:700; line-height:1.3; color:#0f1a14;">{{ $heading }}</h1>
                            <p style="margin:0 0 24px 0; font-size:16px; line-height:1.6; color:#3c4a41;">{{ $intro }}</p>

                            <table role="presentation" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td style="border-radius:14px; background-color:#1f6b3a;">
                                        <a href="{{ $url }}" target="_blank" style="display:inline-block; padding:14px 28px; font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif; font-size:16px; font-weight:600; color:#ffffff; text-decoration:none; border-radius:14px;">{{ $button }}</a>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin:24px 0 4px 0; font-size:13px; line-height:1.6; color:#6b7167;">{{ $expiry }}</p>
                            <p style="margin:0 0 6px 0; font-size:13px; line-height:1.6; color:#6b7167;">{{ $fallback }}</p>
                            <p style="margin:0 0 24px 0; font-size:13px; line-height:1.6; word-break:break-all;"><a href="{{ $url }}" target="_blank" style="color:#1f6b3a; text-decoration:underline;">{{ $url }}</a></p>
                        </td>
                    </tr>

                    {{-- Footer --}}
                    <tr>
                        <td style="padding:20px 32px 32px 32px; border-top:1px solid #e3e6dd; font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
                            <p style="margin:0 0 8px 0; font-size:13px; line-height:1.6; color:#6b7167;">{{ $ignore }}</p>
                            <p style="margin:0; font-size:13px; line-height:1.6; color:#0f1a14; font-weight:600;">{{ $signoff }}</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
