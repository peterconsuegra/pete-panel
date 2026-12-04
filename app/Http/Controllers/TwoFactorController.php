<?php

namespace App\Http\Controllers;

use App\Models\SystemAlert;
use App\Models\User;
use App\Services\AdminNotifier;
use App\Services\Totp;
use App\Services\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Two-factor authentication: the user's own settings page (turn on, recovery
 * codes, turn off) and the code step of the login.
 */
class TwoFactorController extends Controller
{
    /** The login waits for the code this long after the correct password. */
    public const CHALLENGE_MINUTES = 5;
    /** Wrong codes before the password has to be typed again. */
    public const CHALLENGE_TRIES = 5;

    private const SETUP_KEY   = 'two_factor.setup_secret';
    private const PENDING_KEY = 'login.two_factor';

    public function __construct()
    {
        $this->middleware('auth')->except(['challenge', 'verify']);
        $this->middleware('guest')->only(['challenge', 'verify']);
    }

    /* ------------------------------------------------------------------ settings */

    public function show(Request $request): View
    {
        $user   = $request->user();
        $secret = null;
        if (! $user->hasTwoFactor() && $request->session()->has(self::SETUP_KEY)) {
            $secret = Crypt::decryptString($request->session()->get(self::SETUP_KEY));
        }

        return view('two_factor.show', [
            'viewsw'        => '/two-factor',
            'user'          => $user,
            'setupSecret'   => $secret ? Totp::groupSecret($secret) : null,
            'setupUri'      => $secret ? Totp::uri($secret, $user->email, TwoFactor::ISSUER . ' (' . $request->getHost() . ')') : null,
            'recoveryCodes' => $request->session()->get('two_factor.recovery_codes'),
            'remaining'     => $user->hasTwoFactor() ? TwoFactor::remainingRecoveryCodes($user) : 0,
        ]);
    }

    /** Step 1: the user confirms the password, Pete makes a secret (kept in the session until confirmed). */
    public function start(Request $request): RedirectResponse
    {
        $this->checkPassword($request);

        $request->session()->put(self::SETUP_KEY, Crypt::encryptString(Totp::generateSecret()));

        return redirect()->route('two-factor.show');
    }

    /** Step 2: a code from the app proves it has the secret; 2FA is on. */
    public function confirm(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);

        $encrypted = $request->session()->get(self::SETUP_KEY);
        if (! $encrypted) {
            return redirect()->route('two-factor.show')->with('two_factor_error', 'The setup expired. Start again.');
        }

        $secret = Crypt::decryptString($encrypted);
        $step   = Totp::verify($secret, $request->input('code'));
        if ($step === null) {
            return back()->withErrors(['code' => 'That code is not right. Check that the phone\'s time is set automatically and try the current code.']);
        }

        $codes = TwoFactor::enable($request->user(), $secret, $step);
        $request->session()->forget(self::SETUP_KEY);
        Log::info('Two-factor authentication turned on.', ['user_id' => $request->user()->id]);

        return redirect()->route('two-factor.show')
            ->with('two_factor.recovery_codes', $codes)
            ->with('two_factor_success', 'Two-factor authentication is on. Save the recovery codes below now: they are shown only once.');
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SETUP_KEY);

        return redirect()->route('two-factor.show');
    }

    public function recoveryCodes(Request $request): RedirectResponse
    {
        $this->checkPassword($request);

        $codes = TwoFactor::regenerateRecoveryCodes($request->user());

        return redirect()->route('two-factor.show')
            ->with('two_factor.recovery_codes', $codes)
            ->with('two_factor_success', 'New recovery codes. The old ones no longer work.');
    }

    public function disable(Request $request): RedirectResponse
    {
        $this->checkPassword($request);
        $request->validate(['code' => ['required', 'string', 'max:20']]);

        $user = $request->user();
        if (! TwoFactor::check($user, $request->input('code'))) {
            return back()->withErrors(['code' => 'That code is not right.']);
        }

        TwoFactor::disable($user);
        Log::warning('Two-factor authentication turned off.', ['user_id' => $user->id]);

        return redirect()->route('two-factor.show')->with('two_factor_success', 'Two-factor authentication is off.');
    }

    private function checkPassword(Request $request): void
    {
        $request->validate(['current_password' => ['required', 'string']]);

        if (! Hash::check($request->input('current_password'), $request->user()->password)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'current_password' => 'The password is not right.',
            ]);
        }
    }

    /* ------------------------------------------------------------------ login step */

    /** Called by LoginController after a correct password, for a user with 2FA on. */
    public static function beginChallenge(Request $request, User $user, bool $remember): RedirectResponse
    {
        $request->session()->put(self::PENDING_KEY, [
            'id'       => $user->id,
            'remember' => $remember,
            'expires'  => now()->addMinutes(self::CHALLENGE_MINUTES)->timestamp,
            'tries'    => 0,
        ]);

        return redirect()->route('two-factor.challenge');
    }

    public function challenge(Request $request)
    {
        if (! $this->pending($request)) {
            return redirect()->route('login');
        }

        return view('auth.two_factor_challenge');
    }

    public function verify(Request $request): RedirectResponse
    {
        $pending = $this->pending($request);
        if (! $pending) {
            return redirect()->route('login')->withErrors(['email' => 'The sign-in expired. Enter your password again.']);
        }

        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = User::find($pending['id']);

        if ($user && $user->hasTwoFactor() && TwoFactor::check($user, $request->input('code'))) {
            $request->session()->forget(self::PENDING_KEY);
            Auth::login($user, (bool) $pending['remember']);
            $request->session()->regenerate();

            return redirect()->intended('/');
        }

        $pending['tries']++;
        if ($pending['tries'] >= self::CHALLENGE_TRIES) {
            $request->session()->forget(self::PENDING_KEY);
            $this->alertWrongCodes($request, $user);

            return redirect()->route('login')->withErrors(['email' => 'Too many wrong codes. Enter your password again.']);
        }

        $request->session()->put(self::PENDING_KEY, $pending);

        return back()->withErrors(['code' => 'That code is not right.']);
    }

    /** @return array{id:int,remember:bool,expires:int,tries:int}|null */
    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get(self::PENDING_KEY);
        if (! is_array($pending) || ($pending['expires'] ?? 0) < time()) {
            $request->session()->forget(self::PENDING_KEY);
            return null;
        }

        return $pending;
    }

    /** The password was right but the codes were not: someone may have the password. */
    private function alertWrongCodes(Request $request, ?User $user): void
    {
        $ip    = (string) $request->ip();
        $email = $user?->email ?? 'unknown user';

        AdminNotifier::raise(
            SystemAlert::TYPE_LOGIN_LOCKOUT,
            'login-2fa:' . ($user?->id ?? 0) . ':' . $ip,
            "Correct password but wrong two-factor codes for {$email}",
            "Someone signed in to Pete Panel with the right password for {$email} from {$ip}, then entered "
                . self::CHALLENGE_TRIES . " wrong two-factor codes. Two-factor authentication stopped them, but they know the password: change it.",
            ['ip' => $ip, 'email' => $email, 'user_agent' => (string) $request->userAgent()],
            null,
            6
        );
    }
}
