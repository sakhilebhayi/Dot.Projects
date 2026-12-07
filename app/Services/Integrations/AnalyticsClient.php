<?php

namespace App\Services\Integrations;

/**
 * Sends one daily snapshot to Dot.Analytics (POST /api/ingest/snapshots, its docs/metrics-contract.md): the
 * business's delivery numbers, signed with this platform's own secret. Analytics stores a snapshot once; a
 * retry of the same one is answered as a replay, so the outbox may send it again safely.
 */
final class AnalyticsClient extends SignedIngestClient
{
    protected function service(): string
    {
        return 'analytics';
    }

    protected function name(): string
    {
        return 'Dot.Analytics';
    }

    protected function refusal(int $status): string
    {
        return match ($status) {
            401, 403 => 'Dot.Analytics did not accept the connection from Dot.Projects. This is a set-up fault on the platform, not something in this business; the team that runs Dot has been shown what to fix.',
            404 => 'Dot.Analytics does not know this business: it must be linked to InfoDot in both apps.',
            413 => 'Dot.Analytics refused the snapshot as too large.',
            422 => 'Dot.Analytics refused the snapshot as invalid.',
            default => 'Dot.Analytics answered '.$status.'.',
        };
    }
}
