{{-- Icons, browser colour and link preview image - the same on every page. Assets are in public/brand. --}}
<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
<link rel="icon" href="{{ asset('brand/favicon.svg') }}" type="image/svg+xml">
<link rel="icon" href="{{ asset('brand/favicon-32.png') }}" type="image/png" sizes="32x32">
<link rel="icon" href="{{ asset('brand/favicon-16.png') }}" type="image/png" sizes="16x16">
<link rel="apple-touch-icon" href="{{ asset('brand/apple-touch-icon.png') }}">
<meta name="theme-color" content="#060A13">
<meta property="og:image" content="{{ asset('brand/social-preview.png') }}">
<meta property="og:image:width" content="1280">
<meta property="og:image:height" content="640">
