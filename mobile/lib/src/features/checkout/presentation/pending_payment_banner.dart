import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../auth/application/auth_controller.dart';
import '../application/checkout_controller.dart';

/// After an app restart (or after closing the payment page): "Finish paying for order #N".
/// The order number comes from the saved draft; whether it can still be paid is decided by the server on the next screen.
class PendingPaymentBanner extends ConsumerWidget {
  const PendingPaymentBanner({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (ref.watch(authControllerProvider) is! AuthSignedIn) return const SizedBox.shrink();
    final number = ref.watch(savedCheckoutDraftProvider).asData?.value?.orderNumber;
    if (number == null) return const SizedBox.shrink();
    final l10n = AppLocalizations.of(context);

    return Padding(
      padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.md),
      child: Material(
        color: TktColors.surfaceRaised,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(TktRadius.lg),
          side: BorderSide(color: TktColors.primary.withValues(alpha: 0.5)),
        ),
        child: InkWell(
          borderRadius: BorderRadius.circular(TktRadius.lg),
          onTap: () => context.push(Routes.pay(number)),
          child: Padding(
            padding: const EdgeInsets.all(TktSpace.md),
            child: Row(
              children: [
                const Icon(Icons.payments_outlined, color: TktColors.primary),
                const SizedBox(width: TktSpace.sm),
                Expanded(
                  child: Text(l10n.pendingPaymentHome(number), style: Theme.of(context).textTheme.bodyMedium?.copyWith(color: TktColors.text)),
                ),
                const Icon(Icons.chevron_right_rounded, color: TktColors.textMuted),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
