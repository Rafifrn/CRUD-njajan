@extends('admin.layouts.nav')

@section('title', 'Dashboard')

@section('content_header')
    <h1>Dashboard</h1>
@stop

@section('content')
    <div class="container">
    <h2>Detail Pesanan #{{ $order->id }}</h2>

    <p><strong>Nama Pemesan:</strong> {{ $order->customer_label }}</p>
    <p><strong>Status:</strong> {{ ucfirst($order->status) }}</p>
    <p><strong>Tanggal Pemesanan:</strong> {{ $order->order_date->format('d M Y H:i') }}</p>

    <h4>Daftar Item:</h4>
    <ul>
        @foreach ($order->orderItems as $item)
            <li>{{ $item->name }}@if ($item->options_label) ({{ $item->options_label }})@endif - {{ $item->qty }} x Rp{{ number_format($item->price, 0, ',', '.') }} = Rp{{ number_format($item->subtotal, 0, ',', '.') }}</li>
        @endforeach
    </ul>

    <p><strong>Total:</strong> Rp{{ number_format($order->total, 0, ',', '.') }}</p>
    @if (in_array($order->status, ['pending', 'diproses', 'selesai'], true))
    @php $next = $order->status === 'selesai' ? ['diambil', 'Tandai Sudah Diambil'] : ['selesai', 'Tandai Siap Diambil']; @endphp
    <form action="{{ route('admin.orders.updateStatus', $order->id) }}" method="POST" onsubmit="return confirm('{{ $next[1] }}?')">
        @csrf
        @method('PATCH')
        <input type="hidden" name="status" value="{{ $next[0] }}">
        <button type="submit" class="btn btn-success mt-3">{{ $next[1] }}</button>
    </form>
@elseif ($order->status === 'diambil')
    <div class="alert alert-success mt-3">
        Pesanan ini sudah <strong>Selesai</strong>.
    </div>
@endif
</div>
@stop

@section('css')
    {{-- Add here extra stylesheets --}}
    {{-- <link rel="stylesheet" href="/css/admin_custom.css"> --}}
     <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.6/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-4Q6Gf2aSP4eDXB8Miphtr37CMZZQ5oXLH2yaXMJ2w8e2ZtHTl7GptT4jmndRuHDT" crossorigin="anonymous">
@stop

@section('js')
    <script> console.log("Hi, I'm using the Laravel-AdminLTE package!"); </script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.6/dist/js/bootstrap.bundle.min.js" integrity="sha384-j1CDi7MgGQ12Z7Qab0qlWQ/Qqz24Gc6BM0thvEMVjHnfYGF0rmFCozFSxQBxwHKO" crossorigin="anonymous"></script>
@stop