    <dl class="audit-metrics">
        <div class="audit-metric audit-metric--total">
            <dt>Total aktivitas</dt>
            <dd><strong>{{ number_format((int) $summary['total_actions']) }}</strong><span>Sesuai filter aktif</span></dd>
        </div>
        <div class="audit-metric">
            <dt>Input stok</dt>
            <dd><strong>{{ number_format((int) $summary['stock_inputs']) }}</strong><span>Stok masuk</span></dd>
        </div>
        <div class="audit-metric">
            <dt>Pengambilan stok</dt>
            <dd><strong>{{ number_format((int) $summary['stock_withdrawals']) }}</strong><span>Stok keluar</span></dd>
        </div>
        <div class="audit-metric">
            <dt>Pengembalian stok</dt>
            <dd><strong>{{ number_format((int) $summary['delivery_redos']) }}</strong><span>Redo atau Undo</span></dd>
        </div>
    </dl>
