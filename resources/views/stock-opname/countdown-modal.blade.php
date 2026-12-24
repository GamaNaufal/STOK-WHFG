<div class="modal" id="opname-announce-modal" tabindex="-1" aria-labelledby="opname-announce-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="POST" action="{{ $countdownAction }}">
            @csrf
            <input type="hidden" name="request_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            @if(isset($countdownRevision))
                <input type="hidden" name="scan_revision" value="{{ $countdownRevision }}">
            @endif
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="opname-announce-title">{{ $countdownTitle }}</h2>
                <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="opname-delay-minutes">Waktu sebelum stok dikunci</label>
                <div class="input-group">
                    <input class="form-control" id="opname-delay-minutes" name="delay_minutes" type="number" inputmode="numeric"
                        min="1" max="1440" step="1" value="{{ old('delay_minutes') }}" required aria-describedby="opname-announcement-help">
                    <span class="input-group-text" aria-hidden="true">menit</span>
                </div>
                <p class="form-text mb-0 mt-2" id="opname-announcement-help">{{ $countdownHelp }}</p>
            </div>
            <div class="modal-footer">
                <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Batal</button>
                <button class="btn btn-primary" type="submit">Kirim pengumuman</button>
            </div>
        </form>
    </div>
</div>
