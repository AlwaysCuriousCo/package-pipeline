<?php

use App\Http\Controllers\Billing\BillingController;
use App\Http\Controllers\Billing\CheckoutController;
use App\Http\Controllers\Billing\RegisterController;
use App\Http\Controllers\Billing\SubscriptionTokenController;
use App\Http\Controllers\Billing\WelcomeController;
use App\Http\Controllers\DownloadExportController;
use App\Http\Controllers\GitHubAppRegistrationController;
use App\Http\Controllers\GitHubWebhookController;
use App\Http\Controllers\GitLabWebhookController;
use App\Http\Controllers\MerchantWebhookController;
use App\Http\Controllers\Pages\PackageArchiveController;
use App\Http\Controllers\Pages\PackageAssetController;
use App\Http\Controllers\Pages\PackageBadgeController;
use App\Http\Controllers\Pages\PackagePageController;
use App\Http\Controllers\Pages\PricingController;
use App\Http\Controllers\Pages\RepositoryPageController;
use App\Http\Controllers\Pages\SitemapController;
use App\Http\Controllers\PasswordSetupController;
use App\Http\Controllers\SbomExportController;
use App\Http\Controllers\SourceConnectionController;
use App\Http\Controllers\SsoController;
use App\Http\Controllers\VersionArchiveController;
use App\Http\Middleware\PageSession;
use App\Http\Middleware\ResolveComposerRepository;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
 * The public pages: what this registry publishes to somebody with no account
 * and no token. Nothing is published until an admin enables a page on a
 * package or a repository, and the root goes on redirecting to the panel's
 * login page until one is — see RepositoryPageController.
 *
 * Mounted twice for the same reason the Composer API is, and at the same
 * pair of prefixes: package names are unique per repository, so /p/acme/x
 * and /r/internal/p/acme/x are allowed to be different packages and must
 * never resolve to each other's. ResolveComposerRepository is the same
 * middleware, doing the same job for the same reason.
 *
 * Inside the `web` group, unlike the Composer endpoints: these are pages, a
 * browser is the client — but a session is something a visitor brings rather
 * than something every request is given. The HTML pages swap StartSession for
 * PageSession (see that class: resumed for a visitor holding a cookie, never
 * started for one holding none, so the anonymous page is CDN-cacheable), and
 * the rest answer with no session at all, like the protocol endpoints — a
 * badge or an image embedded in a README is fetched by clients that will
 * never send a cookie back, and the Set-Cookie was the one thing stopping
 * their `public` cache headers from working.
 *
 * Throttled because every one of them is anonymous and none is cheap — a page
 * renders markdown and a download moves an archive.
 */
$stateful = [StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class];

$pages = function () use ($stateful): void {
    Route::get('/', RepositoryPageController::class)
        ->withoutMiddleware($stateful)
        ->middleware(PageSession::class)
        ->name('repository');

    Route::get('/p/{vendor}/{package}', PackagePageController::class)
        // Greedy, as the metadata route is: a package name may contain dots.
        ->where('package', '[^/]+')
        ->withoutMiddleware($stateful)
        ->middleware(PageSession::class)
        ->name('package');

    // A Presentation Mode deck as plain text. @see PackagePageController::slides()
    Route::get('/p/{vendor}/{package}/slides.txt', [PackagePageController::class, 'slides'])
        ->where('package', '[^/]+')
        ->withoutMiddleware($stateful)
        ->name('slides');

    // An image from the package's repository, re-served by this registry.
    // Wildcard, because the path is whatever the README wrote — it may be
    // several segments deep — and the controller is where it is confined to
    // the repository. @see PackageAssetController
    Route::get('/p/{vendor}/{package}/asset/{path}', PackageAssetController::class)
        ->where('package', '[^/]+')
        ->where('path', '.*')
        ->withoutMiddleware($stateful)
        ->name('asset');

    // A README badge: version, downloads, license or php. @see PackageBadgeController
    Route::get('/p/{vendor}/{package}/badge/{kind}.svg', PackageBadgeController::class)
        ->where('package', '[^/]+')
        ->where('kind', '[a-z]+')
        ->withoutMiddleware($stateful)
        ->name('badge');

    // The archive a page's download button points at. No version segment
    // means the current release, which is the link worth pasting anywhere:
    // it goes on meaning "the latest" as releases come and go.
    Route::get('/p/{vendor}/{package}/download/{version?}', PackageArchiveController::class)
        ->where('package', '[^/]+')
        ->where('version', '[^/]+')
        ->withoutMiddleware($stateful)
        ->name('download');
};

