<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminPanelAccess
{
    private const ADMIN_ROLES = [
        'admin',
        'event_manager',
        'ticket_manager',
        'support',
        'scanner',
        'super_admin',
        'super admin',
    ];

    private const ADMIN_PERMISSIONS = [
        'dashboard.view',
        'users.view',
        'users.create',
        'users.update',
        'users.delete',
        'scanners.view',
        'roles.view',
        'roles.create',
        'roles.update',
        'roles.delete',
        'permissions.view',
        'permissions.create',
        'permissions.update',
        'permissions.delete',
        'events.view',
        'accommodation.view', // stay staff (front desk) reach the dashboard with these alone
        'accommodation.manage',
        'accommodation.operate',
        'accommodation.cutover',
        'events.create',
        'events.update',
        'events.delete',
        'events.publish',
        'events.mark-sold-out',
        'tickets.view',
        'tickets.create',
        'tickets.update',
        'tickets.delete',
        'guest-list.view',
        'guest-list.create',
        'affiliates.view',
        'affiliates.create',
        'scanner.access',
        'fees.create',
        'fees.update',
        'fees.delete',
        'event-images.create',
        'event-images.update',
        'event-images.delete',
        'orders.view',
        'orders.create',
        'orders.update',
        'update_status',
        'orders.delete',
        'orders.deleted.view',
        'orders.restore',
        'reports.view',
        'settings.view',
        'settings.update',
        'settings.orders',
        'payments.transactions.view',
        'payments.refunds.view',
        'payments.accounts.view',
        'payments.webhooks.view',
        'settings.integrations.view',
        'settings.integrations.manage',
        'settings.integrations.test',
        'settings.security.view',
        'payment-methods.view',
        'payment-methods.create',
        'payment-methods.update',
        'payment-methods.delete',
        'promo-codes.view',
        'promo-codes.create',
        'promo-codes.update',
        'promo-codes.delete',
        'attendees.view',
        'attendees.export',
        'activity-logs.view',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $hasAdminRole = $user && method_exists($user, 'hasAnyRole') && $user->hasAnyRole(self::ADMIN_ROLES);
        $hasAdminPermission = $user && method_exists($user, 'hasAnyPermission') && $user->hasAnyPermission(self::ADMIN_PERMISSIONS);

        if (! $user || (! $hasAdminRole && ! $hasAdminPermission)) {
            abort(403, 'You are not authorized to access the admin dashboard.');
        }

        return $next($request);
    }
}
