<div class="ui-skeleton-rows" aria-hidden="true">
    @for($rowIndex = 0; $rowIndex < 4; $rowIndex++)
        <div>
            @for($columnIndex = 0; $columnIndex < 4; $columnIndex++)
                <span class="ui-skeleton"></span>
            @endfor
        </div>
    @endfor
</div>
