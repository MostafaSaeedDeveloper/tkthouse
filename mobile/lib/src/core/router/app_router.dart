import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../features/account/presentation/account_screen.dart';
import '../../features/account/presentation/order_details_screen.dart';
import '../../features/account/presentation/orders_screen.dart';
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
import '../../features/placeholders/coming_soon_screen.dart';
import '../../features/splash/splash_screen.dart';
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
  static String pay(String orderNumber, {bool start = false}) =>
      Uri(path: '/pay/${Uri.encodeComponent(orderNumber)}', queryParameters: start ? {'start': '1'} : null).toString();
  static const notifications = '/notifications';
}

/// Paths that need a signed-in customer. The tab roots (/tickets, /account) handle the signed-out state themselves.
bool _requiresAuth(String path) =>
    path.startsWith('/account/orders') || path.startsWith('/pay/') || (path.startsWith('/tickets/') && path.length > '/tickets/'.length);

/// Only in-app paths are accepted as a return location (never another host or a scheme-relative URL).
String? _safeFrom(String? from) => from != null && from.startsWith('/') && !from.startsWith('//') && from != Routes.splash ? from : null;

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
    initialLocation: Routes.splash,
    refreshListenable: refresh,
    debugLogDiagnostics: false,
    redirect: (context, state) {
      final auth = ref.read(authControllerProvider);
      final path = state.uri.path;

      // While the stored session is checked, park on the splash and remember the requested location (deep links).
      if (auth is AuthUnknown) {
        return path == Routes.splash ? null : Uri(path: Routes.splash, queryParameters: {'from': state.uri.toString()}).toString();
      }
      if (path == Routes.splash) return _safeFrom(state.uri.queryParameters['from']) ?? Routes.home;

      final signedIn = auth is AuthSignedIn;
      if (!signedIn && _requiresAuth(path)) {
        return Uri(path: Routes.login, queryParameters: {'from': state.uri.toString()}).toString();
      }
      if (signedIn && (path == Routes.login || path == Routes.register || path == Routes.verify)) {
        return _safeFrom(state.uri.queryParameters['from']) ?? Routes.account;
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
        builder: (_, s) => PaymentScreen(orderNumber: s.pathParameters['number']!, start: s.uri.queryParameters['start'] == '1'),
      ),
      GoRoute(path: Routes.notifications, builder: (_, _) => const ComingSoonScreen.notifications()),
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
