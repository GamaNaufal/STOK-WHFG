<!-- STEP 3: Input Lokasi -->
<div id="step-3" style="display: none;">
    <div class="card" style="border: 2px solid #e5e7eb; border-radius: 12px; overflow: hidden;">
        <div class="app-section-heading card-header" style="background: linear-gradient(135deg, #0C7779 0%, #249E94 100%);
                                        color: white;
                                        border: none;
                                        padding: 20px;
                                        font-weight: 600;
                                        font-size: 15px;">
            <i class="bi bi-pin-map"></i> 2. Tentukan Tujuan dan Simpan Stok
        </div>
        <div class="card-body" style="padding: 24px;">
            <label class="form-label fw-bold" style="font-size: 15px; color: #333; margin-bottom: 12px;">
                <i class="bi bi-boxes" style="color: #0C7779;"></i> Pilih Mode Pallet
            </label>

            <div class="mb-4 p-3" style="background: #f8fafc; border: 2px solid #e2e8f0; border-radius: 10px;">
                <div class="d-flex flex-wrap gap-3 mb-3">
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="palletMode" id="palletModeNew" value="new" checked>
                        <label class="form-check-label" for="palletModeNew">Buat pallet baru</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="palletMode" id="palletModeExisting" value="existing">
                        <label class="form-check-label" for="palletModeExisting">Gunakan pallet existing</label>
                    </div>
                </div>

                <div id="existingPalletPicker" class="position-relative" style="display: none;">
                    <div class="input-group">
                        <span class="input-group-text bg-white border-end-0" style="border: 2px solid #e5e7eb; border-right: none; border-radius: 10px 0 0 10px;"><i class="bi bi-search"></i></span>
                        <input aria-label="Cari pallet existing" type="text" id="existingPalletSearchInput" class="form-control border-start-0 border-end-0"
                               placeholder="Cari nomor pallet (contoh: PLT-001)..." autocomplete="off"
                               style="border-top: 2px solid #e5e7eb; border-bottom: 2px solid #e5e7eb; padding: 10px 12px;">
                    </div>
                    <input type="hidden" id="selectedExistingPalletId">
                    <input type="hidden" id="selectedExistingPalletText">

                    <div id="existingPalletSearchResults" class="list-group position-absolute w-100 shadow mt-1" style="z-index: 1000; display: none; max-height: 220px; overflow-y: auto;"></div>

                    <small class="form-text text-muted mt-2 d-block" style="font-size: 13px;">
                        <i class="bi bi-info-circle"></i> Pilih pallet existing dari daftar hasil pencarian (klik langsung item pallet).
                    </small>
                </div>
            </div>

            <label class="form-label fw-bold" style="font-size: 15px; color: #333; margin-bottom: 12px;">
                <i class="bi bi-geo-alt" style="color: #0C7779;"></i> Lokasi Penyimpanan
            </label>

            <!-- Searchable Location Input -->
            <div class="position-relative" id="locationPickerSection">
                <div class="input-group">
                    <span class="input-group-text bg-white border-end-0" style="border: 2px solid #e5e7eb; border-right: none; border-radius: 10px 0 0 10px;"><i class="bi bi-search"></i></span>
                    <input aria-label="Lokasi Penyimpanan" aria-describedby="locationStatusText" type="search" id="locationSearchInput" class="form-control form-control-lg border-start-0 border-end-0"
                           placeholder="Pilih atau ketik kode lokasi..." autocomplete="off"
                           style="border-top: 2px solid #e5e7eb; border-bottom: 2px solid #e5e7eb; padding: 12px 16px; font-size: 16px;">
                    <button class="btn btn-outline-secondary border-start-0" type="button" id="locationDropdownBtn" aria-label="Tampilkan pilihan lokasi"
                            style="border-color: #e5e7eb; border-top: 2px solid #e5e7eb; border-bottom: 2px solid #e5e7eb; border-right: 2px solid #e5e7eb; border-radius: 0 10px 10px 0;">
                        <i class="bi bi-chevron-down"></i>
                    </button>
                    <input type="hidden" id="selectedLocationId" name="location_id">
                    <input type="hidden" id="selectedLocationCode" name="warehouse_location">
                </div>

                <!-- Dropdown Results -->
                <div id="locationSearchResults" class="list-group position-absolute w-100 shadow mt-1" style="z-index: 1000; display: none; max-height: 200px; overflow-y: auto;">
                    <!-- Items will be populated via JS -->
                </div>
            </div>

            <small class="text-muted d-block mt-3" style="font-size: 14px;" id="locationStatusText">
                <i class="bi bi-info-circle"></i> Untuk pallet baru: pilih lokasi kosong dari dropdown. Untuk pallet existing: lokasi boleh dikosongkan (akan pakai lokasi pallet saat ini).
            </small>

            <!-- Date Input Section -->
            <div class="mt-4 p-3" style="background: #f0fdf4; border: 2px solid #86efac; border-radius: 10px;">
                <label class="form-label fw-bold" style="font-size: 15px; color: #166534; margin-bottom: 12px;">
                    <i class="bi bi-calendar-event" style="color: #22c55e;"></i> Tanggal Input Box & Pallet
                </label>
                <div class="input-group">
                    <span class="input-group-text" style="border: 2px solid #86efac; background: white;">
                        <i class="bi bi-calendar3"></i>
                    </span>
                    <input aria-label="Tanggal Input Box dan Pallet" type="date" id="inputDateField" class="form-control"
                           style="border: 2px solid #86efac; padding: 10px 12px;"
                           max="{{ date('Y-m-d') }}">
                </div>
                <small class="form-text text-muted d-block mt-2" style="font-size: 13px; color: #166534;">
                    <i class="bi bi-info-circle"></i> Opsional: Jika kosong, akan otomatis menggunakan hari ini dengan jam saat ini.
                </small>
            </div>

            <div id="stockActionError" class="alert alert-danger mt-3" role="alert" tabindex="-1" style="display: none;"></div>

            <!-- Action Buttons -->
            <div class="stock-input-actions mt-4">
                <button type="button" class="btn btn-lg" id="cancel-btn" data-permission="stock_input_clear"
                        style="background: #6b7280;
                               color: white;
                               border: none;
                               padding: 14px 28px;
                               border-radius: 10px;
                               font-weight: 600;
                               font-size: 15px;
                               transition: all 0.3s ease;">
                    <i class="bi bi-x-circle"></i> Batal
                </button>
                <button type="button" class="btn btn-lg" id="print-pallet-btn" data-permission="stock_input_print"
                       style="background: linear-gradient(135deg, #f59e0b 0%, #f97316 100%);
                           color: white;
                           border: none;
                               padding: 14px 28px;
                               border-radius: 10px;
                               font-weight: 600;
                               font-size: 15px;
                           transition: all 0.3s ease;
                           box-shadow: 0 4px 12px rgba(245, 158, 11, 0.22);">
                    <i class="bi bi-printer"></i> Print Keterangan Pallet
                </button>
                @if(auth()->user()->canAccess('stock_input_print'))
                    <a class="btn btn-lg btn-outline-primary" id="print-current-pallet-label" target="_blank" rel="noopener" hidden>
                        <i class="bi bi-printer" aria-hidden="true"></i> Cetak Label
                    </a>
                @endif
                <button type="button" class="btn btn-lg" id="save-btn" data-permission="stock_input_save"
                        style="background: linear-gradient(135deg, #0C7779 0%, #249E94 100%);
                               color: white;
                               border: none;
                               padding: 14px 28px;
                               border-radius: 10px;
                               font-weight: 600;
                               font-size: 15px;
                               transition: all 0.3s ease;
                               box-shadow: 0 4px 12px rgba(12, 119, 121, 0.2);">
                    <i class="bi bi-check-circle"></i> Simpan Stok
                </button>
            </div>
        </div>
    </div>
</div>
