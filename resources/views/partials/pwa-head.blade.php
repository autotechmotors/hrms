<meta name="theme-color" content="#E10613">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="{{ \App\Support\Brand::name() }}">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="manifest" href="{{ route('brand.manifest') }}">
<link rel="icon" href="{{ \App\Support\Brand::iconUrl() }}" sizes="192x192">
<link rel="apple-touch-icon" href="{{ \App\Support\Brand::hasLogo() ? \App\Support\Brand::iconUrl() : asset('icons/apple-touch-icon.png') }}" sizes="180x180">
