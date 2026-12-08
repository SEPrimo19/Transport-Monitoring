<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdminActivityController;
use App\Http\Controllers\DriverPerformanceController;
use App\Http\Controllers\DriverProfileController;
use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\CommunityReportController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DriverController;
use App\Http\Controllers\FareFixedFareController;
use App\Http\Controllers\FareScheduleController;
use App\Http\Controllers\RoutePlaceController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\OperationsController;
use App\Http\Controllers\OrgAdminController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrgProfileController;
use App\Http\Controllers\ComplaintReportController;
use App\Http\Controllers\FleetReportController;
use App\Http\Controllers\ReportCenterController;
use App\Http\Controllers\SummaryReportController;
use App\Http\Controllers\TripReportController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RouteController;
use App\Http\Controllers\RouteGeometryController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\TerminalController;
use App\Http\Controllers\TripController;
use App\Http\Controllers\TripScheduleController;
use App\Http\Controllers\VehicleController;
use Illuminate\Support\Facades\Route;

// Public pages: the landing page replaces the old redirect to /dashboard, so a first
// visit explains the project instead of dropping the visitor on a sign-in form.
// Controller actions, not closures: `php artisan route:cache` cannot serialize a
// Closure action — one closure here disables route caching for the whole application.
Route::get('/', [LandingController::class, 'index'])->name('home');
Route::get('/privacy', [LandingController::class, 'privacy'])->name('privacy');

// Guest auth — Supabase GoTrue password grant → access token in the session.
Route::get('/login', [AuthController::class, 'show'])->name('login');
Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:8,1') // slow brute-force / credential-stuffing (8/min per IP)
    ->name('login.attempt');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
// Opening /logout as a plain link (bookmark, typed URL, stale tab) used to show a bare
// "405 Method Not Allowed". Redirect to sign-in instead. It deliberately does NOT sign
// the user out: a GET that ends the session could be triggered by any link or image tag.
Route::get('/logout', [AuthController::class, 'logoutRedirect']);

