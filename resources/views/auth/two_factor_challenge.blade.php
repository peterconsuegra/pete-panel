<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Two-factor code • WordPress Pete</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="{{ csrf_token() }}">

  {{-- Favicons (reuse your existing paths) --}}
  <link rel="icon" type="image/png" href="/favicon/favicon.ico">
  <link rel="manifest" href="/favicon/manifest.json">

  {{-- Fonts & Icons --}}
  <link href="https://fonts.googleapis.com/css?family=Montserrat:400,600&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">

  {{-- Bootstrap 5 --}}
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-LN+7fdVzj6u52u30Kp6M/trliBMCMKTyK833zpbD+pXdCLuTusPj697FH4R/5mcr" crossorigin="anonymous">

  <style>
    :root { --pete-blue:#0D274D; --pete-green:#003B24; }
    body { font-family: 'Montserrat', system-ui,-apple-system, Segoe UI, Roboto, "Helvetica Neue", Arial, "Noto Sans", "Liberation Sans", sans-serif; background:#f8f9fa; }

    /* Brand button */
    .btn-pete{
      background-image: linear-gradient(135deg, var(--pete-blue) 0%, var(--pete-green) 100%);
      color:#fff; font-weight:600; border:none; padding:.65rem 1.25rem; border-radius:.5rem;
      box-shadow:0 4px 10px rgba(0,0,0,.25); transition: transform .15s ease, box-shadow .15s ease;
    }
    .btn-pete:hover,.btn-pete:focus{ color:#fff; transform:translateY(-2px); box-shadow:0 6px 14px rgba(0,0,0,.35) }
    .btn-pete:active{ transform:translateY(0); box-shadow:0 3px 8px rgba(0,0,0,.2) }

    /* Panel helpers (same as app layout) */
    .panel{ border:1px solid rgba(0,0,0,.08); border-radius:.75rem; background:#fff; }
    .panel-heading{ padding:.75rem 1rem; border-bottom:1px solid rgba(0,0,0,.06); }
    .panel-footer{ padding:.75rem 1rem; border-top:1px solid rgba(0,0,0,.06); }

    /* Minimal top brand bar (no admin links) */
    .brandbar{
      background-image: linear-gradient(90deg, var(--pete-blue) 0%, var(--pete-green) 100%);
      color:#fff;
    }
  </style>
</head>
<body>

  <div class="brandbar py-2">
    <div class="container d-flex align-items-center gap-2" style="padding: 10px">
      <img src="/PetePanelLogo.png" alt="Pete" style="height:25px;">
    </div>
  </div>

  <main class="container py-5">
    <div class="row justify-content-center">
      <div class="col-sm-10 col-md-8 col-lg-6 col-xl-5">
        <div class="panel shadow-sm">
          <div class="panel-heading d-flex align-items-center justify-content-between">
            <h3 class="mb-0 fs-5"><i class="bi bi-shield-lock me-2"></i>Two-factor code</h3>
            <small class="text-muted">Step 2 of 2</small>
          </div>

          <div class="p-3 p-md-4">
            @if ($errors->any())
              <div class="alert alert-danger">
                @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
              </div>
            @endif

            @if (session('status'))
              <div class="alert alert-success">{{ session('status') }}</div>
            @endif

            @if ($byEmail)
              <p class="text-muted">We emailed a 6-digit code to <strong>{{ $maskedEmail }}</strong>. It expires in {{ $minutes }} minutes (check spam too). No email? Enter one of your recovery codes instead.</p>
            @else
              <p class="text-muted">Open your authenticator app and enter the 6-digit code for Pete Panel. Lost the phone? Enter one of your recovery codes instead.</p>
            @endif

            <form method="POST" action="{{ route('two-factor.verify') }}" autocomplete="off" novalidate>
              @csrf
              <div class="mb-4">
                <label for="code" class="form-label">Code</label>
                <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code"
                       class="form-control form-control-lg text-center @error('code') is-invalid @enderror"
                       style="letter-spacing:.3em" maxlength="20" required autofocus>
              </div>
              <div class="d-grid">
                <button type="submit" class="btn btn-pete btn-lg" id="btn2fa">
                  <i class="bi bi-box-arrow-in-right me-1"></i>Verify
                </button>
              </div>
            </form>

            <div class="d-flex justify-content-center gap-3 mt-3">
              @if ($byEmail)
                <form method="POST" action="{{ route('two-factor.resend') }}">
                  @csrf
                  <button type="submit" class="btn btn-link btn-sm p-0" id="btnResend">Send a new code</button>
                </form>
              @endif
              <a class="small" href="{{ route('login') }}">Start over</a>
            </div>
          </div>
        </div>
      </div>
    </div>
  </main>
</body>
</html>
