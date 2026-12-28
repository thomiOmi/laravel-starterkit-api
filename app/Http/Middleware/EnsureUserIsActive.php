<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\Identity;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Reject authenticated requests from users whose account status does not
 * allow authentication (inactive, suspended, or banned).
 *
 * @throws AuthenticationException   When the request has no authenticated user.
 * @throws AccessDeniedHttpException When the user's status blocks authentication.
 */
final readonly class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->authenticatedPrincipal($request);

        if (! $user instanceof Authenticatable) {
            throw new AuthenticationException(__('auth.unauthenticated'));
        }

        if (! $user instanceof Identity) {
            throw new AccessDeniedHttpException(__('auth.http_forbidden'));
        }

        $status = $user->status();

        if (! $status->allowsAuthentication()) {
            throw new AccessDeniedHttpException(__($status->blockedMessageKey()));
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }

    /**
     * Resolve the authenticated principal without relying on a concrete model type.
     */
    private function authenticatedPrincipal(Request $request): ?Authenticatable
    {
        return $request->user();
    }
}
