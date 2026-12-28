@component('mail::message')
@include('escalated::emails.partials.reply-marker')
@if($logoUrl ?? null)
<img src="{{ $logoUrl }}" alt="{{ config('app.name') }}" style="max-height: 48px; margin-bottom: 16px;">
@endif

# {{ __('escalated::emails.new_ticket.heading') }}

{{ __('escalated::emails.new_ticket.intro') }}

**{{ __('escalated::emails.new_ticket.reference_label') }}:** {{ $ticket->reference }}
**{{ __('escalated::emails.new_ticket.subject_label') }}:** {{ \Escalated\Laravel\Mail\MarkdownText::inline($ticket->subject) }}
**{{ __('escalated::emails.new_ticket.priority_label') }}:** {{ $ticket->priority->label() }}

{{ \Escalated\Laravel\Mail\MarkdownText::block($ticket->description) }}

@if($url)
@component('mail::button', ['url' => $url, 'color' => $accentColor ?? null])
{{ __('escalated::emails.new_ticket.button') }}
@endcomponent
@endif

{{ __('escalated::emails.new_ticket.thanks') }},<br>
{{ config('app.name') }}

@if($footerText ?? null)
---
<small>{{ $footerText }}</small>
@endif
@endcomponent
