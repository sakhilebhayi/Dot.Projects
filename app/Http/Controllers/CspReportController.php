<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Receives Content-Security-Policy violation reports. The policy is ENFORCED (SecurityHeaders; SECURITY_CSP_REPORT_ONLY=true is only the
 * kill-switch back to report-only), so a report here means the browser blocked something a page tried to load: the signal for fixing
 * the page or widening the policy on purpose, instead of guessing. It keeps almost nothing: the directive and the blocked HOST (never the full address, which can carry
 * tokens in its query), logged at most once per pair per day. The body is limited and never echoed.
 */
class CspReportController extends Controller
{
    /** The directives a browser reports; anything else is ignored so the cache is not keyed on invented strings. */
    private const DIRECTIVES = [
        'default-src', 'script-src', 'script-src-elem', 'script-src-attr', 'style-src', 'style-src-elem', 'style-src-attr',
        'img-src', 'font-src', 'connect-src', 'media-src', 'object-src', 'frame-src', 'child-src', 'worker-src',
        'manifest-src', 'base-uri', 'form-action', 'frame-ancestors', 'navigate-to', 'prefetch-src',
    ];

    public function __invoke(Request $request): Response
    {
        $raw = substr((string) $request->getContent(), 0, 8192);
        $json = json_decode($raw, true);
        // Two shapes exist: {"csp-report": {...}} (report-uri) and [{"type": "csp-violation", "body": {...}}] (Reporting API).
        $reports = is_array($json) ? (isset($json['csp-report']) ? [$json['csp-report']] : (array_is_list($json) ? array_map(fn ($r) => is_array($r) ? ($r['body'] ?? []) : [], $json) : [])) : [];

        foreach (array_slice($reports, 0, 5) as $r) {
            if (! is_array($r)) {
                continue;
            }

            $directiveRaw = $r['effective-directive'] ?? $r['effectiveDirective'] ?? $r['violated-directive'] ?? '';
            $blockedRaw = $r['blocked-uri'] ?? $r['blockedURL'] ?? '';
            if (! is_string($directiveRaw) || ! is_string($blockedRaw)) {
                continue;
            }
            // Only the browser's own directive names count; a made-up one is not logged or cached.
            $directive = strtolower(trim(explode(' ', $directiveRaw)[0]));
            if (! in_array($directive, self::DIRECTIVES, true)) {
                continue;
            }
            $blocked = substr($blockedRaw, 0, 2048);
            $host = in_array($blocked, ['inline', 'eval', 'self', ''], true) ? ($blocked ?: 'none') : (strtolower((string) parse_url($blocked, PHP_URL_HOST)) ?: 'other');
            $host = substr((string) preg_replace('/[^a-z0-9.\-]/', '', $host), 0, 100);

            if (Cache::add('csp:'.sha1("$directive:$host").':'.now()->format('Y-m-d'), 1, 90000)) {
                Log::info('csp.violation', ['directive' => $directive, 'blocked_host' => $host]);
            }
        }

        return response()->noContent();
    }
}
