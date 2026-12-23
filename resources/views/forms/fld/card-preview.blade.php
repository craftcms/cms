@php
    /**
     * @var string $thumbAlignment
     * @var string|null $coverSrc
     * @var array $coverLuminance
     * @var boolean $showThumb
     * @var string $thumbnailHtml
     * @var string $headingHtml
     * @var string $bodyHtml
     * @var string|null $statusIndicatorHtml
     * @var string|null $sampleThumbHtml
     * @var string $labelText
     * @var bool $showHeader
     * @var string $headerHtml
     */
@endphp

{{-- A sample chip, as the element's chips show, with the card's thumbnail
     and status but not its attributes --}}
<craft-chip
    class="cvd-chip"
    @if ($showThumb) show-thumb @endif
    @if ($statusIndicatorHtml) show-status @endif
>
    @if ($statusIndicatorHtml)
        <div slot="status" data-cvd-status>{!! $statusIndicatorHtml !!}</div>
    @endif
    @if ($sampleThumbHtml)
        <div slot="thumbnail">{!! $sampleThumbHtml !!}</div>
    @elseif ($showThumb)
        <div slot="thumbnail" class="cvd-chip-thumbnail">{!! $thumbnailHtml !!}</div>
    @endif
    <div><a class="label-link" href="#" aria-disabled="true">{{ $labelText }}</a></div>
</craft-chip>

{{-- With the Cover thumb style, a sample image covers the card in place of
     the thumbnail column --}}
<craft-card
    thumb-alignment="{{$thumbAlignment}}"
    @if ($coverSrc)
        cover-src="{{ $coverSrc }}"
        luminance="{{ json_encode($coverLuminance) }}"
    @endif
>
    @if ($showHeader)
        <div slot="header-content">{!! $headerHtml !!}</div>
    @endif

    @unless ($coverSrc)
        @if ($sampleThumbHtml)
            <div slot="thumbnail" class="card-thumb">{!! $sampleThumbHtml !!}</div>
        @elseif ($showThumb)
            <div slot="thumbnail" class="cvd-thumbnail">{!! $thumbnailHtml !!}</div>
        @endif
    @endunless

    {{-- The same parts as an element card's content (`ElementHtml::cardContentHtml()`),
         so it's laid out and spaced the same --}}
    <div class="card-content">
        <div class="card-heading">{!! $headingHtml !!}</div>
        {!! $bodyHtml !!}
    </div>
</craft-card>
