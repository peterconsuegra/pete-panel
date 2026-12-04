{{--
    Open critical alerts (App\Models\SystemAlert), for admins on every page but Notifications.
    SSL alerts stay until the certificate renews or the admin clears them; the others show for 7 days.
--}}
@php
    use App\Models\SystemAlert;
    try {
        $openAlerts = SystemAlert::query()->open()
            ->where(function ($q) {
                $q->whereIn('type', [SystemAlert::TYPE_SSL_RENEWAL, SystemAlert::TYPE_SSL_BLOCKED])
                  ->orWhere('created_at', '>=', now()->subDays(7));
            })
            ->latest('id')->limit(50)->get();
    } catch (\Throwable $e) {
        $openAlerts = collect(); // table not migrated yet
    }
@endphp

@if($openAlerts->isNotEmpty())
<div class="alert alert-danger mb-3" role="alert" id="system-alerts">
    <div class="fw-semibold mb-1">
        <i class="bi bi-exclamation-octagon me-1"></i>
        {{ $openAlerts->count() === 1 ? '1 critical alert needs your attention' : $openAlerts->count() . ' critical alerts need your attention' }}
    </div>
    <ul class="small mb-2 ps-3">
        @foreach($openAlerts->take(3) as $alert)
            <li>{{ $alert->title }} <span class="text-muted">({{ $alert->created_at }} UTC)</span></li>
        @endforeach
        @if($openAlerts->count() > 3)
            <li>… and {{ $openAlerts->count() - 3 }} more</li>
        @endif
    </ul>
    <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.notifications') }}">See alerts</a>
</div>
@endif
