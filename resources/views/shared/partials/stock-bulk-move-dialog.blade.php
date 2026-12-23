<dialog class="stock-bulk-dialog" aria-labelledby="stock-bulk-move-title" data-bulk-move-dialog>
    <h2 class="h5" id="stock-bulk-move-title" tabindex="-1">Pindahkan Box</h2>
    <form data-bulk-move-search class="stock-bulk-move-search">
        <div class="flex-grow-1">
            <label class="form-label" for="stock-bulk-move-query">Cari pallet tujuan</label>
            <input class="form-control" id="stock-bulk-move-query" type="search" maxlength="100" placeholder="Kode pallet atau lokasi">
        </div>
        <button class="btn btn-outline-primary" type="submit">Cari Pallet</button>
    </form>
    <form data-bulk-move-review class="mt-3">
        <label for="stock-bulk-move-target" class="form-label">Pallet tujuan</label>
        <select data-search-select class="form-select" id="stock-bulk-move-target" data-bulk-move-target required></select>
        <p class="form-text mb-2" role="status" data-bulk-move-search-status></p>
        <button type="submit" class="btn btn-primary" data-bulk-move-preview disabled>Tinjau Pemindahan</button>
    </form>
    <section class="mt-3" data-bulk-move-details aria-labelledby="stock-bulk-move-review-title" hidden>
        <h3 class="h6" id="stock-bulk-move-review-title" tabindex="-1">Tinjauan pemindahan</h3>
        <p data-bulk-move-summary></p>
        <p data-bulk-move-capacity></p>
        <div class="stock-bulk-review-table" role="region" aria-label="Box menurut pallet asal" tabindex="0">
            <table class="table table-sm mb-0" data-bulk-move-rows>
                <thead><tr><th scope="col">ID Box</th><th scope="col">Nomor Part</th><th scope="col">PCS</th><th scope="col">Hasil Tinjauan</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
        @include('shared.partials.stock-bulk-review-pages')
    </section>
    <p class="stock-bulk-message mt-3" role="alert" data-bulk-move-error tabindex="-1" hidden></p>
    <form data-bulk-move-submit-form class="mt-3">
        <div class="form-check mb-3" data-bulk-move-physical-field hidden>
            <input class="form-check-input" id="stock-bulk-move-physical" type="checkbox" data-bulk-move-physical>
            <label class="form-check-label" for="stock-bulk-move-physical">Semua box sudah berada di pallet tujuan.</label>
        </div>
        <div class="stock-bulk-actions">
            <button type="button" class="btn btn-outline-secondary" data-bulk-move-close>Kembali ke Pilihan</button>
            <button type="submit" class="btn btn-primary" data-bulk-move-submit hidden disabled></button>
        </div>
    </form>
</dialog>
