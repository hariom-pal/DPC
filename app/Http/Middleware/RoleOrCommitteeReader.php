<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Proceeding\Services\CommitteeSittingService;
use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\RoleMiddleware;
use Symfony\Component\HttpFoundation\Response;

/**
 * The DPC proposal screens: the department's officers and the Secretary by role, as
 * before — and, to READ one DPC, a member of that DPC's committee once it is allotted
 * (MoM of 27 November 2026, point 11: the members see what the Secretary sees).
 *
 * A committee seat is not a role (item 7 forbids a Commission role for sitting on one
 * DPC's committee), so the role guard alone shuts the members out. This lets a GET of a
 * proposal the member sits on through; every action still asks the proposal policy,
 * and nothing that writes is let through here.
 */
final class RoleOrCommitteeReader
{
    public function handle(Request $request, Closure $next, string $roles): Response
    {
        if ($request->isMethodSafe() && $this->readsOwnDpc($request)) {
            return $next($request);
        }

        return app(RoleMiddleware::class)->handle($request, $next, $roles);
    }

    private function readsOwnDpc(Request $request): bool
    {
        $user = $request->user();
        $bound = $request->route('dpcProposal');
        if ($user === null || $bound === null) {
            return false;
        }

        $proposal = $bound instanceof DpcProposal ? $bound : (new DpcProposal)->resolveRouteBinding($bound);

        return $proposal instanceof DpcProposal && app(CommitteeSittingService::class)->isSeatedOn($proposal, $user);
    }
}
