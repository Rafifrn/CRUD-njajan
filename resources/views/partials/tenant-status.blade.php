{{-- Closed badge for a tenant ($tenant, optional $short). Renders nothing while open. --}}
@unless ($tenant->isOpenNow())
    <span class="badge bg-red-100 text-red-800 whitespace-nowrap" data-tenant-closed>{{ ($short ?? false) ? 'Tutup' : ($tenant->is_temporarily_closed ? 'Tutup sementara' : 'Tutup · '.$tenant->nextOpeningLabel()) }}</span>
@endunless
