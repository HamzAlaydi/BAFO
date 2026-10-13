<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{{ __('notifications.preview.title') }}</title>
<style>
:root { color-scheme: light dark; --page: #F9FAFA; --surface: #FFFFFF; --ink: #1C1F26; --muted: #6B7280; --line: #E5E7EB; --link: #0B7A55; }
@media (prefers-color-scheme: dark) { :root { --page: #14161B; --surface: #1C1F26; --ink: #F3F4F6; --muted: #9CA3AF; --line: #2B2F38; --link: #16C27E; } }
body { font-family: 'IBM Plex Sans Arabic', 'Segoe UI', Tahoma, Arial, sans-serif; color: var(--ink); background: var(--page); margin: 0; padding: 32px 16px; }
main { max-width: 860px; margin: 0 auto; background: var(--surface); border: 1px solid var(--line); border-radius: 8px; padding: 24px; }
h1 { font-size: 20px; margin: 0 0 4px; }
h2 { font-size: 16px; margin: 28px 0 8px; }
p { color: var(--muted); margin: 0 0 8px; }
table { width: 100%; border-collapse: collapse; }
td { padding: 10px 0; border-top: 1px solid var(--line); vertical-align: top; }
code { font-size: 13px; }
.subject { color: var(--muted); font-size: 13px; display: block; margin-top: 2px; }
a { color: var(--link); margin-inline-start: 16px; white-space: nowrap; }
</style>
</head>
<body>
<main>
<h1>{{ __('notifications.preview.title') }}</h1>
<p>{{ __('notifications.preview.intro') }}</p>
@foreach ($groups as $group => $mails)
<h2>{{ __('notifications.preview.groups.'.$group) }}</h2>
<table>
@foreach ($mails as $key => $mail)
<tr>
<td>
<code dir="ltr">{{ $key }}</code>
<span class="subject" lang="ar">{{ $mail['subject_ar'] }}</span>
<span class="subject" lang="en" dir="ltr">{{ $mail['subject_en'] }}</span>
</td>
<td style="text-align: end">
<a href="{{ $mail['ar'] }}" lang="ar">العربية</a>
<a href="{{ $mail['en'] }}" lang="en">English</a>
</td>
</tr>
@endforeach
</table>
@endforeach
</main>
</body>
</html>
