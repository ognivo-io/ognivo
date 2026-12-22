{{ __('messages.two_factor.email_heading', ['app' => $appName]) }}

{{ $purposeText }}

{{ $code }}

{{ __('messages.two_factor.email_expires', ['minutes' => $expiresInMinutes]) }}

{{ __('messages.two_factor.email_ignore_notice') }}
