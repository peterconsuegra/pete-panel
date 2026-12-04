@extends('layout')

@section('content')
<div class="container-fluid" id="twoFactorPanel">

    @if(session('two_factor_success'))
        <div class="alert alert-success mt-2">{{ session('two_factor_success') }}</div>
    @endif
    @if(session('two_factor_error'))
        <div class="alert alert-danger mt-2">{{ session('two_factor_error') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger mt-2">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    <div class="panel mb-4" style="max-width: 760px">
        <div class="panel-heading d-flex justify-content-between align-items-center">
            <h3 class="mb-0 fs-5"><i class="bi bi-shield-lock me-2"></i> Two-factor authentication</h3>
            <span class="badge {{ $user->hasTwoFactor() ? 'text-bg-success' : 'text-bg-secondary' }}">
                {{ $user->hasTwoFactor() ? 'On' : 'Off' }}
            </span>
        </div>

        <div class="p-3">
            <p class="text-muted">
                With two-factor authentication on, signing in to Pete Panel needs your password <strong>and</strong> a 6-digit code
                from an authenticator app on your phone (Google Authenticator, Microsoft Authenticator, 1Password, Authy…).
                A stolen password alone is no longer enough.
            </p>

            @if($recoveryCodes)
                {{-- Shown once, right after turning on or regenerating --}}
                <div class="alert alert-warning">
                    <strong>Recovery codes.</strong> Keep them somewhere safe (a password manager). Each one signs you in once
                    if you lose the phone. They will not be shown again.
                    <pre class="bg-white border rounded p-3 mt-2 mb-0 fs-6" id="recoveryCodes">@foreach($recoveryCodes as $code){{ $code }}
@endforeach</pre>
                </div>
            @endif

            @if($user->hasTwoFactor())
                <p class="mb-1">On since {{ $user->two_factor_confirmed_at->format('Y-m-d H:i') }}. Recovery codes left: <strong>{{ $remaining }}</strong>.</p>
                <p class="text-muted small">Lost the phone and the recovery codes? An admin with SSH access runs
                    <code>php artisan user:two-factor-disable {{ $user->email }}</code> in the Pete Panel folder.</p>

                <div class="row g-3 mt-1">
                    <div class="col-md-6">
                        <form method="POST" action="{{ route('two-factor.recovery') }}" class="border rounded p-3 h-100">
                            @csrf
                            <h4 class="fs-6">New recovery codes</h4>
                            <input type="password" name="current_password" class="form-control mb-2" placeholder="Your password" autocomplete="current-password" required>
                            <button class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-repeat me-1"></i> Make new codes</button>
                        </form>
                    </div>
                    <div class="col-md-6">
                        <form method="POST" action="{{ route('two-factor.disable') }}" class="border rounded p-3 h-100">
                            @csrf
                            <h4 class="fs-6">Turn off</h4>
                            <input type="password" name="current_password" class="form-control mb-2" placeholder="Your password" autocomplete="current-password" required>
                            <input type="text" name="code" class="form-control mb-2" placeholder="Code from the app" inputmode="numeric" autocomplete="one-time-code" required>
                            <button class="btn btn-outline-danger btn-sm"><i class="bi bi-shield-x me-1"></i> Turn off two-factor</button>
                        </form>
                    </div>
                </div>

            @elseif($setupSecret)
                <ol class="mb-3">
                    <li class="mb-2">In the authenticator app, add an account and choose <strong>Enter a setup key</strong> (or tap the link below on the phone).</li>
                    <li class="mb-2">
                        Account: <code>{{ $user->email }}</code> · Key (time based):
                        <div class="fs-5 font-monospace border rounded bg-light px-3 py-2 my-1 d-inline-block" id="setupKey">{{ $setupSecret }}</div>
                        <div class="small"><a href="{{ $setupUri }}">Open in the authenticator app</a> (on the phone)</div>
                    </li>
                    <li>Type the 6-digit code the app shows:</li>
                </ol>
                <div class="d-flex gap-2 align-items-start">
                    <form method="POST" action="{{ route('two-factor.confirm') }}" class="d-flex gap-2" autocomplete="off">
                        @csrf
                        <input type="text" name="code" class="form-control" style="max-width:160px;letter-spacing:.2em" inputmode="numeric" autocomplete="one-time-code" placeholder="123456" required autofocus>
                        <button class="btn btn-pete"><i class="bi bi-check2-circle me-1"></i> Turn on</button>
                    </form>
                    <form method="POST" action="{{ route('two-factor.cancel') }}">
                        @csrf
                        <button class="btn btn-link">Cancel</button>
                    </form>
                </div>

            @else
                <form method="POST" action="{{ route('two-factor.start') }}" class="d-flex gap-2" style="max-width:520px">
                    @csrf
                    <input type="password" name="current_password" class="form-control" placeholder="Your password" autocomplete="current-password" required>
                    <button class="btn btn-pete text-nowrap"><i class="bi bi-shield-plus me-1"></i> Set up</button>
                </form>
            @endif
        </div>
    </div>
</div>
@endsection
