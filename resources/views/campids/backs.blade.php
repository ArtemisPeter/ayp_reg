<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    @include('partials.favicon')
    <title>Camp ID backs: {{ $circuit->name }}{{ $church ? ' · '.$church->name : '' }}</title>
    @include('campids.styles')
</head>
<body>
<div class="toolbar">
    <span>{{ $circuit->name }}{{ $church ? ' · '.$church->name : '' }}: backs (QR side). Print double-sided, flipping on the long edge.</span>
</div>
@foreach ($sheets as $sheet)
    <div class="sheet">
        @foreach ($sheet as $card)
            <div class="card card-back">
                @if ($card !== null)
                    <img class="art" src="{{ asset('images/camp-id/back.jpg') }}" alt="">
                    <div class="qr">{!! $card['qr'] !!}<div class="qr-name"><span>{{ $card['first_name'] }}</span></div></div>
                @endif
            </div>
        @endforeach
    </div>
@endforeach
</body>
</html>
