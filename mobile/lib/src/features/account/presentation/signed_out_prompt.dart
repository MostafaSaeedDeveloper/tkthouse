import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/buttons.dart';
import '../../../ui/states.dart';

/// Shown on account tabs when nobody is signed in. Never shows any account data.
class SignedOutPrompt extends StatelessWidget {
  const SignedOutPrompt({super.key, required this.icon, required this.from});

  final IconData icon;
  final String from;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return EmptyState(
      icon: icon,
      title: l10n.accountSignedOutTitle,
      message: l10n.accountSignedOutBody,
      action: Column(mainAxisSize: MainAxisSize.min, children: [
        TktPrimaryButton(label: l10n.signIn, expand: false, onPressed: () => context.push(Uri(path: Routes.login, queryParameters: {'from': from}).toString())),
        const SizedBox(height: TktSpace.sm),
        TextButton(onPressed: () => context.push(Uri(path: Routes.register, queryParameters: {'from': from}).toString()), child: Text(l10n.createAccount)),
      ]),
    );
  }
}
