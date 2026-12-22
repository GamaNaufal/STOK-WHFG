<div class="modal" id="pallet-print-modal" tabindex="-1" aria-labelledby="pallet-print-title" aria-hidden="true"
    data-print-total="{{ $planning->pallets->count() }}">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="GET" target="_blank" rel="noopener">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="pallet-print-title">Cetak pallet</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body row gx-2 mx-0 align-items-end">
                <div class="col">
                    <label class="form-label" for="pallet-print-number">Nomor pallet</label>
                    <input class="form-control" id="pallet-print-number" name="print_number" type="number"
                        inputmode="numeric" min="1" max="9007199254740991" step="1" required>
                </div>
                <span class="col-auto pb-2" aria-hidden="true">OF</span>
                <div class="col">
                    <label class="form-label" for="pallet-print-total">Total pallet</label>
                    <input class="form-control" id="pallet-print-total" name="print_total" type="number"
                        inputmode="numeric" min="1" max="9007199254740991" step="1" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary">Buka pratinjau cetak</button>
            </div>
        </form>
    </div>
</div>
@push('scripts')
<script src="{{ asset('js/pages/export-pallet-print-modal.js') }}?v={{ filemtime(public_path('js/pages/export-pallet-print-modal.js')) }}"></script>
@endpush
