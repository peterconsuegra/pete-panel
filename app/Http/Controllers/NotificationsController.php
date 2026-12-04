<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\SystemAlert;
use App\Services\AdminNotifier;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Admin → Notifications: the SMTP server (SendGrid by default) that emails critical
 * system alerts to the admin, and the alerts themselves.
 */
class NotificationsController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware(function ($request, $next) {
            if (! Gate::allows('user.admin')) {
                return redirect()
                    ->route('sites.index')
                    ->with('error', true)
                    ->with('error_message', 'This area is restricted to administrators only. Please contact your admin if you need access..');
            }

            return $next($request);
        });
    }

    public function index(): View
    {
        $settings    = AdminNotifier::settings();
        $masked      = AdminNotifier::maskedPassword($settings);
        $configured  = AdminNotifier::isConfigured($settings);
        $alerts      = SystemAlert::query()->latest('id')->limit(100)->get();
        $openCount   = SystemAlert::query()->open()->count();
        $currentUser = Auth::user();
        $viewsw      = '/notifications';

        // Suggested defaults the first time: this admin's email and the URL in use.
        if ($settings['to'] === '' && $currentUser) {
            $settings['to'] = (string) $currentUser->email;
        }
        if ($settings['panel_url'] === '') {
            $settings['panel_url'] = request()->getSchemeAndHttpHost();
        }

        return view('admin.notifications', compact(
            'settings', 'masked', 'configured', 'alerts', 'openCount', 'currentUser', 'viewsw'
        ));
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled'          => ['nullable', 'in:1'],
            'to'               => ['required', 'string', 'max:500'],
            'from_address'     => ['required', 'email', 'max:191'],
            'from_name'        => ['nullable', 'string', 'max:100'],
            'smtp_host'        => ['required', 'string', 'max:191', 'regex:/^[A-Za-z0-9.-]+$/'],
            'smtp_port'        => ['required', 'integer', 'in:25,465,587,2525'],
            'smtp_username'    => ['required', 'string', 'max:191'],
            'smtp_password'    => ['nullable', 'string', 'max:500'],
            'panel_url'        => ['nullable', 'url', 'max:191'],
            'server_label'     => ['nullable', 'string', 'max:100'],
            'types'            => ['nullable', 'array'],
            'types.*'          => ['in:1'],
            'attack_threshold' => ['required', 'integer', 'min:5', 'max:10000'],
        ]);

        $current    = AdminNotifier::settings();
        $recipients = AdminNotifier::recipients(['to' => $data['to']]);
        if ($recipients === []) {
            return back()->withInput()->withErrors(['to' => 'Enter at least one valid email address.']);
        }

        $settings = [
            'enabled'          => ! empty($data['enabled']),
            'to'               => implode(', ', $recipients),
            'from_address'     => $data['from_address'],
            'from_name'        => trim((string) ($data['from_name'] ?? '')) ?: 'Pete Panel',
            'smtp_host'        => trim($data['smtp_host']),
            'smtp_port'        => (int) $data['smtp_port'],
            'smtp_username'    => trim($data['smtp_username']),
            // Left empty: keep the saved key (the form never shows it).
            'smtp_password'    => trim((string) ($data['smtp_password'] ?? '')) !== ''
                ? trim((string) $data['smtp_password'])
                : $current['smtp_password'],
            'panel_url'        => rtrim((string) ($data['panel_url'] ?? ''), '/') ?: $request->getSchemeAndHttpHost(),
            'server_label'     => trim((string) ($data['server_label'] ?? '')),
            'types'            => [
                'ssl'     => ! empty($data['types']['ssl']),
                'files'   => ! empty($data['types']['files']),
                'attacks' => ! empty($data['types']['attacks']),
                'logins'  => ! empty($data['types']['logins']),
            ],
            'attack_threshold' => (int) $data['attack_threshold'],
        ];

        AdminNotifier::save($settings);

        if ($request->input('action') === 'test') {
            $error = AdminNotifier::sendTest();

            return redirect()->route('admin.notifications')->with(
                $error === null ? 'notify_success' : 'notify_error',
                $error === null
                    ? 'Settings saved. Test email sent to ' . implode(', ', $recipients) . ': check the inbox (and spam).'
                    : 'Settings saved, but the test email failed: ' . $error
            );
        }

        return redirect()->route('admin.notifications')->with(
            'notify_success',
            $settings['enabled'] ? 'Settings saved. Critical alerts will be emailed.' : 'Settings saved. Email alerts are off.'
        );
    }

    public function resolve(SystemAlert $alert): RedirectResponse
    {
        if ($alert->resolved_at === null) {
            $alert->resolved_at = now();
            $alert->save();
        }

        return redirect()->route('admin.notifications')->with('notify_success', 'Alert cleared.');
    }

    public function resolveAll(): RedirectResponse
    {
        $count = SystemAlert::query()->open()->update(['resolved_at' => now()]);

        return redirect()->route('admin.notifications')->with('notify_success', "{$count} alert(s) cleared.");
    }
}
