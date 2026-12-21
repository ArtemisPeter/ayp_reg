<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    @include('partials.favicon')
    <title>QR stickers</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Public+Sans:wght@400;600;800&display=block" rel="stylesheet">
    <style>
        @page { size: A4 portrait; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: 'Public Sans', Arial, sans-serif; background: #eee; }

        /* 5 x 7 stickers of 38 x 39 mm, centred on A4. The white space around the 25 mm QR is needed for scanning. */
        .sheet { width: 210mm; height: 297mm; padding: 12mm 10mm; display: grid; grid-template-columns: repeat(5, 38mm); grid-template-rows: repeat(7, 39mm); background: #fff; margin: 0 auto 8mm; overflow: hidden; break-after: page; }
        .sheet:last-of-type { break-after: auto; }
        .sticker { position: relative; }
        .sticker::after { content: ''; position: absolute; inset: 0; border: 0 dashed #999; border-width: 0 .2mm .2mm 0; pointer-events: none; }
        .sticker:nth-child(-n+5)::after { border-top-width: .2mm; }
        .sticker:nth-child(5n+1)::after { border-left-width: .2mm; }
        .sticker .qr { position: absolute; left: 6.5mm; top: 3.5mm; width: 25mm; height: 25mm; }
        .sticker .qr svg { display: block; width: 100%; height: 100%; }
        .sticker .text { position: absolute; left: 1.5mm; right: 1.5mm; top: 30mm; height: 8.2mm; overflow: hidden; text-align: center; font-size: 2.7mm; line-height: 1.1; color: #000; }
        .sticker .name { font-weight: 800; }
        .sticker .church { font-size: .8em; margin-top: .2em; }
        .sticker .text.smallest { overflow-wrap: anywhere; }

        .toolbar { position: sticky; top: 0; padding: 3mm 6mm; background: #333; color: #fff; display: flex; flex-wrap: wrap; gap: 3mm 6mm; align-items: center; z-index: 5; }
        .toolbar form { margin: 0; }
        .toolbar a, .toolbar button { color: #fff; background: #566a7f; border: 0; padding: 2mm 4mm; border-radius: 1mm; text-decoration: none; cursor: pointer; font: inherit; }
        .toolbar button:disabled { opacity: .5; cursor: not-allowed; }
        .not-ready { display: none; }
        @media print {
            body { background: #fff; }
            .sheet { margin: 0; }
            .toolbar { display: none; }
            body.loading .sheet { display: none; }
            body.loading .not-ready { display: block; padding: 20mm; }
        }
    </style>
</head>
<body @class(['loading' => $attendees->isNotEmpty()])>
<div class="toolbar">
    @if ($attendees->isEmpty())
        <span>No QR stickers to print for these choices.</span>
        <a href="/camp-ids">Back to Camp IDs</a>
    @else
        <span>{{ number_format($attendees->count()) }} QR {{ Str::plural('sticker', $attendees->count()) }}. Print on A4 at actual size (100%).</span>
        <span id="sticker_status" role="status">Loading QR codes&hellip;</span>
        <button type="button" id="sticker_retry" hidden>Try again</button>
        <button type="button" id="sticker_print" disabled>Print</button>
        <a href="/camp-ids">Back to Camp IDs</a>
        <form method="POST" action="/qr-stickers/printed" onsubmit="return confirm('Only confirm if every page printed correctly. Mark these {{ $attendees->count() }} QR sticker(s) as printed?')">
            @csrf
            <input type="hidden" name="stickers" value="{{ $stickers }}">
            <button type="submit" id="sticker_mark" disabled>Mark as printed</button>
        </form>
    @endif
</div>
<p class="not-ready">The QR codes are still loading. Close this and print again once the page says it is ready.</p>
@foreach ($attendees->chunk(35) as $sheet)
    <div class="sheet">
        @foreach ($sheet as $attendee)
            <div class="sticker">
                <div class="qr" data-id="{{ $attendee->id }}"></div>
                <div class="text"><div class="name">{{ $attendee->first_name }} {{ $attendee->last_name }}</div><div class="church">{{ $attendee->localChurch->name }}</div></div>
            </div>
        @endforeach
    </div>
@endforeach
@if ($attendees->isNotEmpty())
    <script>
        (() => {
            const BATCH = 50;
            const status = document.getElementById('sticker_status');
            const retry = document.getElementById('sticker_retry');
            const print = document.getElementById('sticker_print');
            const total = document.querySelectorAll('.qr').length;

            const loadCodes = async () => {
                const waiting = [...document.querySelectorAll('.qr:empty')];
                retry.hidden = true;

                try {
                    for (let start = 0; start < waiting.length; start += BATCH) {
                        const batch = waiting.slice(start, start + BATCH);
                        const response = await fetch('/qr-stickers/codes?ids=' + batch.map((qr) => qr.dataset.id).join(','), { cache: 'no-store', headers: { Accept: 'application/json' } });

                        if (! response.ok || response.redirected) {
                            throw new Error('HTTP ' + response.status);
                        }

                        const { codes } = await response.json();
                        for (const qr of batch) {
                            if (! codes[qr.dataset.id]) {
                                status.textContent = 'Someone on this page is no longer registered. Reload the page.';
                                return;
                            }
                            qr.innerHTML = codes[qr.dataset.id];
                        }
                        status.textContent = `Loading QR codes: ${total - document.querySelectorAll('.qr:empty').length} of ${total}`;
                    }
                } catch (error) {
                    status.textContent = 'Some QR codes did not load. Check the connection, or sign in again.';
                    retry.hidden = false;
                    return;
                }

                await fontsReady;
                document.body.classList.remove('loading');
                print.disabled = false;
                document.getElementById('sticker_mark').disabled = false;
                status.textContent = 'Ready to print.';
            };

            /* Shrinks the text of a sticker until the name takes at most two lines and everything fits. */
            const fitText = () => {
                let tight = [...document.querySelectorAll('.sticker .text')];
                const fits = (text) => {
                    const lineHeight = parseFloat(getComputedStyle(text).lineHeight);
                    return text.scrollHeight <= text.clientHeight && text.scrollWidth <= text.clientWidth && text.firstElementChild.offsetHeight <= lineHeight * 2.5;
                };

                for (let size = 2.7; tight.length > 0; size -= .1) {
                    tight = tight.filter((text) => ! fits(text));
                    if (size <= 1.5) {
                        tight.forEach((text) => text.classList.add('smallest'));
                        break;
                    }
                    tight.forEach((text) => text.style.fontSize = (size - .1).toFixed(1) + 'mm');
                }
            };

            const fontsReady = document.fonts.ready.then(fitText);
            retry.addEventListener('click', loadCodes);
            print.addEventListener('click', () => window.print());
            loadCodes();
        })();
    </script>
@endif
</body>
</html>
