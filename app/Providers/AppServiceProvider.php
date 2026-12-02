<?php

namespace App\Providers;

use App\Models\Organization;
use App\Support\AdminContext;
use App\Support\PendingReportFeed;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One AdminContext per request; filled by AuthenticateSupabaseAdmin.
        $this->app->scoped(AdminContext::class, fn () => new AdminContext);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The default pagination view is written for Tailwind, which this console does not load, so
        // its arrow icons render at full size. The console is Bootstrap throughout: say so once here
        // rather than asking for the Bootstrap view at every links() call.
        Paginator::useBootstrapFive();

        // Every generated URL is https in production. Without this the app will
        // happily emit http:// links behind a TLS-terminating proxy, and the HSTS
        // header in SecurityHeaders is only sent on an ALREADY-secure request — so
        // the one request HSTS exists to protect, the first plaintext one, got
        // neither a redirect nor the header. Scoped to production so local http
        // development is unaffected.
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // Share the signed-in admin with every view. We share the (empty) scoped
        // instance now; the auth middleware fills that SAME object before any view
        // renders, so `$ctx` is populated by render time — and it reaches nested
        // Blade sections (unlike view composers), so screens can rely on it.
        View::share('ctx', $this->app->make(AdminContext::class));

        // Resolve the tenant's name, brand colour and logo for the shell chrome.
        // Runs once per render of any view that extends layouts.app; no
        // per-controller wiring.
        View::composer('layouts.app', function ($view): void {
            $ctx = $this->app->make(AdminContext::class);

            // Cached: this is chrome (name, colour, logo) on every single page, and the
            // database is ~400 ms away. An org profile changes about never, and
            // OrgProfileController::update() forgets this key the moment it does, so a
            // rebrand still lands on the next request rather than 60 s later.
            $org = $ctx->organizationId
                ? Cache::remember(
                    self::orgChromeCacheKey($ctx->organizationId),
                    now()->addMinutes(10),
                    fn () => Organization::find($ctx->organizationId)
                )
                : null;

            // Sidebar identity is per-TENANT: an org_admin sees its own org name +
            // logo; a super_admin has no single org, so it reads "Super Admin" with
            // a platform mark (no org logo).
            $isSuper = $ctx->isSuperAdmin();
            $label = $isSuper ? 'Super Admin' : ($org?->name ?: config('app.name', 'Samar Go Admin'));

            // Two-letter monogram fallback when there's no logo image.
            $initials = collect(preg_split('/\s+/', trim($label)) ?: [])
                ->filter()
                ->take(2)
                ->map(fn ($w) => mb_substr($w, 0, 1))
                ->implode('');

            $view->with('orgName', $org?->name);
            $view->with('brandColor', $org && $org->primary_color ? $org->primary_color : '#0d6efd');
            $view->with('brandLabel', $label);
            $view->with('brandMark', mb_strtoupper($initials ?: 'A'));
            // A super_admin has no org, so there is no tenant logo to show -- but a bare
            // "SA" monogram made the one cross-tenant role the only one without a mark.
            // It gets the PLATFORM icon (the same image as the browser tab), never a
            // tenant's: wearing one cooperative's branding while overseeing all of them
            // would say the wrong thing, and would be actively confusing on a screen
            // that lists every organization.
            $view->with('orgLogoUrl', $isSuper
                ? asset('images/favicon-192.png')
                : ($org?->logo_url ?: null));

            // Notification bell: passenger reports still awaiting triage. Reports are
            // the only event admins must ACT on that arrives from outside the console,
            // so an unattended one is the thing worth surfacing on every screen.
            //
            // This is FIRST PAINT only. The layout then polls
            // NotificationController@pending — which reads the same PendingReportFeed —
            // so the bell stays current without a page refresh. Both paths must keep
            // sharing that class or the two can drift apart.
            //
            // Guarded on isOrgAdmin(), NOT isAdmin(). PendingReportFeed::fetch() relies on
            // OrganizationScope to narrow it to one tenant; for a super_admin that scope
            // applies no filter at all, so isAdmin() (true for both tiers) would run a
            // needless cross-org reports query on every page a platform admin loads, and
            // leave every cooperative's report ids/categories/plates/route names sitting in
            // a shared view variable one Blade edit away from being rendered. A super_admin
            // gets the empty feed instead — don't widen this back for symmetry.
            $view->with('notifications', $ctx->isOrgAdmin()
                ? $this->app->make(PendingReportFeed::class)->payload()
                : ['count' => 0, 'items' => []]);
        });
    }

    /**
     * Cache key for a tenant's shell chrome. Call
     * `Cache::forget(AppServiceProvider::orgChromeCacheKey($id))` after any write that
     * changes an org's name, colour or logo, or the sidebar will show the old branding
     * until the entry lapses.
     */
    public static function orgChromeCacheKey(string $organizationId): string
    {
        return 'org_chrome:'.$organizationId;
    }
}
