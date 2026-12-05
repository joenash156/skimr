<?php

declare(strict_types=1);

namespace App\Tests\Public;

use App\Auth\RefreshCookie;
use App\Tests\AppTestCase;

/** The public header follows the session hint cookie (account menu vs Log in). */
final class SessionHintTest extends AppTestCase
{
    public function testSignedOutVisitorsSeeLogInAndGetStarted(): void
    {
        $html = (string) $this->app()->handle($this->buildRequest('GET', '/en/'))->getBody();

        self::assertStringContainsString('data-auth="login"', $html);
        self::assertStringNotContainsString('account-menu__button', $html);
    }

    public function testTheHintCookieShowsTheAccountMenuInstead(): void
    {
        $request = $this->buildRequest('GET', '/en/')->withCookieParams([RefreshCookie::HINT => '1']);
        $html = (string) $this->app()->handle($request)->getBody();

        self::assertStringContainsString('account-menu__button', $html);
        self::assertStringContainsString('/app/logout?to=%2Fen%2F', $html);
        self::assertStringNotContainsString('data-auth="login"', $html);
    }

    public function testAnyOtherHintValueIsIgnored(): void
    {
        $request = $this->buildRequest('GET', '/en/')->withCookieParams([RefreshCookie::HINT => 'yes']);
        $html = (string) $this->app()->handle($request)->getBody();

        self::assertStringContainsString('data-auth="login"', $html);
    }
}
