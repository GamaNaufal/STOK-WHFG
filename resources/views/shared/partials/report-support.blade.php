@if(isset($content))
    @include($content)
@else
    <div data-report-support @isset($target) data-report-support-target="{{ $target }}" @endisset @if($loadOnOpen ?? false) data-report-support-on-open @endif @if($autoLoad ?? false) data-report-support-autoload @endif>
        @isset($placeholderView)
            @include($placeholderView)
        @endisset
        <a href="{{ $fallbackUrl }}" data-report-support-url="{{ $supportUrl }}" @if($autoLoad ?? false) hidden @endif>{{ $label }}</a>
        @if($autoLoad ?? false)
            <noscript><a href="{{ $fallbackUrl }}">{{ $label }}</a></noscript>
        @endif
        <span @class(['small', 'visually-hidden' => $autoLoad ?? false]) role="status" data-report-support-status></span>
    </div>
@endif
