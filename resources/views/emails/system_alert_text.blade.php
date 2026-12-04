Pete Panel{!! $server !== '' ? ' · ' . $server : '' !!}
{!! count($alerts) > 1 ? count($alerts) . ' critical alerts' : 'Critical alert' !!}

@foreach($alerts as $alert)
[{!! $alert->label() !!}] {!! $alert->title !!}
{!! $alert->body !!}
({!! optional($alert->created_at)->toDateTimeString() !!} UTC)

@endforeach
See and clear these alerts in Pete Panel → Notifications{!! $panelUrl !== '' ? ': ' . $panelUrl . '/admin/notifications' : '.' !!}
