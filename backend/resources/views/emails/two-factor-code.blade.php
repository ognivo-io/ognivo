<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('messages.two_factor.email_subject', ['app' => $appName]) }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1f2937; line-height: 1.5; max-width: 560px; margin: 0 auto; padding: 24px;">
    <h2 style="margin-top: 0; color: #111827;">{{ __('messages.two_factor.email_heading', ['app' => $appName]) }}</h2>
    <p>{{ $purposeText }}</p>
    <div style="margin: 24px 0; padding: 16px 24px; background-color: #f3f4f6; border-radius: 8px; text-align: center;">
        <span style="font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 32px; font-weight: 700; letter-spacing: 0.25em; color: #111827;">{{ $code }}</span>
    </div>
    <p>{{ __('messages.two_factor.email_expires', ['minutes' => $expiresInMinutes]) }}</p>
    <p style="font-size: 13px; color: #6b7280; margin-top: 24px;">{{ __('messages.two_factor.email_ignore_notice') }}</p>
</body>
</html>