Route::middleware(['throttle:pages', ResolveComposerRepository::class])
    ->name('pages.')
    ->group($pages);

Route::middleware(['throttle:pages', ResolveComposerRepository::class])
    ->prefix('r/{repositoryPath}')
    ->where(['repositoryPath' => '[a-z0-9-]+'])
    ->name('pages.repository.')
    ->group($pages);

// Where the pages get found. Both answer whether or not the sitemap is
// enabled — a 404 on robots.txt is read by some crawlers as permission to
// crawl everything. See SitemapController.
Route::get('/sitemap.xml', [SitemapController::class, 'sitemap'])
    ->withoutMiddleware($stateful)
    ->name('sitemap');
Route::get('/robots.txt', [SitemapController::class, 'robots'])
    ->withoutMiddleware($stateful)
    ->name('robots');

// The landing point for the password link `admin:create`, `user:add` and
// `user:reset-password` print. One opaque segment and no query string, so the
// URL a new admin is asked to open carries neither their address nor a token
// — see App\Auth\PasswordSetupLink for why that matters. Outside the panel's
// own /admin paths so it cannot race Filament's route registration.
Route::get('/password-setup/{payload}', PasswordSetupController::class)
    ->where('payload', '[A-Za-z0-9\-_]+')
    ->name('password-setup');

// The Composer v2 repository API is registered in routes/composer.php, outside
// this file and outside the `web` group with it — a cookieless client must not
// be given a session per request. See that file for the whole of why.

// Incoming provider deliveries, which sync a package as soon as a tag or
// branch moves. Both are unauthenticated by design and verify GitHub's
// signature instead; see docs/webhooks.md.
//
// Throttled because that signature is the whole of the authentication, and
// asking for one costs an HMAC over a body of the sender's choosing plus the
// lookup behind it — none of which requires holding the secret.
Route::middleware('throttle:webhooks')->group(function (): void {
    // The first is the GitHub App's own webhook, configured once on the app and
    // carrying events for every repository in every installation. The second is
    // the per-repository fallback, for packages whose source is not an installed
    // app — its signature is checked against that package's own secret.
    Route::post('/incoming/github', [GitHubWebhookController::class, 'app'])
        ->name('webhooks.github');
    Route::post('/incoming/github/{package}', [GitHubWebhookController::class, 'repository'])
        ->name('webhooks.github.package');

    // GitLab's per-repository leg. GitLab has no account-wide webhook to mirror
    // the GitHub App's, and it authenticates by replaying the hook's secret in a
    // header rather than signing the body.
    Route::post('/incoming/gitlab/{package}', [GitLabWebhookController::class, 'repository'])
        ->name('webhooks.gitlab.package');
});

// The payment merchant's webhook — Stripe's, or a future driver's, resolved
// by the path segment. Signature verification is the whole of the
// authentication here too, so it shares the webhook throttle's reasoning
// with its own limiter: these deliveries are rarer and each one costs a
// signature check plus a row.
Route::post('/billing/{merchant}/webhook', MerchantWebhookController::class)
    ->middleware('throttle:merchant-webhooks')
    ->name('webhooks.merchant');

// The commercial surface. Pricing is public like the package pages and on
// their throttle; registration exists only while public signup is switched
// on; and everything under /billing is the customer area — a signed-in
// surface deliberately outside /admin, because buying access must never
// grant a seat in the ops tooling.
Route::middleware('throttle:pages')->group(function (): void {
    Route::get('/pricing', [PricingController::class, 'index'])->name('pages.pricing');
    Route::get('/pricing/{plan:slug}', [PricingController::class, 'show'])->name('pages.pricing.plan');
    Route::get('/register', [RegisterController::class, 'show'])->name('billing.register');
});

