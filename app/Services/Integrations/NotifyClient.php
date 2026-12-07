<?php

namespace App\Services\Integrations;

/**
 * Sends one event to Dot.Notify (POST /api/ingest/events): "this happened to this company, tell this person".
 * The scheme is Notify's own, as Dot.HR uses it; the sending, signing and circuit breaker are SignedIngestClient's.
 */
final class NotifyClient extends SignedIngestClient
{
    protected function service(): string
    {
        return 'notify';
    }

    protected function name(): string
    {
        return 'Dot.Notify';
    }

    protected function refusal(int $status): string
    {
        return match ($status) {
            401, 403 => 'Dot.Notify did not accept the connection from Dot.Projects. This is a set-up fault on the platform, not something in this business; the team that runs Dot has been shown what to fix.',
            404 => 'Dot.Notify does not know this business: it must be linked to InfoDot in both apps.',
            422 => 'Dot.Notify refused the event as invalid.',
            default => 'Dot.Notify answered '.$status.'.',
        };
    }
}
