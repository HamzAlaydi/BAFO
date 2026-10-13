{{--
    Enterprise lead e-mails (FEEDBACK_R1 §11.2). Submitted values are in HTML elements so Blade
    escapes them. Keep every line at column 0: indentation is Markdown code.
--}}
@php($start = \App\Modules\Notifications\Support\MailBranding::startSide())
@php($dir = \App\Modules\Notifications\Support\MailBranding::direction())
<x-mail::message :footer-reason="$footerReason ?? null">
<h1>{{ $heading }}</h1>

<p>{{ $intro }}</p>

<h2>{{ $summaryHeading }}</h2>

<table width="100%" cellpadding="0" cellspacing="0" role="presentation" dir="{{ $dir }}" style="border-collapse: collapse; margin: 0 0 16px;">
@foreach ($rows as [$label, $value])
<tr>
<td style="padding: 6px 0; border-bottom: 1px solid #E5E7EB; color: #6B7280; width: 40%; text-align: {{ $start }}; vertical-align: top;">{{ $label }}</td>
<td style="padding: 6px 0; border-bottom: 1px solid #E5E7EB; color: #1C1F26; text-align: {{ $start }}; white-space: pre-line;"><bdi>{{ $value }}</bdi></td>
</tr>
@endforeach
</table>
@if ($actionText && $actionUrl)

<x-mail::button :url="$actionUrl">
{{ $actionText }}
</x-mail::button>
@endif
@if ($outro)

<p>{{ $outro }}</p>
@endif
</x-mail::message>
