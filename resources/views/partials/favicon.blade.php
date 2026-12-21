{{-- The version makes browsers fetch a changed icon at once; the live site caches it for a week. --}}
<link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v={{ substr((string) md5_file(public_path('favicon.ico')), 0, 10) }}">
