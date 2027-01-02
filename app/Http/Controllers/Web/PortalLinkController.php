<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\IssuePortalLinkRequest;
use App\Models\AccessToken;
use App\Models\Schedule;
use App\Models\Unit;
use App\Policies\PortalPolicy;
use App\Services\Portal\PortalTokenService;
use App\Support\PortalTokenPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PortalLinkController extends Controller
{
    public function __construct(
        private readonly PortalTokenService $tokens,
        private readonly PortalPolicy $policy,
    ) {}

    public function issueUnit(IssuePortalLinkRequest $request, Unit $unit): JsonResponse
    {
        $user = $request->user();
        $this->policy->issue($user, $unit)->authorize();

        $issued = $this->tokens->issueForUnit(
            $unit,
            (string) $user->email,
            $this->expiresAt($request),
        );

        return $this->issuedResponse($issued);
    }

    public function issueSchedule(IssuePortalLinkRequest $request, Schedule $schedule): JsonResponse
    {
        $user = $request->user();
        $this->policy->issue($user, $schedule)->authorize();

        $issued = $this->tokens->issueForSchedule(
            $schedule,
            (string) $user->email,
            $this->expiresAt($request),
        );

        return $this->issuedResponse($issued);
    }

    public function revoke(Request $request, AccessToken $accessToken): JsonResponse
    {
        $user = $request->user();
        $this->policy->revoke($user, $accessToken)->authorize();

        $revoked = $this->tokens->revoke($accessToken, (string) $user->email);

        return response()->json([
            'revoked' => true,
            'link' => PortalTokenPresenter::present($revoked),
        ]);
    }

    private function expiresAt(IssuePortalLinkRequest $request): ?CarbonImmutable
    {
        $days = $request->validated('expires_in_days');

        if ($days === null || $days === '') {
            return null;
        }

        return CarbonImmutable::now('UTC')->addDays((int) $days);
    }

    /**
     * @param  array{plain_token: string, token: AccessToken}  $issued
     */
    private function issuedResponse(array $issued): JsonResponse
    {
        return response()->json([
            'url' => route('portal.show', ['token' => $issued['plain_token']]),
            'link' => PortalTokenPresenter::present($issued['token']),
        ], 201);
    }
}
