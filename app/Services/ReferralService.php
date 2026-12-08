<?php

namespace App\Services;

use App\Models\Organization;

class ReferralService
{
    public function __construct(
        private readonly DynamicIdGeneratorService $idGenerator
    ) {
    }

    public function generateCode(): string
    {
        return $this->idGenerator->generate('referrals');
    }

    public function resolveReferrer(?string $code): ?Organization
    {
        if (blank($code)) {
            return null;
        }

        return Organization::query()
            ->where('referral_code', trim((string) $code))
            ->first();
    }

    public function referralLink(Organization $organization): string
    {
        // Referral links must point to the public frontend, not the API or a
        // stale legacy FRONTEND_URL value. Keep FRONTEND_URL as a fallback for
        // older deployments that have not added FRONTEND_APP_URL yet.
        $base = rtrim((string) env('FRONTEND_APP_URL', env('FRONTEND_URL', config('app.url'))), '/');
        $code = urlencode((string) $organization->referral_code);

        return "{$base}/auth/registration?ref={$code}";
    }
}
