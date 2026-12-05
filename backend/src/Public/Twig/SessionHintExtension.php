<?php

declare(strict_types=1);

namespace App\Public\Twig;

use App\Auth\RefreshCookie;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `signed_in()` for the public templates: true when the browser carries the
 * session hint cookie (RefreshCookie::HINT), so the header shows the account
 * menu instead of "Log in" and "Get started".
 *
 * It is a display hint only, never an authorisation check: the hint holds no
 * secret, and the real session is the HttpOnly refresh cookie, which public
 * pages can't see. A stale hint just shows the account menu; following it
 * leads to the app, which asks for a login if the session is gone.
 */
final class SessionHintExtension extends AbstractExtension
{
    private bool $signedIn = false;

    public function observe(ServerRequestInterface $request): void
    {
        $this->signedIn = ($request->getCookieParams()[RefreshCookie::HINT] ?? null) === '1';
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('signed_in', fn (): bool => $this->signedIn)];
    }
}
