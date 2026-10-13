{{--
    The invitation e-mail (FEEDBACK_R1 §12.4). User-entered values (names, titles) are in HTML
    elements, not Markdown lines, so Blade escapes them and Markdown can never turn them into links
    or formatting (Notifications mail theme note). Keep every line at column 0: indentation is
    Markdown code. The direction (RTL for Arabic) comes from the shared layout.
--}}
@php($start = \App\Modules\Notifications\Support\MailBranding::startSide())
@php($dir = \App\Modules\Notifications\Support\MailBranding::direction())
<x-mail::message :footer-reason="$footerReason ?? null">
<h1>{{ $greeting }}</h1>

<p>{{ $intro }}</p>

<h2>{{ $detailsHeading }}</h2>

<table class="details" width="100%" cellpadding="0" cellspacing="0" role="presentation" dir="{{ $dir }}" style="border-collapse: collapse; margin: 0 0 16px;">
@foreach ($rows as [$label, $value])
<tr>
<td style="padding: 6px 0; border-bottom: 1px solid #E5E7EB; color: #6B7280; width: 40%; text-align: {{ $start }};">{{ $label }}</td>
<td style="padding: 6px 0; border-bottom: 1px solid #E5E7EB; color: #1C1F26; font-weight: 600; text-align: {{ $start }};"><bdi>{{ $value }}</bdi></td>
</tr>
@endforeach
</table>

<h2>{{ $rulesHeading }}</h2>

<ul dir="{{ $dir }}" style="margin: 0 0 16px; padding-{{ $start }}: 20px;">
@foreach ($ruleLines as $line)
<li style="text-align: {{ $start }};">{{ $line }}</li>
@endforeach
</ul>

<p>{{ $variantText }}</p>

<x-mail::button :url="$actionUrl">
{{ $actionText }}
</x-mail::button>

<p>{{ $joinAnyTime }}</p>

<p><strong>{{ $timingChanges }}</strong></p>

[{{ $declineText }}]({{ $declineUrl }})

<p style="color: #6B7280; font-size: 13px;">{{ $personal }}</p>
@if ($support)

<p style="color: #6B7280; font-size: 13px;">{{ $support }}</p>
@endif

<p style="color: #6B7280; font-size: 13px;">{{ $outro }}</p>
</x-mail::message>
