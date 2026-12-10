<!DOCTYPE html>
<html lang="id">
<head>
    @include('partials.head')
    <title>@yield('title', 'Njajan — UMKM')</title>
    @yield('styles')
</head>
<body class="min-h-screen">
    @include('partials.navbar', ['links' => [
        ['Beranda', 'home', 'home'], ['Menu', 'order', 'order'], ['Pesanan Saya', 'pesanan', 'pesanan'], ['Riwayat', 'history', 'history'],
    ]])
    <main class="container mx-auto px-4 py-8 md:py-10" @yield('live') data-login-url="{{ route('login') }}">@yield('content')</main>
    @include('partials.toaster', ['withOrders' => true])
    @hasSection('live') @vite('resources/js/order-live.js') @endif
    @yield('scripts')
</body>
</html>
