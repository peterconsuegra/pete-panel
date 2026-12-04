@extends('layout')

@section('content')
<div class="container-fluid" id="notificationsPanel">

    @if(session('notify_success'))
        <div class="alert alert-success mt-2">{{ session('notify_success') }}</div>
    @endif
    @if(session('notify_error'))
        <div class="alert alert-danger mt-2">{{ session('notify_error') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger mt-2">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    {{-- Settings ------------------------------------------------------------- --}}
    <div class="panel mb-4">
        <div class="panel-heading d-flex justify-content-between align-items-center">
            <h3 class="mb-0 fs-5"><i class="bi bi-envelope-exclamation me-2"></i> Email notifications</h3>
            <span class="badge {{ $settings['enabled'] && $configured ? 'text-bg-success' : 'text-bg-secondary' }}">
                {{ $settings['enabled'] && $configured ? 'On' : 'Off' }}
            </span>
        </div>

        <form method="POST" action="{{ route('admin.notifications.update') }}" class="p-3" autocomplete="off">
            @csrf
            <p class="text-muted">
                Pete emails critical problems to the administrator through an SMTP server. SendGrid is set up by default:
                create an API key with <strong>Mail Send</strong> permission in SendGrid (Settings → API Keys) and use as sender
                an address or domain verified in SendGrid (Settings → Sender Authentication), or SendGrid rejects the email.
            </p>

            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" id="enabled" name="enabled" value="1" @checked(old('enabled', $settings['enabled']))>
                <label class="form-check-label fw-semibold" for="enabled">Email critical alerts</label>
            </div>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="to">Send alerts to</label>
                    <input type="text" class="form-control" id="to" name="to" value="{{ old('to', $settings['to']) }}" placeholder="admin@example.com" required>
                    <div class="form-text">One or more emails, separated by commas.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="server_label">Server name in the emails</label>
                    <input type="text" class="form-control" id="server_label" name="server_label" value="{{ old('server_label', $settings['server_label']) }}" placeholder="e.g. Clients server 2">
                    <div class="form-text">Empty: the panel's address.</div>
                </div>

                <div class="col-md-6">
                    <label class="form-label" for="from_address">Sender email (verified in SendGrid)</label>
                    <input type="email" class="form-control" id="from_address" name="from_address" value="{{ old('from_address', $settings['from_address']) }}" placeholder="alerts@yourdomain.com" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="from_name">Sender name</label>
                    <input type="text" class="form-control" id="from_name" name="from_name" value="{{ old('from_name', $settings['from_name']) }}">
                </div>

                <div class="col-md-6">
                    <label class="form-label" for="smtp_password">SendGrid API key</label>
                    <input type="password" class="form-control" id="smtp_password" name="smtp_password" value="" autocomplete="new-password"
                           placeholder="{{ $masked !== '' ? 'Saved (' . $masked . '): leave empty to keep it' : 'SG.xxxxxxxx' }}">
                    <div class="form-text">Stored encrypted. It is never shown again.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="panel_url">Panel URL (for links in the emails)</label>
                    <input type="url" class="form-control" id="panel_url" name="panel_url" value="{{ old('panel_url', $settings['panel_url']) }}">
                </div>
            </div>

            <details class="mt-3" @if($settings['smtp_host'] !== 'smtp.sendgrid.net' || (int) $settings['smtp_port'] !== 587) open @endif>
                <summary class="text-muted small">SMTP server (SendGrid by default)</summary>
                <div class="row g-3 mt-1">
                    <div class="col-md-5">
                        <label class="form-label" for="smtp_host">Host</label>
                        <input type="text" class="form-control" id="smtp_host" name="smtp_host" value="{{ old('smtp_host', $settings['smtp_host']) }}" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="smtp_port">Port</label>
                        <select class="form-select" id="smtp_port" name="smtp_port">
                            @foreach([587, 2525, 465, 25] as $port)
                                <option value="{{ $port }}" @selected((int) old('smtp_port', $settings['smtp_port']) === $port)>{{ $port }}{{ $port === 465 ? ' (SSL)' : ($port === 25 ? '' : ' (STARTTLS)') }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="smtp_username">Username</label>
                        <input type="text" class="form-control" id="smtp_username" name="smtp_username" value="{{ old('smtp_username', $settings['smtp_username']) }}" required>
                        <div class="form-text">SendGrid: <code>apikey</code></div>
                    </div>
                </div>
            </details>

            <hr>

            <div class="fw-semibold mb-2">Which alerts</div>
            @php $types = old('types', array_map(fn ($on) => $on ? '1' : null, $settings['types'])); @endphp
            <div class="row g-2">
                <div class="col-md-6">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="type_ssl" name="types[ssl]" value="1" @checked(!empty($types['ssl']))>
                        <label class="form-check-label" for="type_ssl">An SSL certificate could not be renewed automatically</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="type_files" name="types[files]" value="1" @checked(!empty($types['files']))>
                        <label class="form-check-label" for="type_files">Suspicious files in a WordPress site (daily scan)</label>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="type_attacks" name="types[attacks]" value="1" @checked(!empty($types['attacks']))>
                        <label class="form-check-label" for="type_attacks">Attacks: an IP blocked by the firewall (ModSecurity) many times in an hour</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="type_logins" name="types[logins]" value="1" @checked(!empty($types['logins']))>
                        <label class="form-check-label" for="type_logins">Too many failed logins to Pete Panel</label>
                    </div>
                </div>
            </div>

            <div class="row g-3 mt-1">
                <div class="col-md-4">
                    <label class="form-label" for="attack_threshold">Attack alert: blocked requests per IP in an hour</label>
                    <input type="number" class="form-control" id="attack_threshold" name="attack_threshold" min="5" max="10000" value="{{ old('attack_threshold', $settings['attack_threshold']) }}">
                    <div class="form-text">Bots probe every server all day: a low number means many emails.</div>
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" name="action" value="save" class="btn btn-primary">Save</button>
                <button type="submit" name="action" value="test" class="btn btn-outline-primary">Save and send a test email</button>
            </div>
        </form>
    </div>

    {{-- Alerts --------------------------------------------------------------- --}}
    <div class="panel">
        <div class="panel-heading d-flex justify-content-between align-items-center">
            <h3 class="mb-0 fs-5"><i class="bi bi-bell me-2"></i> Alerts
                @if($openCount > 0)<span class="badge text-bg-danger ms-2">{{ $openCount }} open</span>@endif
            </h3>
            @if($openCount > 0)
                <form method="POST" action="{{ route('admin.notifications.resolve_all') }}">
                    @csrf
                    <button class="btn btn-sm btn-outline-secondary" type="submit">Clear all</button>
                </form>
            @endif
        </div>

        <div class="p-3">
            @if($alerts->isEmpty())
                <p class="text-muted mb-0">No alerts yet.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr><th>When (UTC)</th><th>Alert</th><th>Email</th><th></th></tr>
                        </thead>
                        <tbody>
                        @foreach($alerts as $alert)
                            <tr class="{{ $alert->resolved_at ? 'text-muted' : '' }}">
                                <td class="text-nowrap small">{{ $alert->created_at }}</td>
                                <td>
                                    <div class="small text-uppercase {{ $alert->resolved_at ? '' : 'text-danger' }} fw-semibold">{{ $alert->label() }}</div>
                                    <div class="fw-semibold">{{ $alert->title }}</div>
                                    <details><summary class="small">Details</summary><div class="small" style="white-space: pre-line">{{ $alert->body }}</div></details>
                                </td>
                                <td class="small">
                                    @if($alert->emailed_at)
                                        Sent
                                    @elseif($alert->email_error)
                                        <span class="text-danger" title="{{ $alert->email_error }}">Failed</span>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="text-end">
                                    @if($alert->resolved_at)
                                        <span class="small">Cleared</span>
                                    @else
                                        <form method="POST" action="{{ route('admin.notifications.resolve', $alert) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-outline-secondary" type="submit">Clear</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="small text-muted">
                    Clearing a suspicious file means you checked it: the same file is not reported again unless it changes.
                    An SSL alert also clears itself once the certificate renews.
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
