(function () {
    const config = window.stockInputConfig || {};

    const barcodeInput = document.getElementById("barcodeInput");
    const partInput = document.getElementById("partInput");
    const scanForm = document.getElementById("scanForm");
    const barcodeSubmitBtn = document.getElementById("barcodeSubmitBtn");
    const partSubmitBtn = document.getElementById("partSubmitBtn");
    const infoBox = document.getElementById("info-box");
    const infoText = document.getElementById("info-text");
    const errorMessage = document.getElementById("error-message");
    const errorText = document.getElementById("error-text");
    const step2 = document.getElementById("step-2");
    const step3 = document.getElementById("step-3");
    const palletModeNew = document.getElementById("palletModeNew");
    const palletModeExisting = document.getElementById("palletModeExisting");
    const existingPalletPicker = document.getElementById(
        "existingPalletPicker",
    );
    const existingPalletSearchInput = document.getElementById(
        "existingPalletSearchInput",
    );
    const existingPalletSearchResults = document.getElementById(
        "existingPalletSearchResults",
    );
    const selectedExistingPalletId = document.getElementById(
        "selectedExistingPalletId",
    );
    const selectedExistingPalletText = document.getElementById(
        "selectedExistingPalletText",
    );
    const printPalletBtn = document.getElementById("print-pallet-btn");
    const labelLink = document.getElementById("print-current-pallet-label");

    if (!barcodeInput || !partInput || !scanForm) {
        return;
    }

    let currentPalletId = null;
    let currentPalletHasStoredLocation = false;
    let currentPalletLocationCode = null;
    let currentPalletSource = "new";
    let lastScannedCode = null;
    let lastScanTime = 0;
    let existingPalletSearchTimeout;
    let isSelectingExistingPallet = false;
    let isSaving = false;
    let isScanning = false;
    let isClearing = false;
    let scanStarted = false;
    let previewPalletId = null;
    let previewRevision = 0;

    function setLabelDestination(url = "") {
        if (!labelLink) return;
        labelLink.hidden = !url;
        if (url) labelLink.href = url;
        else labelLink.removeAttribute("href");
    }

    function validateBarcodeInput(barcode) {
        if (isScanning) return null;

        if (!barcode) {
            showBarcodeError("Scan atau ketik ID Box terlebih dahulu.");
            barcodeInput.focus();
            return null;
        }

        if (!/^[0-9]{8}$/.test(barcode)) {
            showBarcodeError("ID Box harus tepat 8 angka.");
            barcodeInput.value = "";
            barcodeInput.focus();
            return null;
        }

        return barcode;
    }

    function showPostSaveBannerIfAny() {
        const popup = document.getElementById("postSavePopup");
        const popupText = document.getElementById("postSavePopupText");
        if (!popup || !popupText) {
            return;
        }

        const message = sessionStorage.getItem("stockInputPostSaveMessage");
        if (!message) {
            return;
        }

        popupText.textContent = message;
        popup.style.display = "block";
        sessionStorage.removeItem("stockInputPostSaveMessage");

        setTimeout(() => {
            popup.style.display = "none";
        }, 1800);
    }

    function setPalletModeUI(mode) {
        if (existingPalletPicker) {
            existingPalletPicker.style.display =
                mode === "existing" ? "block" : "none";
        }

        const locationPickerSection = document.getElementById(
            "locationPickerSection",
        );
        const locationSearchInput = document.getElementById(
            "locationSearchInput",
        );
        const selectedLocationId =
            document.getElementById("selectedLocationId");
        const selectedLocationCode = document.getElementById(
            "selectedLocationCode",
        );
        const locationStatusText =
            document.getElementById("locationStatusText");

        if (mode === "existing") {
            if (locationPickerSection) {
                locationPickerSection.style.display = "none";
            }
            if (locationSearchInput) {
                locationSearchInput.value = "";
            }
            if (selectedLocationId) {
                selectedLocationId.value = "";
            }
            if (selectedLocationCode) {
                selectedLocationCode.value = "";
            }
            if (locationStatusText) {
                locationStatusText.innerHTML =
                    '<i class="bi bi-info-circle"></i> Mode pallet existing aktif. Lokasi akan mengikuti lokasi pallet yang dipilih.';
            }
            return;
        }

        if (locationPickerSection) {
            locationPickerSection.style.display = "block";
        }
        if (locationStatusText) {
            locationStatusText.innerHTML =
                '<i class="bi bi-info-circle"></i> Untuk pallet baru: pilih lokasi kosong dari dropdown. Untuk pallet existing: lokasi boleh dikosongkan (akan pakai lokasi pallet saat ini).';
        }
    }

    function showBarcodeStatus(text) {
        barcodeInput.removeAttribute("aria-invalid");
        const statusEl = document.getElementById("barcode-status");
        document.getElementById("barcode-status-text").textContent = text;
        statusEl.style.display = "block";
        document.getElementById("barcode-error").style.display = "none";
    }

    function showBarcodeError(text) {
        barcodeInput.setAttribute("aria-invalid", "true");
        const errorEl = document.getElementById("barcode-error");
        document.getElementById("barcode-error-text").textContent = text;
        errorEl.style.display = "block";
        document.getElementById("barcode-status").style.display = "none";
        window.ScanFeedback?.error();
    }

    function showPartStatus(text) {
        partInput.removeAttribute("aria-invalid");
        const statusEl = document.getElementById("part-status");
        document.getElementById("part-status-text").textContent = text;
        statusEl.style.display = "block";
        document.getElementById("part-error").style.display = "none";
    }

    function showPartError(text) {
        partInput.setAttribute("aria-invalid", "true");
        const errorEl = document.getElementById("part-error");
        document.getElementById("part-error-text").textContent = text;
        errorEl.style.display = "block";
        document.getElementById("part-status").style.display = "none";
        window.ScanFeedback?.error();
    }

    function applyScanStep(step, { focus = false, pendingBoxNumber = null } = {}) {
        const normalizedStep =
            step === "part" ? "part" : step === "barcode" ? "barcode" : null;
        if (!normalizedStep) {
            return;
        }

        const expectPart = normalizedStep === "part";
        barcodeInput.disabled = expectPart;
        partInput.disabled = !expectPart;
        if (barcodeSubmitBtn) barcodeSubmitBtn.disabled = expectPart;
        if (partSubmitBtn) partSubmitBtn.disabled = !expectPart;

        if (!expectPart) {
            document.getElementById("barcode-status").style.display = "none";
        } else if (pendingBoxNumber) {
            showBarcodeStatus(
                "✓ Box: " + pendingBoxNumber + " | Lanjut scan No Part",
            );
        }

        if (focus) (expectPart ? partInput : barcodeInput).focus();
    }

    function syncScanStateFromPayload(
        payload,
        { focus = false, showPendingStatus = false } = {},
    ) {
        if (
            !payload ||
            (payload.expected_step !== "part" &&
                payload.expected_step !== "barcode")
        ) {
            return false;
        }

        applyScanStep(payload.expected_step, {
            focus,
            pendingBoxNumber:
                showPendingStatus && payload.expected_step === "part"
                    ? payload.pending_box_number || null
                    : null,
        });
        return true;
    }

    function formatErrorWithPendingBox(message, payload) {
        const text = String(message || "Terjadi kesalahan");
        const pendingBoxNumber = payload?.pending_box_number;
        if (
            payload?.expected_step === "part" &&
            pendingBoxNumber &&
            !text.includes(pendingBoxNumber)
        ) {
            return `${text} (Box pending: ${pendingBoxNumber})`;
        }
        return text;
    }

    function showError(message) {
        errorText.textContent = message;
        const actionError = document.getElementById("stockActionError");
        if (actionError && step3.style.display !== "none") {
            actionError.textContent = message;
            actionError.style.display = "block";
            actionError.focus();
            errorMessage.style.display = "none";
        } else {
            errorMessage.style.display = "block";
        }
        infoBox.style.display = "none";
        window.ScanFeedback?.error();
    }

    function clearActionError() {
        const actionError = document.getElementById("stockActionError");
        if (actionError) actionError.style.display = "none";
    }

    async function readResponse(response) {
        let data;
        try { data = await response.json(); }
        catch { throw new Error("Respons server tidak dapat dibaca. Silakan coba lagi."); }
        if (!response.ok || data?.success === false) {
            throw new Error(data?.message || "Permintaan gagal. Silakan coba lagi.");
        }
        return data;
    }

    function showInfo(message) {
        clearActionError();
        infoText.textContent = message;
        infoBox.style.display = "block";
        errorMessage.style.display = "none";
    }

    function escapeHtml(input) {
        return String(input ?? "")
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    function renderAndPrintPalletInfo(pallet) {
        const boxes = Array.isArray(pallet?.boxes_for_print)
            ? pallet.boxes_for_print
            : Array.isArray(pallet?.boxes)
              ? pallet.boxes
              : [];
        const totalBoxesCombined = Number(
            pallet?.total_boxes_combined ?? boxes.length,
        );
        const totalBoxesExisting = Number(pallet?.total_boxes_existing ?? 0);
        const totalBoxesPending = Number(pallet?.total_boxes_pending ?? 0);
        const rowsHtml = boxes.length
            ? boxes
                  .map(
                      (box) => `
                <tr>
                    <td>${escapeHtml(box.box_number || "-")}</td>
                    <td>${escapeHtml(box.part_number || "-")}</td>
                    <td>${escapeHtml(box.pcs_quantity ?? "-")}</td>
                    <td>${escapeHtml(box.qty_box ?? "-")}${box.is_not_full ? " (Not Full)" : ""}</td>
                </tr>
            `,
                  )
                  .join("")
            : '<tr><td colspan="4" style="text-align:center;">Belum ada box yang diinput.</td></tr>';

        const printWindow = window.open("", "_blank");
        if (!printWindow) {
            showError("Popup diblokir browser. Izinkan popup untuk mencetak.");
            return;
        }

        const printedAt = new Date().toLocaleString("id-ID");
        const documentHtml = `
            <!doctype html>
            <html>
            <head>
                <meta charset="utf-8" />
                <title>Keterangan Pallet ${escapeHtml(pallet?.pallet_number || "")}</title>
                <link rel="stylesheet" media="print" href="${escapeHtml(config.browserPrintCssUrl)}" />
                <style>
                    body { font-family: Arial, sans-serif; margin: 24px; color: #111827; }
                    .company-letterhead {
                        display: flex;
                        align-items: center;
                        gap: 16px;
                        border-bottom: 2px solid #111827;
                        padding-bottom: 10px;
                        margin-bottom: 12px;
                    }
                    .letterhead-logo img { width: 82px; max-height: 82px; object-fit: contain; }
                    .letterhead-info { flex: 1; text-align: center; line-height: 1.35; font-size: 12px; color: #111827; }
                    .letterhead-info .company-name { font-size: 24px; font-weight: 700; letter-spacing: 0.3px; }
                    h1 { margin: 0 0 14px 0; font-size: 20px; }
                    .meta { margin-bottom: 14px; line-height: 1.7; }
                    .meta strong { display: inline-block; min-width: 130px; }
                    table { width: 100%; border-collapse: collapse; font-size: 12px; }
                    th, td { border: 1px solid #d1d5db; padding: 8px; text-align: left; }
                    thead th { background: #f3f4f6; }
                    .footer { margin-top: 12px; color: #6b7280; font-size: 11px; }
                </style>
            </head>
            <body>
                <div class="company-letterhead">
                    <div class="letterhead-logo">
                        <img src="${window.location.origin}/logo.png" alt="Company Logo" />
                    </div>
                    <div class="letterhead-info">
                        <div class="company-name">PT. YAMATOGOMU INDONESIA</div>
                        <div>Kawasan Industri Indotaisei</div>
                        <div>Blok K - 6, Cikampek</div>
                        <div>Jawa Barat - Indonesia 41373</div>
                        <div>Phone : 0264 - 351216, 351217&nbsp;&nbsp;Fax : 0264 - 351137</div>
                    </div>
                </div>
                <h1>Keterangan Pallet</h1>
                <div class="meta">
                    <div><strong>No Pallet</strong>: ${escapeHtml(pallet?.pallet_number || "-")}</div>
                    <div><strong>Lokasi</strong>: ${escapeHtml(pallet?.warehouse_location || "-")}</div>
                    <div><strong>Total Box (Gabungan)</strong>: ${escapeHtml(totalBoxesCombined)}</div>
                    <div><strong>Box Existing</strong>: ${escapeHtml(totalBoxesExisting)}</div>
                    <div><strong>Box Tambahan (Pending)</strong>: ${escapeHtml(totalBoxesPending)}</div>
                    <div><strong>Sumber Pallet</strong>: ${escapeHtml(pallet?.source || "new")}</div>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th>ID Box</th>
                            <th>No Part</th>
                            <th>PCS</th>
                            <th>Qty Box</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${rowsHtml}
                    </tbody>
                </table>
                <div class="footer">Dicetak pada: ${escapeHtml(printedAt)}</div>
                <script>
                    window.onload = function() { window.print(); };
                <\/script>
            </body>
            </html>
        `;

        printWindow.document.open();
        printWindow.document.write(documentHtml);
        printWindow.document.close();
    }

    function printCurrentPalletInfo() {
        if (!currentPalletId) {
            showError("Belum ada pallet aktif untuk dicetak.");
            return;
        }

        fetch(config.getPalletDataUrl, {
            headers: {
                "X-CSRF-TOKEN": config.csrfToken,
            },
        })
            .then(readResponse)
            .then((data) => {
                if (!data.success || !data.pallet) {
                    throw new Error(
                        data.message || "Data pallet tidak ditemukan.",
                    );
                }
                renderAndPrintPalletInfo(data.pallet);
            })
            .catch((error) => {
                showError("Gagal menyiapkan data print: " + error.message);
            });
    }

    const showConfirm = ({ title, message, confirmText, onConfirm }) => {
        WarehouseAlert.confirm({
            title: title,
            message: message,
            confirmText: confirmText,
            confirmColor: "#0C7779",
            onConfirm: onConfirm,
        });
    };

    function renderPalletSummary(pallet) {
        if (palletModeExisting?.checked
            && Number(selectedExistingPalletId?.value) === Number(pallet.id)
            && Object.hasOwn(pallet, "label_url")) {
            setLabelDestination(pallet.label_url);
        }
        currentPalletId = pallet.id;
        currentPalletHasStoredLocation =
            !!pallet.has_stock_location;
        currentPalletLocationCode =
            pallet.warehouse_location || null;
        currentPalletSource = pallet.source || "new";
        document.getElementById(
            "display_pallet_number",
        ).textContent = pallet.pallet_number;
        const palletSaveStatus = document.getElementById("palletSaveStatus");
        if (palletSaveStatus) {
            if (pallet.has_stock_location) {
                palletSaveStatus.style.background = "#ecfdf5";
                palletSaveStatus.style.border = "2px solid #86efac";
                palletSaveStatus.style.color = "#166534";
                palletSaveStatus.innerHTML = `<i class="bi bi-check-circle"></i> Status pallet: <strong>Sudah tersimpan</strong> di lokasi <strong>${escapeHtml(pallet.warehouse_location || "-")}</strong>`;
            } else {
                palletSaveStatus.style.background = "#fff7ed";
                palletSaveStatus.style.border = "2px solid #fdba74";
                palletSaveStatus.style.color = "#9a3412";
                palletSaveStatus.innerHTML =
                    '<i class="bi bi-clock-history"></i> Status pallet: <strong>Belum tersimpan</strong>';
            }
        }
    }

    function renderBoxCount(count) {
        document.getElementById("box_count").textContent = count;
        const status = document.getElementById("boxInputStatus");
        if (!status) return;

        status.style.background = count ? "#ecfdf5" : "#ecfeff";
        status.style.border = count ? "2px solid #86efac" : "2px solid #67e8f9";
        status.style.color = count ? "#166534" : "#155e75";
        status.innerHTML = count
            ? `<i class="bi bi-check-circle"></i> <strong>${count} box sudah diinput</strong> ke pallet ini.`
            : '<i class="bi bi-info-circle"></i> Belum ada box yang diinput.';
    }

    function createScannedBoxRow(box) {
        const boxRow = document.createElement("div");
        boxRow.className = "row mb-2 p-2 bg-light rounded";
        boxRow.innerHTML = `
            <div class="col-md-3">
                <small class="text-muted">Box</small>
                <div class="fw-bold">${escapeHtml(box.box_number)}</div>
                <span class="badge bg-success mt-1">Sudah diinput</span>
            </div>
            <div class="col-md-3">
                <small class="text-muted">Part</small>
                <div class="fw-bold">${escapeHtml(box.part_number)}</div>
            </div>
            <div class="col-md-3">
                <small class="text-muted">PCS</small>
                <div class="fw-bold">${escapeHtml(box.pcs_quantity)}</div>
            </div>
            <div class="col-md-3">
                <small class="text-muted">Qty Box</small>
                <div class="fw-bold">${escapeHtml(box.qty_box ?? "-")} ${box.is_not_full ? '<span class="badge bg-warning text-dark ms-1">Not Full</span>' : ""}</div>
            </div>
        `;
        return boxRow;
    }

    function renderPalletPreview(pallet) {
        renderPalletSummary(pallet);
        previewPalletId = Number(pallet.id);
        const itemsList = document.getElementById("itemsList");
        itemsList.replaceChildren(...(pallet.boxes || []).map(createScannedBoxRow));
        renderBoxCount(pallet.total_boxes);
    }

    function loadAndDisplayPalletData() {
        const requestRevision = ++previewRevision;
        $.ajax({
            url: config.getPalletDataUrl,
            method: "GET",
            headers: { "X-CSRF-TOKEN": config.csrfToken },
            success: function (data) {
                if (requestRevision === previewRevision && data.success) {
                    renderPalletPreview(data.pallet);
                }
            },
            error: function (xhr) {
                console.error("Error loading pallet data:", xhr);
            },
        });
    }

    function appendConfirmedBox(response) {
        const palletId = Number(response.pallet_id);
        const count = Number(response.boxes_in_pallet);
        const itemsList = document.getElementById("itemsList");

        if (count === 1) {
            previewRevision++;
            renderPalletPreview({
                ...response, id: palletId, source: currentPalletSource,
                boxes: [response], total_boxes: count,
            });
        } else if (previewPalletId === palletId && itemsList.childElementCount === count - 1) {
            previewRevision++;
            itemsList.appendChild(createScannedBoxRow(response));
            renderBoxCount(count);
        } else {
            loadAndDisplayPalletData();
        }
    }

    function scanBarcodeHardware(barcode) {
        if (isScanning) return;
        isScanning = true;
        scanStarted = true;
        document.getElementById("part-status").style.display = "none";
        document.getElementById("part-error").style.display = "none";
        if (barcodeSubmitBtn) barcodeSubmitBtn.disabled = true;
        showBarcodeStatus("Memproses: " + barcode);

        $.ajax({
            url: config.scanBarcodeUrl,
            method: "POST",
            data: {
                _token: config.csrfToken,
                barcode: barcode,
            },
            success: function (response) {
                if (response.success) {
                    window.ScanFeedback?.success();
                    currentPalletId = response.pallet_id;
                    currentPalletHasStoredLocation =
                        !!response.has_stock_location;
                    currentPalletLocationCode =
                        response.warehouse_location || null;
                    showBarcodeStatus(
                        "✓ Box: " +
                            response.box_number +
                            " | Lanjut scan No Part",
                    );

                    applyScanStep(response.expected_step || "part", {
                        focus: true,
                    });

                    document.getElementById("step-2").style.display = "block";
                    document.getElementById("step-3").style.display = "block";
                } else {
                    showBarcodeError(
                        formatErrorWithPendingBox(response.message, response),
                    );
                    if (
                        !syncScanStateFromPayload(response, {
                            focus: true,
                            showPendingStatus: false,
                        })
                    ) {
                        applyScanStep("barcode", { focus: true });
                    }
                }
            },
            complete: function () {
                isScanning = false;
                if (barcodeSubmitBtn) barcodeSubmitBtn.disabled = barcodeInput.disabled;
                if (partSubmitBtn) partSubmitBtn.disabled = partInput.disabled;
            },
            error: function (xhr) {
                const payload = xhr?.responseJSON || null;
                const msg = formatErrorWithPendingBox(
                    payload?.message || "Terjadi kesalahan",
                    payload,
                );
                showBarcodeError(msg);
                if (
                    !syncScanStateFromPayload(payload, {
                        focus: true,
                        showPendingStatus: false,
                    })
                ) {
                    applyScanStep("barcode", { focus: true });
                }
            },
        });
    }

    function validatePartInput(value) {
        if (isScanning) return null;
        const part = value.trim();
        if (!part) {
            showPartError("Scan atau ketik No Part terlebih dahulu.");
            partInput.focus();
            return null;
        }
        return part;
    }

    function scanPartNumber(partNumber) {
        if (isScanning) return;
        isScanning = true;
        scanStarted = true;
        document.getElementById("barcode-error").style.display = "none";
        if (partSubmitBtn) partSubmitBtn.disabled = true;
        showPartStatus("Memproses: " + partNumber);

        $.ajax({
            url: config.scanPartUrl,
            method: "POST",
            data: {
                _token: config.csrfToken,
                part_number: partNumber,
            },
            success: function (response) {
                if (response.success) {
                    window.ScanFeedback?.success();
                    currentPalletHasStoredLocation =
                        !!response.has_stock_location;
                    currentPalletLocationCode =
                        response.warehouse_location || null;
                    showPartStatus("✓ Part sesuai: " + response.part_number + " | Lanjut scan ID Box");
                    applyScanStep(response.expected_step || "barcode", {
                        focus: true,
                    });
                    appendConfirmedBox(response);
                } else {
                    showPartError(response.message);
                    if (
                        !syncScanStateFromPayload(response, {
                            focus: true,
                            showPendingStatus: false,
                        })
                    ) {
                        applyScanStep("part", { focus: true });
                    }
                }
            },
            complete: function () {
                isScanning = false;
                if (barcodeSubmitBtn) barcodeSubmitBtn.disabled = barcodeInput.disabled;
                if (partSubmitBtn) partSubmitBtn.disabled = partInput.disabled;
            },
            error: function (xhr) {
                const payload = xhr?.responseJSON || null;
                const msg = payload?.message || "Terjadi kesalahan";
                showPartError(msg);
                if (
                    !syncScanStateFromPayload(payload, {
                        focus: true,
                        showPendingStatus: false,
                    })
                ) {
                    applyScanStep("part", { focus: true });
                }
            },
        });
    }

    document.addEventListener("DOMContentLoaded", function () {
        showPostSaveBannerIfAny();
        setPalletModeUI("new");
        barcodeInput.focus();
    });

    function searchExistingPallet(query) {
        if (!existingPalletSearchResults || !config.searchExistingPalletUrl) {
            return;
        }

        existingPalletSearchResults.style.display = "block";
        existingPalletSearchResults.innerHTML =
            '<div class="list-group-item text-muted">Mencari pallet...</div>';

        fetch(
            config.searchExistingPalletUrl +
                "?q=" +
                encodeURIComponent(query || ""),
            {
                headers: {
                    "X-CSRF-TOKEN": config.csrfToken,
                },
            },
        )
            .then(readResponse)
            .then((rows) => {
                existingPalletSearchResults.innerHTML = "";

                if (!rows || rows.length === 0) {
                    existingPalletSearchResults.innerHTML =
                        '<div class="list-group-item text-muted">Pallet existing tidak ditemukan.</div>';
                    return;
                }

                rows.forEach((row) => {
                    const item = document.createElement("a");
                    item.href = "#";
                    item.className = "list-group-item list-group-item-action";
                    item.innerHTML = `<div class="d-flex justify-content-between align-items-center">
                                        <strong>${escapeHtml(row.pallet_number)}</strong>
                                        <span class="badge bg-secondary">${escapeHtml(row.total_boxes)} box</span>
                                      </div>
                                      <small class="text-muted">Lokasi: ${escapeHtml(row.warehouse_location || "-")}</small>`;
                    item.onclick = (e) => {
                        e.preventDefault();
                        selectedExistingPalletId.value = row.id;
                        selectedExistingPalletText.value = row.pallet_number;
                        existingPalletSearchInput.value = `${row.pallet_number} (${row.warehouse_location || "-"})`;
                        existingPalletSearchResults.style.display = "none";
                        selectExistingPallet(row.id);
                    };
                    existingPalletSearchResults.appendChild(item);
                });
            })
            .catch(() => {
                existingPalletSearchResults.innerHTML = '<div class="list-group-item text-danger" role="alert">Gagal memuat pallet. Ketik ulang pencarian untuk mencoba lagi.</div>';
                existingPalletSearchResults.style.display = "block";
            });
    }

    function selectExistingPallet(palletId = null) {
        const targetPalletId = palletId || selectedExistingPalletId?.value;

        if (!targetPalletId) {
            showError("Pilih pallet existing terlebih dahulu.");
            return;
        }

        if (isSelectingExistingPallet) {
            return;
        }

        setLabelDestination();
        isSelectingExistingPallet = true;
        if (existingPalletSearchInput) {
            existingPalletSearchInput.disabled = true;
        }

        const form = new FormData();
        form.append("pallet_id", targetPalletId);
        form.append("_token", config.csrfToken);

        fetch(config.selectExistingPalletUrl, {
            method: "POST",
            headers: {
                "X-CSRF-TOKEN": config.csrfToken,
            },
            body: form,
        })
            .then((response) => response.json())
            .then((data) => {
                if (!data.success) {
                    showError(formatErrorWithPendingBox(
                        data.message || "Gagal memilih pallet existing",
                        data,
                    ));
                    if (data.expected_step === "part") {
                        syncScanStateFromPayload(data, {
                            focus: true,
                            showPendingStatus: true,
                        });
                    }
                    return;
                }

                currentPalletId = data.pallet_id;
                currentPalletSource = "existing";
                currentPalletHasStoredLocation = true;
                currentPalletLocationCode = data.warehouse_location || null;
                selectedExistingPalletId.value = data.pallet_id;
                step2.style.display = "block";
                step3.style.display = "block";
                loadAndDisplayPalletData();

                showInfo(
                    `Pallet existing ${data.pallet_number} dipilih. Lokasi aktif: ${data.warehouse_location || "-"}.`,
                );
            })
            .catch((error) => {
                showError(error.message || "Gagal memilih pallet existing.");
            })
            .finally(() => {
                isSelectingExistingPallet = false;
                if (existingPalletSearchInput) {
                    existingPalletSearchInput.disabled = false;
                }
            });
    }

    scanForm.addEventListener("submit", function (e) {
        e.preventDefault();
        if (!barcodeInput.disabled) {
            const barcode = validateBarcodeInput(barcodeInput.value);
            if (barcode) {
                scanBarcodeHardware(barcode);
                barcodeInput.value = "";
            }
            return;
        }

        if (!partInput.disabled) {
            const partNumber = validatePartInput(partInput.value);
            if (partNumber) {
                scanPartNumber(partNumber);
                partInput.value = "";
            }
        }
    });

    if (barcodeSubmitBtn) {
        barcodeSubmitBtn.addEventListener("click", function () {
            if (barcodeInput.disabled) return;
            const barcode = validateBarcodeInput(barcodeInput.value);
            if (barcode) {
                scanBarcodeHardware(barcode);
                barcodeInput.value = "";
            }
        });
    }

    if (partSubmitBtn) {
        partSubmitBtn.addEventListener("click", function () {
            if (partInput.disabled) return;
            const partNumber = validatePartInput(partInput.value);
            if (partNumber) {
                scanPartNumber(partNumber);
                partInput.value = "";
            }
        });
    }

    barcodeInput.addEventListener("keydown", function (e) {
        if (e.key === "Enter" || e.keyCode === 13) {
            e.stopPropagation();
            e.preventDefault();
            const barcode = validateBarcodeInput(this.value);
            if (barcode) {
                scanBarcodeHardware(barcode);
                this.value = "";
            }
        }
    });

    barcodeInput.addEventListener("input", () => {
        barcodeInput.removeAttribute("aria-invalid");
        document.getElementById("barcode-error").style.display = "none";
    });

    partInput.addEventListener("input", () => {
        partInput.removeAttribute("aria-invalid");
        document.getElementById("part-error").style.display = "none";
    });

    partInput.addEventListener("keydown", function (e) {
        if (e.key === "Enter" || e.keyCode === 13) {
            e.stopPropagation();
            e.preventDefault();
            const partNumber = validatePartInput(this.value);
            if (partNumber) {
                scanPartNumber(partNumber);
                this.value = "";
            }
        }
    });

    document.addEventListener("keydown", function (e) {
        if (e.key === "Enter" || e.keyCode === 13) {
            const active = document.activeElement;
            if (active === barcodeInput && !barcodeInput.disabled) {
                e.preventDefault();
                const barcode = validateBarcodeInput(barcodeInput.value);
                if (barcode) {
                    scanBarcodeHardware(barcode);
                    barcodeInput.value = "";
                }
            }
            if (active === partInput && !partInput.disabled) {
                e.preventDefault();
                const partNumber = validatePartInput(partInput.value);
                if (partNumber) {
                    scanPartNumber(partNumber);
                    partInput.value = "";
                }
            }
        }
    });

    async function clearCurrentSession() {
        if (isClearing || isSaving) return;
        isClearing = true;
        const buttons = [document.getElementById("clear-pallet-btn"), document.getElementById("cancel-btn")];
        buttons.forEach(button => button.disabled = true);
        try {
            await fetch(config.clearSessionUrl, {
                method: "POST", headers: { "X-CSRF-TOKEN": config.csrfToken },
            }).then(readResponse);
            setLabelDestination();
            lastScannedCode = null;
            lastScanTime = 0;
            location.reload();
        } catch (error) {
            showError(error.message || "Gagal membersihkan sesi. Silakan coba lagi.");
        } finally {
            isClearing = false;
            buttons.forEach(button => button.disabled = false);
        }
    }

    document.getElementById("clear-pallet-btn").addEventListener("click", () => {
        if (isSaving || isClearing) return;
        showConfirm({
            title: "Mulai Palet Baru",
            message: "Input yang belum disimpan akan dibersihkan. Stok yang sudah tersimpan tetap ada.",
            confirmText: "Mulai Baru", onConfirm: clearCurrentSession,
        });
    });
    document.getElementById("cancel-btn").addEventListener("click", () => {
        if (isSaving || isClearing) return;
        showConfirm({
            title: "Batalkan Input",
            message: "Input yang belum disimpan akan dibersihkan. Stok yang sudah tersimpan tetap ada.",
            confirmText: "Batalkan", onConfirm: clearCurrentSession,
        });
    });

    if (printPalletBtn) {
        printPalletBtn.addEventListener("click", function () {
            printCurrentPalletInfo();
        });
    }

    document.getElementById("save-btn").addEventListener("click", function () {
        if (isSaving || isClearing) {
            return;
        }

        const deliveryOrderSelect = document.getElementById(
            config.deliveryOrderSelectId || "deliveryOrderSelect",
        );

        if (
            config.requireDeliveryOrder &&
            deliveryOrderSelect &&
            !deliveryOrderSelect.value
        ) {
            showError("Pilih delivery order terlebih dahulu.");
            return;
        }

        if (
            palletModeExisting &&
            palletModeExisting.checked &&
            !currentPalletHasStoredLocation
        ) {
            showError("Pilih pallet existing dari daftar terlebih dahulu.");
            return;
        }

        const selectedId = document.getElementById("selectedLocationId").value;
        const selectedCode = document.getElementById(
            "selectedLocationCode",
        ).value;
        const useExistingLocation =
            currentPalletHasStoredLocation && !selectedId && !selectedCode;

        if ((!selectedId || !selectedCode) && !useExistingLocation) {
            showError(
                "Pilih lokasi dari list yang tersedia. Lokasi tidak boleh diketik manual.",
            );
            return;
        }

        const inputDateField = document.getElementById("inputDateField");
        const inputDate = inputDateField ? inputDateField.value : null;

        if (inputDateField && !inputDateField.checkValidity()) {
            showError("Tanggal input tidak valid atau melebihi hari ini.");
            inputDateField.reportValidity();
            return;
        }
        clearActionError();
        const form = new FormData();
        form.append("pallet_id", currentPalletId);
        if (selectedId && selectedCode) {
            form.append("location_id", selectedId);
            form.append("warehouse_location", selectedCode);
        }
        if (deliveryOrderSelect && deliveryOrderSelect.value) {
            form.append("delivery_order_id", deliveryOrderSelect.value);
        }
        // Tambah input_date jika user mengisinya
        if (inputDate) {
            form.append("input_date", inputDate);
        }
        form.append("_token", config.csrfToken);

        isSaving = true;
        const saveButton = document.getElementById("save-btn");
        const originalSaveButtonHtml = saveButton.innerHTML;
        saveButton.disabled = true;
        saveButton.innerHTML =
            '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Menyimpan...';

        fetch(config.storeUrl, {
            method: "POST",
            headers: {
                "X-CSRF-TOKEN": config.csrfToken,
            },
            body: form,
        })
            .then(readResponse)
            .then((data) => {
                const savedLocation =
                    selectedCode ||
                    currentPalletLocationCode ||
                    "(tanpa lokasi)";
                const assignUrl = config.assignAfterSaveUrl;
                const deliveryOrderId = deliveryOrderSelect?.value || "";

                if (assignUrl && deliveryOrderId && data?.stock_input_id) {
                    return fetch(assignUrl, {
                        method: "POST",
                        headers: {
                            "Content-Type": "application/json",
                            "X-CSRF-TOKEN": config.csrfToken,
                        },
                        body: JSON.stringify({
                            delivery_order_id: Number(deliveryOrderId),
                            stock_input_id: Number(data.stock_input_id),
                        }),
                    })
                        .then((response) => {
                            if (!response.ok) {
                                return response.json().then((err) => {
                                    throw new Error(
                                        err.message ||
                                            "Gagal assign ke delivery",
                                    );
                                });
                            }
                            return response.json();
                        })
                        .then((assignData) => ({
                            savedLocation,
                            assignData,
                            assignError: null,
                        }))
                        .catch((error) => ({
                            savedLocation,
                            assignData: null,
                            assignError:
                                error?.message || "Gagal assign ke delivery",
                        }));
                }

                return {
                    savedLocation,
                    assignData: null,
                    assignError: null,
                };
            })
            .then(({ savedLocation, assignData, assignError }) => {
                let message =
                    "Data pallet berhasil tersimpan di lokasi: " +
                    savedLocation;

                if (assignData) {
                    message +=
                        ". Assigned: " +
                        (assignData.assigned_count ?? 0) +
                        ", Skipped: " +
                        (assignData.skipped_count ?? 0);
                }
                if (assignError) {
                    message += ". Assign gagal: " + assignError;
                }

                sessionStorage.setItem("stockInputPostSaveMessage", message);
                showToast(
                    assignError
                        ? "Stok tersimpan. Assign gagal: " + assignError
                        : "Stok berhasil disimpan di lokasi: " + savedLocation,
                    assignError ? "warning" : "success",
                );
                window.location.href = config.indexUrl;
            })
            .catch((error) => {
                isSaving = false;
                saveButton.disabled = false;
                saveButton.innerHTML = originalSaveButtonHtml;

                const message = String(error?.message || "");
                const isLocationConflict =
                    /lokasi|location|duplicate|23000|1062/i.test(message);

                showError(
                    isLocationConflict
                        ? "Lokasi baru saja digunakan oleh proses lain. Pilih lokasi lain lalu coba lagi."
                        : message ||
                              "Terjadi kesalahan saat menyimpan data. Silakan coba lagi.",
                );

                if (isLocationConflict) {
                    performSearch("");
                }
            });
    });

    const searchInput = document.getElementById("locationSearchInput");
    const searchResults = document.getElementById("locationSearchResults");
    const dropdownBtn = document.getElementById("locationDropdownBtn");
    const selectedLocationId = document.getElementById("selectedLocationId");
    const selectedLocationCode = document.getElementById(
        "selectedLocationCode",
    );
    let searchTimeout;

    function clearSelectedLocation() {
        selectedLocationId.value = "";
        selectedLocationCode.value = "";
        setLabelDestination();
    }

    function performSearch(query) {
        clearSelectedLocation();

        searchResults.style.display = "block";
        searchResults.innerHTML =
            '<div class="list-group-item text-muted">Mencari...</div>';

        fetch(config.locationSearchUrl + "?q=" + encodeURIComponent(query))
            .then(readResponse)
            .then((data) => {
                searchResults.innerHTML = "";
                if (data.length > 0) {
                    data.forEach((loc) => {
                        const item = document.createElement("a");
                        item.href = "#";
                        item.className =
                            "list-group-item list-group-item-action";
                        item.innerHTML = `<div class="d-flex justify-content-between align-items-center">
                                            <strong>${escapeHtml(loc.code)}</strong>
                                            <span class="badge bg-success rounded-pill" style="font-size: 0.7em;">Available</span>
                                          </div>`;
                        item.style.cursor = "pointer";
                        item.dataset.value = loc.code;
                        item.onclick = (e) => {
                            e.preventDefault();
                            if (!palletModeNew?.checked) return;
                            clearTimeout(searchTimeout);
                            searchInput.value = loc.code;
                            selectedLocationId.value = loc.id;
                            selectedLocationCode.value = loc.code;
                            searchResults.style.display = "none";
                            if (labelLink && currentPalletId && !currentPalletHasStoredLocation) {
                                const url = new URL(config.destinationLabelUrl, window.location.href);
                                url.searchParams.set("pallet_id", currentPalletId);
                                url.searchParams.set("location_id", loc.id);
                                setLabelDestination(url.href);
                            }
                        };
                        searchResults.appendChild(item);
                    });
                    searchResults.style.display = "block";
                } else {
                    if (query === "") {
                        searchResults.innerHTML =
                            '<div class="list-group-item text-muted">Tidak ada lokasi tersedia.</div>';
                    } else {
                        searchResults.innerHTML =
                            '<div class="list-group-item text-muted">Lokasi tidak tersedia atau baru saja digunakan. Muat ulang daftar lalu pilih lokasi lain.</div>';
                    }
                    searchResults.style.display = "block";
                }
            })
            .catch((err) => {
                searchResults.innerHTML = '<div class="list-group-item text-danger" role="alert">Gagal memuat lokasi. Tekan tombol pilihan lokasi untuk mencoba lagi.</div>';
                searchResults.style.display = "block";
            });
    }

    if (searchInput) {
        searchInput.addEventListener("input", function (e) {
            clearSelectedLocation();
            clearTimeout(searchTimeout);
            const query = e.target.value.trim();
            searchTimeout = setTimeout(() => {
                performSearch(query);
            }, 300);
        });

        searchInput.addEventListener("focus", function () {
            if (this.value.trim() === "") {
                performSearch("");
            } else {
                searchResults.style.display = "block";
            }
        });

        if (dropdownBtn) {
            dropdownBtn.addEventListener("click", function () {
                searchInput.focus();
                performSearch(searchInput.value.trim());
            });
        }

        document.addEventListener("click", function (e) {
            if (
                !searchInput.contains(e.target) &&
                !searchResults.contains(e.target) &&
                (!dropdownBtn || !dropdownBtn.contains(e.target))
            ) {
                searchResults.style.display = "none";
            }
        });
    }

    if (palletModeNew) {
        palletModeNew.addEventListener("change", function () {
            if (this.checked) {
                setLabelDestination();
                selectedExistingPalletId.value = "";
                currentPalletSource = "new";
                setPalletModeUI("new");
            }
        });
    }

    if (palletModeExisting) {
        palletModeExisting.addEventListener("change", function () {
            if (this.checked) {
                setLabelDestination();
                clearTimeout(searchTimeout);
                currentPalletSource = "existing";
                setPalletModeUI("existing");
            }
        });
    }

    if (existingPalletSearchInput) {
        existingPalletSearchInput.addEventListener("input", function (e) {
            clearTimeout(existingPalletSearchTimeout);
            const query = e.target.value.trim();
            selectedExistingPalletId.value = "";
            selectedExistingPalletText.value = "";
            setLabelDestination();

            existingPalletSearchTimeout = setTimeout(() => {
                searchExistingPallet(query);
            }, 300);
        });

        existingPalletSearchInput.addEventListener("focus", function () {
            searchExistingPallet(this.value.trim());
        });

        document.addEventListener("click", function (e) {
            if (
                existingPalletSearchResults &&
                !existingPalletSearchInput.contains(e.target) &&
                !existingPalletSearchResults.contains(e.target)
            ) {
                existingPalletSearchResults.style.display = "none";
            }
        });
    }

    document.addEventListener("DOMContentLoaded", function () {
        fetch(config.getPalletDataUrl, {
            headers: {
                "X-CSRF-TOKEN": config.csrfToken,
                "X-Requested-With": "XMLHttpRequest",
            },
        })
            .then((response) => response.json())
            .then((data) => {
                const active = document.activeElement;
                const canRestoreFocus =
                    !active ||
                    active === document.body ||
                    active === barcodeInput ||
                    active === partInput;

                if (scanStarted) return;

                syncScanStateFromPayload(data, {
                    focus: canRestoreFocus,
                    showPendingStatus: true,
                });

                if (data.success) {
                    currentPalletId = data.pallet.id;
                    currentPalletHasStoredLocation =
                        !!data.pallet.has_stock_location;
                    currentPalletLocationCode =
                        data.pallet.warehouse_location || null;
                    currentPalletSource = data.pallet.source || "new";
                    step2.style.display = "block";
                    step3.style.display = "block";
                    if (
                        palletModeExisting &&
                        palletModeNew &&
                        currentPalletSource === "existing"
                    ) {
                        palletModeExisting.checked = true;
                        palletModeNew.checked = false;
                        selectedExistingPalletId.value = data.pallet.id;
                        setPalletModeUI("existing");
                    }
                    renderPalletPreview(data.pallet);
                    showInfo("Palet aktif ditemukan.");
                }
            })
            .catch(() => {
                // No active pallet, ready for new scan
            });
    });
})();
