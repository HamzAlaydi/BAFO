{{-- `php artisan mail:test` (FEEDBACK_R1 §12.1). Keep every line at column 0. --}}
<x-mail::message>
<h1>{{ $heading }}</h1>

<p>{{ $body }}</p>

<p style="color: #6B7280; font-size: 13px;">{{ $note }}</p>
</x-mail::message>
