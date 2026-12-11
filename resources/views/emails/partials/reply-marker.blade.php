@if(\Escalated\Laravel\Support\InboundEmailSettings::replyMarkerEnabled())
{{ \Escalated\Laravel\Mail\QuotedReply::markerLine() }}

@endif
@if($agentReplyHint ?? false)
{{ __('escalated::emails.agent_reply_hint') }}

@endif
