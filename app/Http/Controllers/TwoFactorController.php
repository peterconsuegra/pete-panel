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

    private const SETUP_KEY        = 'two_factor.setup_secret';
    private const SETUP_METHOD_KEY = 'two_factor.setup_method';
    private const PENDING_KEY      = 'login.two_factor';

    public function __construct()
    {
        $this->middleware('auth')->except(['challenge', 'verify', 'resend']);
        $this->middleware('guest')->only(['challenge', 'verify', 'resend']);
    }

    /* ------------------------------------------------------------------ settings */

    public function show(Request $request): View
    {
        $user        = $request->user();
        $secret      = null;
        $setupMethod = null;
        if (! $user->hasTwoFactor()) {
            $setupMethod = $request->session()->get(self::SETUP_METHOD_KEY);
            if ($setupMethod === TwoFactor::METHOD_TOTP && $request->session()->has(self::SETUP_KEY)) {
                $secret = Crypt::decryptString($request->session()->get(self::SETUP_KEY));
            } elseif ($setupMethod === TwoFactor::METHOD_EMAIL && ! TwoFactor::hasPendingEmailCode('setup')) {
                $setupMethod = null; // the emailed code expired
            } elseif ($setupMethod !== TwoFactor::METHOD_EMAIL) {
                $setupMethod = null;
            }
        }

        return view('two_factor.show', [
            'viewsw'         => '/two-factor',
            'user'           => $user,
            'method'         => $user->hasTwoFactor() ? TwoFactor::method($user) : null,
            'setupMethod'    => $setupMethod,
            'setupSecret'    => $secret ? Totp::groupSecret($secret) : null,
            'setupUri'       => $secret ? Totp::uri($secret, $user->email, TwoFactor::ISSUER . ' (' . $request->getHost() . ')') : null,
            'emailAvailable' => TwoFactor::emailAvailable(),
            'maskedEmail'    => TwoFactor::maskEmail($user->email),
            'manageCodeSent' => TwoFactor::hasPendingEmailCode('manage'),
            'recoveryCodes'  => $request->session()->get('two_factor.recovery_codes'),
            'remaining'      => $user->hasTwoFactor() ? TwoFactor::remainingRecoveryCodes($user) : 0,
        ]);
    }

    /**
     * Step 1: the user confirms the password and picks the method. App: Pete makes a
     * secret (kept in the session until confirmed). Email: Pete emails a code.
     */
    public function start(Request $request): RedirectResponse
    {
        $this->checkPassword($request);
        $method = $request->input('method') === TwoFactor::METHOD_EMAIL ? TwoFactor::METHOD_EMAIL : TwoFactor::METHOD_TOTP;

        $request->session()->forget([self::SETUP_KEY, self::SETUP_METHOD_KEY]);

        if ($method === TwoFactor::METHOD_EMAIL) {
            $error = TwoFactor::sendEmailCode($request->user(), 'setup', (string) $request->ip());
            if ($error !== null) {
                return redirect()->route('two-factor.show')->with('two_factor_error', $error);
            }
        } else {
            $request->session()->put(self::SETUP_KEY, Crypt::encryptString(Totp::generateSecret()));
        }
        $request->session()->put(self::SETUP_METHOD_KEY, $method);

        return redirect()->route('two-factor.show');
    }

    /** Step 2: a code from the app proves it has the secret; 2FA is on. */
    public function confirm(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);

        if ($request->session()->get(self::SETUP_METHOD_KEY) === TwoFactor::METHOD_EMAIL) {
            if (! TwoFactor::checkEmailCode($request->user(), 'setup', (string) $request->input('code'))) {
                return back()->withErrors(['code' => 'That code is not right or expired.']);
            }
            $codes = TwoFactor::enableEmail($request->user());
            $request->session()->forget([self::SETUP_KEY, self::SETUP_METHOD_KEY]);
            Log::info('Two-factor authentication (email codes) turned on.', ['user_id' => $request->user()->id]);

            return redirect()->route('two-factor.show')
                ->with('two_factor.recovery_codes', $codes)
                ->with('two_factor_success', 'Two-factor authentication is on: each sign-in emails you a code. Save the recovery codes below now: they are shown only once.');
        }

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
        $request->session()->forget([self::SETUP_KEY, self::SETUP_METHOD_KEY]);
        Log::info('Two-factor authentication turned on.', ['user_id' => $request->user()->id]);

        return redirect()->route('two-factor.show')
            ->with('two_factor.recovery_codes', $codes)
            ->with('two_factor_success', 'Two-factor authentication is on. Save the recovery codes below now: they are shown only once.');
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget([self::SETUP_KEY, self::SETUP_METHOD_KEY, 'two_factor.email_code.setup']);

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
        if (! TwoFactor::checkForManage($user, (string) $request->input('code'))) {
            return back()->withErrors(['code' => 'That code is not right.']);
        }

        TwoFactor::disable($user);
        Log::warning('Two-factor authentication turned off.', ['user_id' => $user->id]);

        return redirect()->route('two-factor.show')->with('two_factor_success', 'Two-factor authentication is off.');
    }

    /** Email method: a code to turn two-factor off. */
    public function sendManageCode(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $user->hasTwoFactor() || TwoFactor::method($user) !== TwoFactor::METHOD_EMAIL) {
            return redirect()->route('two-factor.show');
        }

        $error = TwoFactor::sendEmailCode($user, 'manage', (string) $request->ip());

        return redirect()->route('two-factor.show')->with(
            $error === null ? 'two_factor_success' : 'two_factor_error',
            $error ?? 'Code sent to ' . TwoFactor::maskEmail($user->email) . '.'
        );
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
            'expires'  => now()->addMinutes(TwoFactor::method($user) === TwoFactor::METHOD_EMAIL ? TwoFactor::EMAIL_CODE_MINUTES : self::CHALLENGE_MINUTES)->timestamp,
            'tries'    => 0,
        ]);

        $redirect = redirect()->route('two-factor.challenge');
        if (TwoFactor::method($user) === TwoFactor::METHOD_EMAIL) {
            $error = TwoFactor::sendEmailCode($user, 'login', (string) $request->ip());
            if ($error !== null) {
                $redirect->withErrors(['code' => $error . ' Use a recovery code.']);
            }
        }

        return $redirect;
    }

    public function challenge(Request $request)
    {
        $pending = $this->pending($request);
        $user    = $pending ? User::find($pending['id']) : null;
        if (! $user) {
            return redirect()->route('login');
        }

        $email = TwoFactor::method($user) === TwoFactor::METHOD_EMAIL;

        return view('auth.two_factor_challenge', [
            'byEmail'     => $email,
            'maskedEmail' => $email ? TwoFactor::maskEmail($user->email) : null,
            'minutes'     => TwoFactor::EMAIL_CODE_MINUTES,
        ]);
    }

    /** Email method: send the sign-in code again (at most once a minute). */
    public function resend(Request $request): RedirectResponse
    {
        $pending = $this->pending($request);
        $user    = $pending ? User::find($pending['id']) : null;
        if (! $user || TwoFactor::method($user) !== TwoFactor::METHOD_EMAIL) {
            return redirect()->route('login');
        }

        $error = TwoFactor::sendEmailCode($user, 'login', (string) $request->ip());
        if ($error !== null) {
            return back()->withErrors(['code' => $error]);
        }

        $pending['expires'] = now()->addMinutes(TwoFactor::EMAIL_CODE_MINUTES)->timestamp;
        $request->session()->put(self::PENDING_KEY, $pending);

        return back()->with('status', 'A new code is on its way to ' . TwoFactor::maskEmail($user->email) . '.');
    }

    public function verify(Request $request): RedirectResponse
    {
        $pending = $this->pending($request);
        if (! $pending) {
            return redirect()->route('login')->withErrors(['email' => 'The sign-in expired. Enter your password again.']);
        }

        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = User::find($pending['id']);

        if ($user && $user->hasTwoFactor() && TwoFactor::checkForLogin($user, (string) $request->input('code'))) {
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
