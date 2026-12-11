import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../features/account/presentation/account_screen.dart';
import '../../features/account/presentation/order_details_screen.dart';
import '../../features/account/presentation/orders_screen.dart';
import '../../features/account/presentation/profile_screen.dart';
import '../../features/account/presentation/ticket_details_screen.dart';
import '../../features/account/presentation/tickets_screen.dart';
import '../../features/auth/application/auth_controller.dart';
import '../../features/auth/data/auth_models.dart';
import '../../features/auth/presentation/code_verify_screen.dart';
import '../../features/auth/presentation/forgot_password_screen.dart';
import '../../features/auth/presentation/login_screen.dart';
import '../../features/auth/presentation/register_screen.dart';
import '../../features/events/presentation/event_details_screen.dart';
import '../../features/events/presentation/events_screen.dart';
import '../../features/events/presentation/home_screen.dart';
import '../../features/checkout/presentation/checkout_screen.dart';
import '../../features/checkout/presentation/payment_screen.dart';
import '../../features/notifications/notification_settings_screen.dart';
import '../../features/placeholders/coming_soon_screen.dart';
import '../../features/splash/splash_screen.dart';
import '../../features/staff/presentation/staff_dashboard_screen.dart';
import '../../features/staff/presentation/staff_home_screen.dart';
import '../../features/staff/presentation/staff_scanner_screen.dart';
import 'app_shell.dart';

abstract final class Routes {
  static const splash = '/splash';
  static const home = '/';
  static const events = '/events';
  static String event(String slug) => '/events/${Uri.encodeComponent(slug)}';
  static const tickets = '/tickets';
  static String ticket(String id) => '/tickets/$id';
  static const account = '/account';
  static const orders = '/account/orders';
  static String order(String number) => '/account/orders/${Uri.encodeComponent(number)}';
  static const login = '/login';
  static const register = '/register';
  static const verify = '/verify';
  static const forgotPassword = '/forgot-password';
  static String checkout(String slug) => '/checkout/${Uri.encodeComponent(slug)}';
  /// The payment screen. To open the payment page straight away pass `extra: const StartPayment()` — an in-app
  /// signal only, so a link from outside the app (deep link) can never start a payment by itself.
  static String pay(String orderNumber) => '/pay/${Uri.encodeComponent(orderNumber)}';
  static const notifications = '/notifications';
  static const profile = '/account/profile';
  /// Event-staff scanner (sign-in and event choice). Not reachable by deep link.
  static const staff = '/staff';
  static String staffScan(int eventId) => '/staff/events/$eventId/scan';
  static String staffDashboard(int eventId) => '/staff/events/$eventId';
}

/// GoRouter `extra` from the scanner to its dashboard.
class FromScanner {
  const FromScanner();
}

/// Passed as GoRouter `extra` by in-app buttons that should open the payment page immediately.
class StartPayment {
  const StartPayment();
}

/// The app's root navigator (sheets and dialogs that must sit above every route, e.g. the demo payment sheet).
final rootNavigatorKey = GlobalKey<NavigatorState>(debugLabel: 'root');

/// Maps public website links (Android App Links / iOS Universal Links on tkthouse.com, and the
/// `tkthouse://open/...` scheme) to in-app routes. Only path segments are used: query strings and fragments from
/// outside are dropped, and every segment is re-encoded, so a link cannot smuggle a token, a payment flag or a
/// foreign host into the app. Unknown paths fall through to the normal "not found" screen.
String? deepLinkTarget(Uri uri) {
  final seg = uri.pathSegments.where((s) => s.isNotEmpty).toList();
  if (seg.isEmpty || seg.first != 'app') return null;
  final rest = seg.sublist(1);
  bool safe(String s) => s.length <= 120 && RegExp(r'^[A-Za-z0-9._-]+$').hasMatch(s);
  switch (rest) {
    case ['orders', final n] when safe(n):
      return Routes.order(n);
    case ['orders', final n, 'payment'] when safe(n):
      return Routes.pay(n);
    case ['orders']:
      return Routes.orders;
    case ['tickets']:
      return Routes.tickets;
    case ['tickets', final id] when safe(id):
      return Routes.ticket(id);
    case ['events', final slug] when safe(slug):
      return Routes.event(slug);
    default:
      return Routes.home;
  }
}

/// Paths that need a signed-in customer. The tab roots (/tickets, /account) handle the signed-out state themselves.
bool _requiresAuth(String path) =>
    path.startsWith('/account/orders') || path == Routes.profile || path.startsWith('/pay/') || (path.startsWith('/tickets/') && path.length > '/tickets/'.length);

/// Only in-app paths are accepted as a return location (never another host or a scheme-relative URL).
String? safeReturnLocation(String? from) => from != null && from.startsWith('/') && !from.startsWith('//') && from != Routes.splash ? from : null;

/// After a successful sign-in: continue to the requested in-app page, or the account tab. Needed because the sign-in
/// screens are usually *pushed* on top of a tab, and router redirects do not apply to pushed pages.
void continueAfterSignIn(BuildContext context, String? from) => GoRouter.of(context).go(safeReturnLocation(from) ?? Routes.account);

