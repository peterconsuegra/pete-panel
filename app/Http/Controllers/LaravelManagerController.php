<?php

namespace App\Http\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use App\Models\LaravelSite;
use App\Services\PeteOption;
use Symfony\Component\HttpFoundation\Response;
use App\Services\GitSource;
use App\Services\PeteService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Services\OServer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

// Migrated from peteconsuegra/laravel-manager-plugin
class LaravelManagerController extends Controller
{
    private PeteService $pete;
    private PeteOption $peteOptions;

    public function __construct(PeteService $pete, PeteOption $peteOptions)
    {
        $this->middleware('auth');
        $this->pete = $pete;
		$this->peteOptions = $peteOptions;

        // Admins only: importing a repository runs its Composer scripts, and Laravel sites have
        // no owner (user_id), so there is nothing to check a customer's permission against.
        $this->middleware(function ($request, $next) {
            if (Gate::allows('user.admin')) {
                return $next($request);
            }

            $message = 'This area is restricted to administrators only. Please contact your admin if you need access..';

            return $request->expectsJson()
                ? response()->json(['error' => true, 'message' => $message], 403)
                : abort(403, $message);
        });
    }

    /** The Laravel site with this id; 404 for any other kind of site (they share one table). */
    private function laravelSite(int $id): LaravelSite
    {
        return LaravelSite::where('app_name', 'Laravel')->findOrFail($id);
    }

    public function index()
    {
        // Allow per-page like WPL (1..50, default 10)
        $perPage = (int) request()->integer('per_page', 10);
        $perPage = max(1, min($perPage, 50));

        $sites = LaravelSite::where('app_name', 'Laravel')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        $viewsw = '/laravel-manager';

        return view('laravel-manager.index', compact('sites','viewsw'));
    }

    public function create(Request $request)
    {
        // SSH key (optional): show to user for private repos
        [$sshPubKey, $sshKeyError] = OServer::readSshPublicKey();

        $viewsw      = '/laravel-manager';

        return view('laravel-manager.create', [
            'sshPubKey'    => $sshPubKey,
            'sshKeyError'  => $sshKeyError,
            'viewsw' => $viewsw
        ]);
    }

