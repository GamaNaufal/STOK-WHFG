<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Keterangan Pallet {{ $pallet->pallet_number }}</title>
    <link rel="stylesheet" href="{{ asset('css/pages/local-pallet-detail-print.css') }}?v={{ filemtime(public_path('css/pages/local-pallet-detail-print.css')) }}">
    <link rel="stylesheet" media="print" href="{{ asset('css/browser-print.css') }}">
</head>
<body>
    <nav class="print-toolbar" aria-label="Aksi cetak">
        <button type="button" id="print-pallet">Cetak / simpan PDF</button>
    </nav>
    <main>
        @foreach($pages as $page)
            <div class="pallet-detail-page">
                <article class="pallet-detail-content">
                    <header>
                        <div class="pallet-heading">
                            @include('shared.partials.print-letterhead', ['isPdf' => false])
                            <h1>Keterangan Pallet</h1>
                        </div>
                        <div class="pallet-meta">
                            <div>No Pallet <strong>{{ $pallet->pallet_number }}</strong></div>
                            <div>Lokasi <strong>{{ $location }}</strong></div>
                            <div>Total <strong>{{ number_format($totalBoxes, 0, ',', '.') }} box · {{ number_format($totalPcs, 0, ',', '.') }} PCS</strong></div>
                        </div>
                    </header>
                    <table @class([
                        'pallet-input-table' => $fromInput,
                        'pallet-input-table-fill' => $fromInput && $loop->count === 1 && $page->isNotEmpty(),
                    ])>
                        <colgroup>
                            <col class="col-index">
                            <col class="col-box-id">
                            <col class="col-part">
                            <col class="col-box-count">
                            <col class="col-pcs">
                            @unless($fromInput)
                                <col class="col-status">
                                <col class="col-origin">
                            @endunless
                            <col class="col-date">
                        </colgroup>
                        <thead>
                            <tr>
                                <th scope="col">No.</th>
                                <th scope="col">ID Box</th>
                                <th scope="col">No Part</th>
                                <th scope="col">Box</th>
                                <th scope="col">PCS</th>
                                @unless($fromInput)
                                    <th scope="col">Status</th>
                                    <th scope="col">Asal Pallet</th>
                                @endunless
                                <th scope="col">Tanggal Masuk</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($page as $index => $item)
                                <tr>
                                    <td>{{ $index + 1 }}</td>
                                    <td>{{ $item['box_number'] }}</td>
                                    <td>{{ $item['part_number'] }}</td>
                                    <td>{{ $item['box_quantity'] }}</td>
                                    <td>{{ $item['pcs_quantity'] }}</td>
                                    @unless($fromInput)
                                        <td>{{ ($item['is_expired'] ?? false) ? 'Expired' : ($item['is_not_full'] ? 'Not Full' : 'OK') }}</td>
                                        <td>{{ $item['origin_pallet'] ?? '–' }}</td>
                                    @endunless
                                    <td>{{ $item['created_at'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="{{ $fromInput ? 6 : 8 }}">Tidak ada item di pallet ini.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                    <footer>
                        <span>Dicetak {{ $printedAt->format('d/m/Y H:i') }}</span>
                        @if($hasExpired)<span>Box Expired tidak dapat masuk FIFO.</span>@endif
                        <span>Halaman {{ $loop->iteration }} / {{ $pages->count() }}</span>
                    </footer>
                </article>
            </div>
        @endforeach
    </main>
    <script>
        function fitTableText(content, table, available, maxScale) {
            table.style.setProperty('--table-scale', maxScale);
            if (content.getBoundingClientRect().height <= available) return;

            // Fit wrapped values before distributing any extra space between rows.
            let lower = 0;
            let upper = maxScale;
            for (let step = 0; step < 7; step++) {
                const scale = (lower + upper) / 2;
                table.style.setProperty('--table-scale', scale);
                if (content.getBoundingClientRect().height <= available) lower = scale;
                else upper = scale;
            }
            table.style.setProperty('--table-scale', lower);
        }

        function fitPalletPages() {
            for (const page of document.querySelectorAll('.pallet-detail-page')) {
                const content = page.querySelector('.pallet-detail-content');
                const table = content.querySelector('table');
                const fillPage = table.classList.contains('pallet-input-table-fill');
                table.style.height = '';

                const style = getComputedStyle(page);
                const available = page.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom) - 4;
                fitTableText(content, table, available, fillPage ? 1.85 : 1);
                if (!fillPage) continue;

                const fixedHeight = content.getBoundingClientRect().height - table.getBoundingClientRect().height;
                // Cap spare space per row when only a few boxes are printed.
                const maxHeight = table.tHead.offsetHeight + table.tBodies[0].rows.length * 48;
                table.style.height = `${Math.floor(Math.min(available - fixedHeight, maxHeight))}px`;
            }
        }

        const printPallet = () => window.print();
        document.getElementById('print-pallet').addEventListener('click', printPallet);
        window.addEventListener('beforeprint', fitPalletPages);
        window.addEventListener('afterprint', fitPalletPages);
        window.addEventListener('load', fitPalletPages, { once: true });
        window.addEventListener('load', printPallet, { once: true });
    </script>
</body>
</html>
