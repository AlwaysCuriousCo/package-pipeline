<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The session middleware for the public HTML pages — and what makes those
 * pages CDN-cacheable.
 *
 * The pages are anonymous by design (see PackagePageController), but inside
 * the `web` group every anonymous visitor was handed a session anyway: a row
 * written per request on the database driver, a Set-Cookie on every response,
 * and `Cache-Control: no-cache, private` alongside it — which forbids any CDN
 * or shared proxy from ever serving the page twice. For a surface whose whole
 * job is to be linked to, that threw away the cheapest capacity there is.
 *
 * So the session becomes something a request brings rather than something
 * every request is given. A request holding a session cookie gets the
 * ordinary StartSession treatment: an admin stays signed in, sees the page as
 * themselves, and the response stays private. A request holding none gets no
 * session, no cookie, and a `public` cache header — the anonymous page is the
 * same for everyone who could ever see it, and now says so. A CDN configured
 * to pass requests that carry cookies through to the origin serves both
 * correctly.
 *
 * One exception runs the other way: a page in Presentation Mode is a Livewire
 * component whose round trips need a session and the CSRF token it holds, no
 * matter who is watching. The controller starts one mid-request via start();
 * the response then carries the session cookie and stays private, exactly as
 * if the cookie had arrived with the request.
 *
 * Wraps StartSession rather than extending it: an excluded middleware takes
 * its subclasses down with it, and this class is attached to routes that
 * exclude StartSession.
 */
class PageSession
{
    public function __construct(
        private readonly StartSession $sessions,
        private readonly SessionManager $manager,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if ($request->cookies->has((string) config('session.cookie'))) {
            return $this->sessions->handle($request, $next);
        }

        $response = $next($request);

        // The controller started a session mid-request (a deck): finish what
        // StartSession would have — hand its cookie out and persist it.
        if ($request->hasSession()) {
            if ($response instanceof Response) {
                $this->addCookieToResponse($response, $request);
            }

            $request->session()->save();

            return $response;
        }

        $seconds = (int) config('registry.pages.html_cache_seconds');

        if ($seconds > 0 && $request->isMethod('GET')
            && $response instanceof Response && $response->getStatusCode() === 200) {
            $response->headers->set('Cache-Control', 'public, max-age='.$seconds);
        }

        return $response;
    }

    /**
     * Start a session mid-request, for a page that turns out to need one
     * after all. A no-op when the request already holds a session.
     */
    public function start(Request $request): void
    {
        if ($request->hasSession()) {
            return;
        }

        $session = $this->manager->driver();

        $session->setId($request->cookies->get($session->getName()));
        $session->setRequestOnHandler($request);
        $session->start();

        $request->setLaravelSession($session);
    }

    /**
     * The session cookie, with the parameters StartSession would have used.
     */
    private function addCookieToResponse(Response $response, Request $request): void
    {
        $session = $request->session();

        $response->headers->setCookie(new Cookie(
            $session->getName(),
            $session->getId(),
            (bool) config('session.expire_on_close') ? 0 : now()->addMinutes((int) config('session.lifetime')),
            (string) config('session.path'),
            config('session.domain'),
            (bool) config('session.secure'),
            (bool) config('session.http_only', true),
            false,
            config('session.same_site'),
            (bool) config('session.partitioned'),
        ));
    }
}
