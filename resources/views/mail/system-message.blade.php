@component('mail::message')
{!! $htmlBody !!}
@isset($button)

@component('mail::button', ['url' => $button['url']])
{{ $button['label'] }}
@endcomponent
@endisset
@endcomponent