// Everything below requires an authenticated, active org_admin / super_admin.
// The middleware verifies the session/bearer token and fills AdminContext.
Route::middleware('supabase.admin')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // ── Tenant data: org_admin ONLY, super_admin deliberately excluded ──────────
    // A platform admin manages cooperatives, not what happens inside them. Passenger
    // reports name drivers and carry photo or video evidence; driver records hold licence
    // and phone numbers; trips are location history about identifiable people. None of
    // that was collected so a platform operator could read it.
    //
    // The gate is on the ROUTES, not just the sidebar. Hiding a link while the URL still
    // answers is decoration, not access control.
    Route::middleware('tenant.admin')->group(function () {
        Route::get('/operations', [OperationsController::class, 'index'])->name('operations.index');
        Route::get('/operations/data', [OperationsController::class, 'data'])->name('operations.data');
        Route::resource('vehicles', VehicleController::class)->except(['show']);
        Route::resource('drivers', DriverController::class)->except(['show']);
        Route::get('drivers/{driver}', [DriverProfileController::class, 'show'])->whereUuid('driver')->name('drivers.show');
        // Create a driver login outright (no self-registration) and reset a
        // driver's password — both proxy the driver-account Supabase Edge
        // Function. Kept off the drivers resource's own verbs/URIs. Throttled like
        // account.update below: each is a privileged write against GoTrue, and
        // unmetered would let a session holder hammer the Edge Function.
        Route::post('drivers/login', [DriverController::class, 'storeLogin'])
            ->middleware('throttle:6,1')
            ->name('drivers.login.store');
        Route::put('drivers/{driver}/reset-password', [DriverController::class, 'resetPassword'])
            ->middleware('throttle:6,1')
            ->name('drivers.reset-password');
        Route::resource('terminals', TerminalController::class)->except(['show']);
        Route::resource('routes', RouteController::class)->except(['show']);
        // Polyline map editor for a route (org-scoped via the {route} binding).
        Route::get('routes/{route}/geometry', [RouteGeometryController::class, 'edit'])->name('routes.geometry.edit');
        Route::put('routes/{route}/geometry', [RouteGeometryController::class, 'update'])->name('routes.geometry.update');
        Route::delete('routes/{route}/geometry', [RouteGeometryController::class, 'destroy'])->name('routes.geometry.destroy');
        // Places along a route (barangays, villages, terminals) with their distance along the polyline.
        Route::get('routes/{route}/places', [RoutePlaceController::class, 'index'])->whereUuid('route')->name('places.index');
        Route::post('routes/{route}/places', [RoutePlaceController::class, 'store'])->whereUuid('route')->name('places.store');
        Route::post('routes/{route}/places/recompute', [RoutePlaceController::class, 'recompute'])->whereUuid('route')->name('places.recompute');
        Route::post('routes/{route}/places/terminals', [RoutePlaceController::class, 'terminals'])->whereUuid('route')->name('places.terminals');
        Route::post('routes/{route}/places/suggest', [RoutePlaceController::class, 'suggest'])->whereUuid('route')->name('places.suggest');
        Route::post('routes/{route}/places/import', [RoutePlaceController::class, 'import'])->whereUuid('route')->name('places.import');
        Route::post('routes/{route}/places/reverse', [RoutePlaceController::class, 'reverse'])->whereUuid('route')->name('places.reverse');
        Route::put('routes/{route}/places/{place}', [RoutePlaceController::class, 'update'])->whereUuid(['route', 'place'])->name('places.update');
        Route::post('routes/{route}/places/{place}/visibility', [RoutePlaceController::class, 'visibility'])->whereUuid(['route', 'place'])->name('places.visibility');
        Route::delete('routes/{route}/places/{place}', [RoutePlaceController::class, 'destroy'])->whereUuid(['route', 'place'])->name('places.destroy');
        Route::resource('schedules', TripScheduleController::class)->except(['show']);
        Route::resource('assignments', AssignmentController::class)->except(['show']);
        Route::resource('trips', TripController::class)->only(['index', 'show']);
        Route::resource('reports', ReportController::class)->only(['index', 'show', 'update']);

        // Official community (ground) posts for the admin's OWN organization. Tenant tier only.
        Route::get('community-reports/create', [CommunityReportController::class, 'create'])->name('community-reports.create');
        Route::post('community-reports', [CommunityReportController::class, 'store'])->name('community-reports.store');

        // Fares: this organization's own fare schedules and fixed fares. org_admin only; the controllers
        // also refuse a row of another organization (404) and the reference scope.
        Route::get('fares', [FareScheduleController::class, 'index'])->name('fares.index');
        Route::get('fares/create', [FareScheduleController::class, 'create'])->name('fares.create');
        Route::post('fares', [FareScheduleController::class, 'store'])->name('fares.store');
        Route::get('fares/{fare}/edit', [FareScheduleController::class, 'edit'])->whereUuid('fare')->name('fares.edit');
        Route::put('fares/{fare}', [FareScheduleController::class, 'update'])->whereUuid('fare')->name('fares.update');
        Route::post('fares/{fare}/end', [FareScheduleController::class, 'end'])->whereUuid('fare')->name('fares.end');
        Route::get('fares/fixed/create', [FareFixedFareController::class, 'create'])->name('fares.fixed.create');
        Route::post('fares/fixed', [FareFixedFareController::class, 'store'])->name('fares.fixed.store');
        Route::get('fares/fixed/{fixed}/edit', [FareFixedFareController::class, 'edit'])->whereUuid('fixed')->name('fares.fixed.edit');
        Route::put('fares/fixed/{fixed}', [FareFixedFareController::class, 'update'])->whereUuid('fixed')->name('fares.fixed.update');
        Route::delete('fares/fixed/{fixed}', [FareFixedFareController::class, 'destroy'])->whereUuid('fixed')->name('fares.fixed.destroy');

        // One box over all eight tenant screens. INSIDE this group on purpose: it reads
        // every tenant table at once, so it belongs behind the same gate as the screens
        // it searches -- a super_admin must not reach it, for the reason stated above.
        Route::get('search', [SearchController::class, 'index'])->name('search');

        // Per-driver performance. HR data about named people, so it sits behind the same gate
        // as the rest of the tenant data and a super_admin never reaches it.
        Route::get('analytics/drivers', [DriverPerformanceController::class, 'index'])->name('analytics.drivers.index');
        Route::get('report-center', [ReportCenterController::class, 'index'])->name('report-center.index');
        Route::get('report-center/trips', [TripReportController::class, 'report'])->name('report-center.trips');
        Route::get('report-center/trips/export', [TripReportController::class, 'export'])->name('report-center.trips.export');
        Route::get('report-center/complaints', [ComplaintReportController::class, 'report'])->name('report-center.complaints');
        Route::get('report-center/complaints/export', [ComplaintReportController::class, 'export'])->name('report-center.complaints.export');
        Route::get('report-center/fleet', [FleetReportController::class, 'report'])->name('report-center.fleet');
        Route::get('report-center/fleet/export', [FleetReportController::class, 'export'])->name('report-center.fleet.export');
        Route::get('report-center/summary', [SummaryReportController::class, 'report'])->name('report-center.summary');
        Route::get('report-center/summary/export', [SummaryReportController::class, 'export'])->name('report-center.summary.export');
        Route::get('report-center/drivers', [DriverPerformanceController::class, 'report'])->name('report-center.drivers');
        // export BEFORE {driver}: registered after it, the word export would be looked up as a driver id.
        Route::get('analytics/drivers/export', [DriverPerformanceController::class, 'export'])->name('analytics.drivers.export');
        Route::get('analytics/drivers/{driver}', [DriverPerformanceController::class, 'show'])->whereUuid('driver')->name('analytics.drivers.show');

        // Polled by the header bell so a new passenger report shows up without a refresh.
        // Inside the tenant gate: the count itself is about one cooperative's reports.
        Route::get('notifications/pending', [NotificationController::class, 'pending'])
            ->name('notifications.pending');
    }); // end tenant.admin

    // Remove a community post. Both tiers: an org_admin reaches only their own organization's official
    // posts (the model's organization scope answers 404 for anything else), a super_admin any post.
    Route::delete('community-reports/{report}', [CommunityReportController::class, 'destroy'])
        ->whereUuid('report')->name('community-reports.destroy');

    // Account-administration history. Deliberately in NEITHER tier group: both roles may
    // open it and the SCOPE differs rather than the access -- an org_admin reads their own
    // cooperative's events, a super_admin reads platform-tier ones only. Enforced by
    // AccountAdminEvent::scopeVisibleTo, because this app connects as the database owner
    // and so bypasses the RLS policy in migration 037.
    Route::get('activity', [AdminActivityController::class, 'index'])->name('activity.index');

    // Self-service for the signed-in admin (both tiers): change display name / password.
    Route::get('account', [AccountController::class, 'edit'])->name('account.edit');
    // Throttled: this re-authenticates against GoTrue with a password grant, so an
    // unmetered endpoint is a credential-verification oracle for anyone who already
    // holds a session (audit L-9). POST /login is already throttled at 8,1.
    Route::put('account', [AccountController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('account.update');

    // A cooperative's own profile, branding and data-retention setting. org_admin
    // edits ITS OWN org (id comes from AdminContext, never the request); a
    // super_admin manages every org through the Organizations screens instead.
    Route::middleware('tenant.admin')->group(function () {
        Route::get('organization', [OrgProfileController::class, 'edit'])->name('organization.edit');
        Route::put('organization', [OrgProfileController::class, 'update'])->name('organization.update');
    });

    // Platform tier — super_admin ONLY. Tenants are never deleted (suspend instead).
    Route::middleware('super.admin')->group(function () {
        // Community (ground) report moderation. The page never shows who posted; block/unblock act on
        // the hidden author of the chosen post.
        Route::get('community-reports', [CommunityReportController::class, 'index'])->name('community-reports.index');
        Route::post('community-reports/{report}/clear-flags', [CommunityReportController::class, 'clearFlags'])
            ->whereUuid('report')->name('community-reports.clear-flags');
        Route::post('community-reports/{report}/block', [CommunityReportController::class, 'block'])
            ->whereUuid('report')->name('community-reports.block');
        Route::post('community-reports/{report}/unblock', [CommunityReportController::class, 'unblock'])
            ->whereUuid('report')->name('community-reports.unblock');

        // Fare schedules, platform tier: the REFERENCE scope (organization null, never confirmed) and any
        // organization's schedules, including entering one on an organization's behalf.
        Route::get('platform-fares', [FareScheduleController::class, 'index'])->name('platform-fares.index');
        Route::get('platform-fares/create', [FareScheduleController::class, 'create'])->name('platform-fares.create');
        Route::post('platform-fares', [FareScheduleController::class, 'store'])->name('platform-fares.store');
        Route::get('platform-fares/{fare}/edit', [FareScheduleController::class, 'edit'])->whereUuid('fare')->name('platform-fares.edit');
        Route::put('platform-fares/{fare}', [FareScheduleController::class, 'update'])->whereUuid('fare')->name('platform-fares.update');
        Route::post('platform-fares/{fare}/end', [FareScheduleController::class, 'end'])->whereUuid('fare')->name('platform-fares.end');

        Route::resource('organizations', OrganizationController::class)
            ->only(['index', 'create', 'store', 'edit', 'update']);

        // One-flow onboarding: create a tenant + promote its first org_admin.
        Route::get('onboarding', [OnboardingController::class, 'create'])->name('onboarding.create');
        Route::post('onboarding', [OnboardingController::class, 'store'])->name('onboarding.store');

        // Promote a passenger to org_admin of a tenant / demote back to passenger.
        Route::get('org-admins', [OrgAdminController::class, 'index'])->name('org-admins.index');
        Route::get('org-admins/create', [OrgAdminController::class, 'create'])->name('org-admins.create');
        Route::post('org-admins', [OrgAdminController::class, 'store'])->name('org-admins.store');
        Route::delete('org-admins/{profile}', [OrgAdminController::class, 'destroy'])->name('org-admins.destroy');
        // Create an org-admin login outright (no passenger self-registration required)
        // and reset one's password — both proxy the driver-account Supabase Edge
        // Function's create_org_admin / reset_org_admin_password actions, mirroring
        // drivers.login.store / drivers.reset-password above. Kept off the org-admins
        // resource's own verbs/URIs and throttled the same way: each is a privileged
        // write against GoTrue.
        Route::post('org-admins/login', [OrgAdminController::class, 'storeLogin'])
            ->middleware('throttle:6,1')
            ->name('org-admins.login.store');
        Route::put('org-admins/{profile}/reset-password', [OrgAdminController::class, 'resetPassword'])
            ->middleware('throttle:6,1')
            ->name('org-admins.reset-password');
    });
});