Route::post('/register', [RegisterController::class, 'store'])
    ->middleware('throttle:registration')
    ->name('billing.register.store');

Route::get('/billing/verify/{user}', [RegisterController::class, 'verify'])
    ->middleware('throttle:pages')
    ->name('billing.verify');

Route::middleware('auth')->prefix('billing')->name('billing.')->group(function (): void {
    Route::get('/', [BillingController::class, 'index'])->name('index');
    Route::get('/portal', [BillingController::class, 'portal'])->name('portal');
    Route::get('/welcome', WelcomeController::class)->name('welcome');
    Route::post('/verify/resend', [RegisterController::class, 'resend'])->name('verify.resend');
    Route::post('/checkout/{price}', [CheckoutController::class, 'store'])->name('checkout');
    Route::post('/subscriptions/{subscription}/tokens', [SubscriptionTokenController::class, 'store'])->name('tokens.store');
    Route::delete('/tokens/{token}', [SubscriptionTokenController::class, 'destroy'])->name('tokens.destroy');
});

// The SSO round trip for runtime-configured login providers. The login page
// renders one button per active authentication source; the callback signs
// the resolved user into the Filament panel.
//
// Throttled because the callback dials the identity provider: without a
// ceiling, anyone who can reach /auth/* can make this app generate outbound
// requests at whatever rate they like.
Route::middleware('throttle:sso')->group(function (): void {
    Route::get('/auth/{source}/redirect', [SsoController::class, 'redirect'])
        ->name('sso.redirect');
    Route::get('/auth/{source}/callback', [SsoController::class, 'callback'])
        ->name('sso.callback');
});

// Download statistics as a CSV, streamed. A plain route rather than something
// the panel action returns, because Livewire delivers a file by base64-encoding
// it into its response — which would hold the whole of the fastest-growing
// table in the schema in memory. Outside /admin so it cannot race Filament's
// route registration; scoped to the signed-in admin's own grants.
Route::get('/exports/downloads', DownloadExportController::class)
    ->middleware('auth')
    ->name('exports.downloads');

// A CycloneDX bill of materials, streamed for the same reason: a component per
// package version is a document nobody should be assembling in memory. Scoped
// to the signed-in admin's own grants; `?package=` narrows it to one package.
Route::get('/exports/sbom', SbomExportController::class)
    ->middleware('auth')
    ->name('exports.sbom');

// The stored zip for one package version, for an admin who needs the artifact
// itself rather than what the panel says about it. Scoped to the signed-in
// admin's own grants, and outside /admin for the same reason the exports are.
Route::get('/downloads/versions/{version}', VersionArchiveController::class)
    ->middleware('auth')
    ->name('downloads.version');

// The GitHub App install handshake for connecting a source. Both legs are
// admin-only: the callback attaches an installation to a source, so it must
// never be reachable by an anonymous request. Register the app's "Setup URL"
// as <this-app's-url>/sources/github/callback.
Route::middleware('auth')->group(function () {
    Route::get('/sources/github/callback', [SourceConnectionController::class, 'callback'])
        ->name('sources.github.callback');
    // Connecting an account that has no source yet; the source is created from
    // the installation GitHub hands back.
    Route::get('/sources/connect', [SourceConnectionController::class, 'connectNew'])
        ->name('sources.connect.new');
    Route::get('/sources/{source}/connect', [SourceConnectionController::class, 'connect'])
        ->name('sources.connect');

    // Registering the app itself from a manifest. The panel page sends the
    // admin to the first, which posts the manifest to GitHub; GitHub creates
    // the app and returns them to the second, the manifest's redirect URL.
    Route::get('/sources/github-app/manifest', [GitHubAppRegistrationController::class, 'manifest'])
        ->name('github-app.manifest');
    Route::get('/sources/github-app/registered', [GitHubAppRegistrationController::class, 'registered'])
        ->name('github-app.registered');
});
