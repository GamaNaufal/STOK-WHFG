@foreach($detail['tables'] as $table)
    <section class="audit-detail-section" aria-labelledby="auditTableLabel{{ $log->id }}-{{ $loop->index }}">
        <div class="audit-detail-section-heading">
            <{{ $tableHeading ?? 'h6' }} id="auditTableLabel{{ $log->id }}-{{ $loop->index }}">{{ $table['title'] }}</{{ $tableHeading ?? 'h6' }}>
            <span>{{ number_format(count($table['rows'])) }} baris</span>
        </div>
        @if(!empty($table['caption']))<p>{{ $table['caption'] }}</p>@endif
        <p class="audit-detail-table-hint">Geser tabel untuk melihat semua kolom.</p>
        <div class="table-responsive audit-detail-table-scroll" tabindex="0" role="region" aria-labelledby="auditTableLabel{{ $log->id }}-{{ $loop->index }}">
            <table class="table table-sm audit-detail-table mb-0">
                <caption class="visually-hidden">{{ $table['title'] }}</caption>
                <thead><tr>@foreach($table['columns'] as $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach($table['rows'] as $row)
                        <tr class="{{ $table['styles'][$loop->index] ?? '' }}">
                            @foreach($row as $value)<td @class(['audit-reason' => isset($table['styles']) && $loop->last])>{{ $value }}</td>@endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endforeach