    public function store(Request $request)
    {
        // 0) Normalize URL with domain template (same approach as SiteController)
        $tpl     = (string) $this->peteOptions->get_meta_value('domain_template');
        $visual  = (string) $request->input('laravel_url_visual', '');
        $fullUrl = $this->pete->normalizeUrlWithTemplate($visual, $tpl);

        // Git fields only count for Import: the form also sends them, hidden, for New.
        $import    = $request->input('action_name') === 'import_laravel';
        $gitUrl    = $import ? $request->input('laravel_git') : null;
        $gitBranch = $import ? $request->input('laravel_git_branch') : null;

        // Build the bag we actually validate/persist
        $input = array_replace($request->all(), [
            'url'                 => $fullUrl,
            'laravel_git'         => $gitUrl ?: null,
            'laravel_git_branch'  => $gitBranch ?: null,
        ]);


        $v = Validator::make($input, [
            'action_name' => ['required', 'in:new_laravel,import_laravel'],

            // ✅ include this
            'selected_version' => [
                Rule::requiredIf(fn () => ($input['action_name'] ?? '') === 'new_laravel'),
                'nullable',
                'string',
                // Optionally constrain allowed values:
                Rule::in(['8.*','9.*','10.*','11.*','12.*','13.*']),
                // or allow anything like "10.*": 'regex:/^\d+\.\*$/'
            ],

            // Git fields (only for import)
            'laravel_git' => [
                Rule::requiredIf(fn () => ($input['action_name'] ?? '') === 'import_laravel'),
                'nullable', 'string',
                function (string $field, mixed $value, \Closure $fail): void {
                    if (! is_string($value) || ! GitSource::isValidUrl($value)) {
                        $fail('Use a repository URL like https://github.com/user/project.git, ssh://git@host/user/project.git or git@github.com:user/project.git.');
                    }
                },
            ],
            'laravel_git_branch' => [
                Rule::requiredIf(fn () => ($input['action_name'] ?? '') === 'import_laravel'),
                'nullable', 'string',
                function (string $field, mixed $value, \Closure $fail): void {
                    if (! is_string($value) || ! GitSource::isValidBranch($value)) {
                        $fail('Use a branch or tag name with letters, numbers and . _ / + # @ - only.');
                    }
                },
            ],

            // URL (same as before)
            'url' => [
                'required',
                'max:255',
                'regex:/^(?!\-)(?:[a-z0-9\-]+\.)+[a-z]{2,}$/i',
                Rule::unique('sites', 'url'),
            ],
        ], [
            'url.regex' => 'Please enter a valid domain, e.g. myapp.example.com or sub.mysite.org',
            'laravel_git.required'        => 'Repository URL is required for Import.',
            'laravel_git_branch.required' => 'Branch is required for Import.',
            'selected_version.required'   => 'Please select a Laravel version.',
        ]);

        if ($v->fails()) {
            return $this->pete->fail($request, 'Validation failed.', $v->errors()->toArray(), 422);
        }

        // 2) Business guard: forbidden domains
        if ($this->pete->isTheURLForbidden($fullUrl)) {
            return $this->pete->fail($request, 'URL forbidden.', [
                'laravel_url_visual' => ['This URL is not allowed.'],
            ], 422);
        }

        // 3) Persist
        $data = $v->validated();

        $site = new LaravelSite();
        $site->action_name                  = $data['action_name'] === 'new_laravel' ? 'New' : 'Import';
        $site->url                          = $fullUrl;         // normalized & validated
        $site->set_project_name($site->url);
        $site->app_name                     = 'Laravel';
        $site->wordpress_laravel_git        = $data['laravel_git']        ?? null;
        $site->wordpress_laravel_git_branch = $data['laravel_git_branch'] ?? null;
        $site->laravel_version              = $data['selected_version']   ?? null;

        $result = $site->create_laravel();

        if (! $site->exists) {
            $reason = ($site->action_name === 'Import'
                ? 'The repository could not be imported. Check the URL, the branch and, for a private repository, the SSH key.'
                : 'Laravel could not be installed.') . "\n" . $result->tail();

            return $this->pete->fail($request, $reason, [
                $site->action_name === 'Import' ? 'laravel_git' : 'selected_version' => [$reason],
            ], 422);
        }

        $site->create_config_file();
        OServer::reload_server();

        if (! $result->successful()) {
            return $this->pete->fail($request, "The files of {$site->url} are in place, but Composer failed. Open the site's logs in Laravel Sites to see why.", [], 500);
        }

        // 4) Respond
        return response()->json([
            'ok'  => true,
            'id'  => $site->id,
            'url' => route('lm.logs', $site->id),
        ], Response::HTTP_CREATED);
    }



    public function logs(int $id)
    {
        $site = $this->laravelSite($id);

        // server logs (optional), pass paths/content like you do now
        $web_server_error_file         = '/var/log/apache2/error.log';
        $web_server_access_file        = '/var/log/apache2/access.log';
        $web_server_error_file_content = @file_get_contents($web_server_error_file) ?: '';
        $web_server_access_file_content= @file_get_contents($web_server_access_file) ?: '';

        $viewsw      = '/laravel-manager';

        return view('laravel-manager.logs', compact(
            'site',
            'web_server_error_file',
            'web_server_access_file',
            'web_server_error_file_content',
            'web_server_access_file_content',
            'viewsw'
        ));
    }

    public function delete(Request $request)
    {
        $data = $request->validate([
            'site_id' => ['required', 'integer', 'exists:sites,id'],
        ]);

        $site = $this->laravelSite((int) $data['site_id']);

        try {
            // If you want to run your removal script too, uncomment:
            $site->delete_laravel();
            $site->delete();

            return back()->with('status', 'Laravel instance removed.');
        } catch (\Throwable $e) {
            \Log::error('LaravelManager delete failed', [
                'site_id' => $site->id,
                'error'   => $e->getMessage(),
            ]);

            return back()->withErrors('Delete failed. Please try again.');
        }
    }

    public function generateSsl(Request $request): Response
    {
        $peteOptions = app(PeteOption::class);

        // Only allow SSL generation in production
        if ($peteOptions->get_meta_value('environment') !== 'production') {
            return response()->json([
                'error'   => true,
                'message' => 'This feature is only available in production environment',
            ], 400);
        }

        $currentUser = Auth::user();

        /** @var LaravelSite $site */
        $site = $this->laravelSite((int) $request->input('site_id'));

        // Optimistically mark SSL and kick off cert generation
        $site->ssl = true;
        $site->save();

        // Delegate to your model method that triggers certbot/ACME flow
        $site->generate_ssl((string) $currentUser->email);

        return response()->json(['ok' => true, 'site_id' => $site->id]);
    }
}
