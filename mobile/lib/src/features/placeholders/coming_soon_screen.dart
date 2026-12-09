import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../l10n/generated/app_localizations.dart';
import '../../core/theme/tkt_tokens.dart';
import '../../ui/buttons.dart';
import '../../ui/states.dart';
import '../../ui/status_badge.dart';

enum _Kind { checkout, notifications, notFound }

/// Clearly-marked placeholder for features scheduled after Phase 1. It never simulates a booking, a payment or a
/// delivered notification.
class ComingSoonScreen extends StatelessWidget {
  const ComingSoonScreen.checkout({super.key, required String this.slug}) : _kind = _Kind.checkout;
  const ComingSoonScreen.notifications({super.key})
      : _kind = _Kind.notifications,
        slug = null;
  const ComingSoonScreen.notFound({super.key})
      : _kind = _Kind.notFound,
        slug = null;

  final _Kind _kind;
  final String? slug;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final (title, body, icon, appBarTitle) = switch (_kind) {
      _Kind.checkout => (l10n.checkoutComingSoonTitle, l10n.checkoutComingSoonBody, Icons.shopping_bag_outlined, l10n.bookTickets),
      _Kind.notifications => (l10n.notificationsComingSoonTitle, l10n.notificationsComingSoonBody, Icons.notifications_none_rounded, l10n.notifications),
      _Kind.notFound => (l10n.errorNotFound, '', Icons.explore_off_outlined, ''),
    };

    return Scaffold(
      appBar: AppBar(title: Text(appBarTitle)),
      body: Center(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(TktSpace.page),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            if (_kind != _Kind.notFound) StatusBadge(label: l10n.notYetAvailable, variant: BadgeVariant.warning, icon: Icons.construction_rounded),
            EmptyState(icon: icon, title: title, message: body),
            TktSecondaryButton(label: MaterialLocalizations.of(context).backButtonTooltip, icon: Icons.arrow_back_rounded, onPressed: () => context.canPop() ? context.pop() : context.go('/'), expand: false),
          ]),
        ),
      ),
    );
  }
}
