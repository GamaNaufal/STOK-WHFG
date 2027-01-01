@if(isset($content))
    @include($content)
@else
    <div data-report-support data-report-support-url="{{ $supportUrl }}"
         @isset($target) data-report-support-target="{{ $target }}" @endisset
         @if($loadOnOpen ?? false) data-report-support-on-open @endif
         @if($autoLoad ?? false) data-report-support-autoload @endif>
        @isset($placeholderView)
            <div data-report-placeholder>@include($placeholderView)</div>
        @endisset
        <span class="small visually-hidden" role="status" data-report-support-status></span>
        <noscript><a href="{{ $fallbackUrl }}">{{ $label }}</a></noscript>
    </div>
@endif
