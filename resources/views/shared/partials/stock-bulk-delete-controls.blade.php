<div class="stock-bulk-toolbar" data-bulk-toolbar hidden>
    <div class="stock-bulk-actions">
        <strong role="status" data-bulk-count>0 box dipilih</strong>
        <button type="button" class="btn btn-outline-secondary" data-bulk-paste-toggle
                aria-expanded="false" aria-controls="stock-bulk-paste">Tempel Daftar ID</button>
        <button type="button" class="btn btn-outline-secondary" data-bulk-clear>Kosongkan Pilihan</button>
        @if($canMoveBoxes)
            <button type="button" class="btn btn-primary" data-bulk-move-open disabled>Pindahkan Box</button>
        @endif
        @if($canDeleteBoxes)
            <button type="button" class="btn btn-outline-danger" data-bulk-review disabled>Tinjau Penghapusan</button>
        @endif
    </div>
    <form id="stock-bulk-paste" class="stock-bulk-paste" data-bulk-paste hidden>
        <label for="stock-bulk-numbers" class="form-label">Daftar ID Box</label>
        <textarea id="stock-bulk-numbers" class="form-control" rows="3" maxlength="26000"
                  aria-describedby="stock-bulk-paste-help" spellcheck="false"></textarea>
        <p id="stock-bulk-paste-help" class="form-text">Tempel kolom ID Box dari Excel atau pisahkan ID dengan koma. Pertahankan nol di depan.</p>
        <button class="btn btn-outline-primary" type="submit">Tambahkan Ke Pilihan</button>
    </form>
    <p class="stock-bulk-message" role="alert" data-bulk-error hidden></p>
</div>
