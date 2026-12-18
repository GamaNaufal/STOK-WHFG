<div id="stock-bulk-delete" data-csrf="{{ csrf_token() }}"
     @if($canDeleteBoxes) data-preview="{{ route($routePrefix.'-preview') }}" data-confirm="{{ route($routePrefix.'-confirm') }}" @endif
     @if($canMoveBoxes)
         data-move-destinations="{{ route($moveRoutePrefix.'-destinations') }}"
         data-move-preview="{{ route($moveRoutePrefix.'-preview') }}"
         data-move-confirm="{{ route($moveRoutePrefix.'-confirm') }}"
     @endif
     data-storage-key="stock-box-deletion.{{ auth()->id() }}.{{ $routePrefix }}"
     data-limit="{{ \App\Services\StockBoxDeletionBatch::LIMIT }}">
    <p class="alert alert-success" data-bulk-result role="status" tabindex="-1" hidden></p>
    @if($canDeleteBoxes)
    <dialog class="stock-bulk-dialog" aria-labelledby="stock-bulk-title" data-bulk-delete-dialog>
        <form data-bulk-confirm>
            <h2 class="h5" id="stock-bulk-title" tabindex="-1">Tinjau Penghapusan Box</h2>
            <p data-bulk-summary></p>
            <p data-bulk-locations hidden></p>
            <div class="stock-bulk-review-table" role="region" aria-label="Rincian box yang ditinjau" tabindex="0">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">ID Box</th><th scope="col">Nomor Part</th><th scope="col">PCS</th><th scope="col">Pallet / Lokasi</th><th scope="col">Hasil Tinjauan</th></tr></thead>
                    <tbody data-bulk-rows></tbody>
                </table>
            </div>
            <div class="mt-3" data-bulk-reason-field>
                <label for="stock-bulk-reason" class="form-label">Alasan Penghapusan</label>
                <textarea id="stock-bulk-reason" class="form-control" rows="2" required minlength="3" maxlength="500"></textarea>
            </div>
            <p class="stock-bulk-message mt-3" role="alert" data-bulk-confirm-error tabindex="-1" hidden></p>
            <div class="stock-bulk-actions mt-3">
                <button type="button" class="btn btn-outline-secondary" data-bulk-close>Kembali Ke Pilihan</button>
                <button class="btn btn-danger" type="submit" data-bulk-submit>Hapus Box</button>
            </div>
        </form>
    </dialog>
    @endif
    @if($canMoveBoxes)
        @include('shared.partials.stock-bulk-move-dialog')
    @endif
</div>
