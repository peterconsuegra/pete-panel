{{--
    Docker stack (wp-pete-docker) health and version.
    $dockerStack: App\Services\DockerStack::status()
    $alwaysShow:  true on the update page; elsewhere it only renders when
                  something needs the admin's attention.
--}}
@php
    use App\Services\DockerStack;
    $alwaysShow = $alwaysShow ?? false;
    $state      = $dockerStack['state'];
    $attention  = DockerStack::needsAttention($dockerStack);
@endphp

@if($state !== DockerStack::STATE_NOT_DOCKER && ($attention || $alwaysShow))
<div class="alert {{ $attention ? 'alert-warning' : 'alert-success' }} mb-3" role="alert" id="docker-stack-status">
    @if($state === DockerStack::STATE_CGI_DOWN)
        <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1"></i>Apache cannot run Pete's internal scripts</div>
        <div class="small mb-2">
            New or imported sites, SSL certificates and security changes will not take effect until this is fixed.
            It usually happens after the server restarts. Run on the server:
        </div>
        <pre class="bg-dark text-light p-2 rounded small mb-2"><code>{{ DockerStack::restartCgiCommand() }}</code></pre>
        <div class="small">Then update the Docker stack (below) so a restart can't cause it again.</div>
        <pre class="bg-dark text-light p-2 rounded small mt-2 mb-0"><code>{{ DockerStack::updateCommand() }}</code></pre>
    @elseif($state === DockerStack::STATE_OUTDATED)
        <div class="fw-semibold mb-1"><i class="bi bi-arrow-up-circle me-1"></i>Docker stack update available</div>
        <div class="small mb-2">
            @if(!empty($dockerStack['php_outdated']) && $dockerStack['version'] && version_compare($dockerStack['version'], $dockerStack['required'], '>='))
                Apache's container is up to date, but the PHP container still runs the previous version.
            @else
                Your server's Docker stack is {{ $dockerStack['version'] ? 'version ' . $dockerStack['version'] : 'older than 1.1' }};
                Pete needs {{ $dockerStack['required'] }} or newer.
            @endif
            It brings security improvements for the server, keeps Apache's internal scripts working after a restart
            (new sites would not load and SSL could not be issued), hides passwords and API keys in the firewall log, and lets
            Pete undo a site change Apache does not accept. Updating the panel does not update the stack: run on the server
            (the build takes some minutes; then your sites are down for less than a minute while the containers restart):
        </div>
        <pre class="bg-dark text-light p-2 rounded small mb-0"><code>{{ DockerStack::updateCommand() }}</code></pre>
    @elseif($state === DockerStack::STATE_UNREACHABLE)
        <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1"></i>Pete cannot reach Apache's internal scripts</div>
        <div class="small mb-0">
            The panel got {{ $dockerStack['http'] ? 'HTTP ' . $dockerStack['http'] : 'no answer' }} from the apache container.
            Check that it runs: <code>cd {{ DockerStack::stackFolder() }} && docker compose ps</code>
        </div>
    @else
        <div class="fw-semibold mb-1"><i class="bi bi-check-circle me-1"></i>Docker stack {{ $dockerStack['version'] }} is up to date</div>
        @if(empty($dockerStack['reload_failed_at']))
            <div class="small mb-0">Apache runs Pete's internal scripts normally.</div>
        @endif
    @endif

    @if(!empty($dockerStack['reload_failed_at']) && $state !== DockerStack::STATE_CGI_DOWN)
        <div class="small mt-2 mb-0">
            The last Apache reload failed ({{ $dockerStack['reload_failed_at'] }} UTC), so a site created or changed then may not be live yet.
            @if($state === DockerStack::STATE_OK)
                Apache works again now. To load anything still pending, run on the server
                <code>{{ DockerStack::restartCgiCommand() }}</code>
                (this notice clears after the next successful reload).
            @endif
        </div>
    @endif
</div>
@endif
