<div class="audit-metrics audit-metrics--placeholder" aria-hidden="true">
    @for($i = 0; $i < 4; $i++)
        <div @class(['audit-metric', 'audit-metric--total' => $i === 0])>
            <span></span>
            <span></span>
            <span></span>
        </div>
    @endfor
</div>
