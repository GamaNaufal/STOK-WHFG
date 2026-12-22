<div id="opname-notices" data-url="{{ route('stock-opname-notices') }}" data-user="{{ auth()->id() }}">
    <div class="opname-countdown-dock" data-opname-dock hidden></div>
    <div class="modal opname-notice-modal" id="opname-notice-modal" tabindex="-1" aria-labelledby="opname-notice-title"
        aria-describedby="opname-notice-message" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title fs-4" id="opname-notice-title">Stock Opname akan dimulai</h2>
                    <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Kecilkan pengumuman"></button>
                </div>
                <div class="modal-body">
                    <p id="opname-notice-message">Selesaikan penerimaan, pemindahan, picking, dan pengiriman di lingkup berikut sebelum stok terkunci.</p>
                    <div class="opname-countdown-list" data-opname-notice-list></div>
                </div>
                <div class="modal-footer">
                    <button class="btn btn-outline-primary" type="submit" form="opname-start-form" data-opname-notice-start hidden>Mulai sekarang</button>
                    <button class="btn btn-primary" type="button" data-bs-dismiss="modal">Kecilkan</button>
                </div>
            </div>
        </div>
    </div>
    <template data-opname-modal-timer>
        <div class="opname-countdown-card">
            <span data-opname-label></span>
            <strong class="opname-countdown-clock" data-opname-clock role="timer" aria-live="off"></strong>
        </div>
    </template>
    <template data-opname-dock-timer>
        <button class="opname-countdown-chip" type="button" aria-haspopup="dialog" aria-controls="opname-notice-modal">
            <i class="bi bi-clock" aria-hidden="true"></i>
            <span data-opname-label></span>
            <strong class="opname-countdown-clock" data-opname-clock role="timer" aria-live="off"></strong>
        </button>
    </template>
</div>
