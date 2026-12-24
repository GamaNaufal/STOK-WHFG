@if(isset($content))
    @include($content)
@else
    <div data-report-support @isset($target) data-report-support-target="{{ $target }}" @endisset>
        <a href="{{ $fallbackUrl }}" data-report-support-url="{{ $supportUrl }}">{{ $label }}</a>
        <span class="small" role="status" data-report-support-status></span>
    </div>
@endif