/// Re-runs redirects whenever the auth state changes.
class _AuthListenable extends ChangeNotifier {
  _AuthListenable(Ref ref) {
    ref.listen<AuthState>(authControllerProvider, (_, _) => notifyListeners());
  }
}

final routerProvider = Provider<GoRouter>((ref) {
  final refresh = _AuthListenable(ref);
  ref.onDispose(refresh.dispose);

  return GoRouter(
    navigatorKey: rootNavigatorKey,
    initialLocation: Routes.splash,
    refreshListenable: refresh,
    debugLogDiagnostics: false,
    redirect: (context, state) {
      final auth = ref.read(authControllerProvider);
      final path = state.uri.path;

      // Website links (/app/...) are translated first; the target then goes through the normal sign-in checks.
      final linked = deepLinkTarget(state.uri);
      if (linked != null) return linked;

      // While the stored session is checked, park on the splash and remember the requested location (deep links).
      if (auth is AuthUnknown) {
        return path == Routes.splash ? null : Uri(path: Routes.splash, queryParameters: {'from': state.uri.toString()}).toString();
      }
      if (path == Routes.splash) return safeReturnLocation(state.uri.queryParameters['from']) ?? Routes.home;

      final signedIn = auth is AuthSignedIn;
      if (!signedIn && _requiresAuth(path)) {
        return Uri(path: Routes.login, queryParameters: {'from': state.uri.toString()}).toString();
      }
      if (signedIn && (path == Routes.login || path == Routes.register || path == Routes.verify)) {
        return safeReturnLocation(state.uri.queryParameters['from']) ?? Routes.account;
      }
      return null;
    },
    routes: [
      GoRoute(path: Routes.splash, builder: (_, _) => const SplashScreen()),
      StatefulShellRoute.indexedStack(
        builder: (context, state, shell) => AppShell(shell: shell),
        branches: [
          StatefulShellBranch(routes: [GoRoute(path: Routes.home, builder: (_, _) => const HomeScreen())]),
          StatefulShellBranch(routes: [
            GoRoute(
              path: Routes.events,
              builder: (_, _) => const EventsScreen(),
              routes: [GoRoute(path: ':slug', builder: (_, s) => EventDetailsScreen(slug: s.pathParameters['slug']!))],
            ),
          ]),
          StatefulShellBranch(routes: [
            GoRoute(
              path: Routes.tickets,
              builder: (_, _) => const TicketsScreen(),
              routes: [GoRoute(path: ':id', builder: (_, s) => TicketDetailsScreen(ticketId: s.pathParameters['id']!))],
            ),
          ]),
          StatefulShellBranch(routes: [
            GoRoute(
              path: Routes.account,
              builder: (_, _) => const AccountScreen(),
              routes: [
                GoRoute(path: 'profile', builder: (_, _) => const ProfileScreen()),
                GoRoute(
                  path: 'orders',
                  builder: (_, _) => const OrdersScreen(),
                  routes: [GoRoute(path: ':number', builder: (_, s) => OrderDetailsScreen(orderNumber: s.pathParameters['number']!))],
                ),
              ],
            ),
          ]),
        ],
      ),
      GoRoute(path: Routes.login, builder: (_, s) => LoginScreen(from: s.uri.queryParameters['from'])),
      GoRoute(path: Routes.register, builder: (_, s) => RegisterScreen(from: s.uri.queryParameters['from'])),
      GoRoute(
        path: Routes.verify,
        builder: (_, s) {
          final args = s.extra;
          if (args is! CodeVerifyArgs) return const LoginScreen();
          return CodeVerifyScreen(args: args);
        },
      ),
      GoRoute(path: Routes.forgotPassword, builder: (_, _) => const ForgotPasswordScreen()),
      // Booking (Phase 2). Guests may start it; the e-mail code inside the flow signs them in before an order is placed.
      GoRoute(path: '/checkout/:slug', builder: (_, s) => CheckoutScreen(slug: s.pathParameters['slug']!)),
      GoRoute(
        path: '/pay/:number',
        builder: (_, s) => PaymentScreen(orderNumber: s.pathParameters['number']!, start: s.extra is StartPayment),
      ),
      GoRoute(path: Routes.notifications, builder: (_, _) => const NotificationSettingsScreen()),
      // Event staff. Separate session and token from the customer's; every right is checked by the server.
      GoRoute(
        path: Routes.staff,
        builder: (_, _) => const StaffHomeScreen(),
        routes: [
          GoRoute(
            path: 'events/:id',
            builder: (_, s) => StaffDashboardScreen(eventId: int.tryParse(s.pathParameters['id']!) ?? -1, fromScanner: s.extra is FromScanner),
            routes: [GoRoute(path: 'scan', builder: (_, s) => StaffScannerScreen(eventId: int.tryParse(s.pathParameters['id']!) ?? -1))],
          ),
        ],
      ),
    ],
    errorBuilder: (context, state) => const ComingSoonScreen.notFound(),
  );
});

/// Arguments for the e-mail code screen (sign-in code or registration code).
class CodeVerifyArgs {
  const CodeVerifyArgs({required this.challenge, required this.purpose, this.from});

  final CodeChallenge challenge;
  final CodePurpose purpose;
  final String? from;
}

enum CodePurpose { login, register }
