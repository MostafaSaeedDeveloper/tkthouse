import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../l10n/generated/app_localizations.dart';
import '../../core/providers.dart';
import '../../core/router/app_router.dart';
import '../../core/theme/tkt_tokens.dart';
import '../../ui/buttons.dart';
import '../../ui/states.dart';
import '../account/data/account_models.dart';
import '../account/presentation/signed_out_prompt.dart';
import '../auth/application/auth_controller.dart';
import 'push_service.dart';

final notificationPrefsProvider = FutureProvider.autoDispose<NotificationPrefs>((ref) => ref.watch(accountRepositoryProvider).notificationPrefs());

final _pushPermittedProvider = FutureProvider.autoDispose<bool>((ref) => ref.watch(pushServiceProvider).isPermitted());

/// What the customer wants to hear about (saved on the server, per account) and this device's permission.
class NotificationSettingsScreen extends ConsumerWidget {
  const NotificationSettingsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final signedIn = ref.watch(authControllerProvider) is AuthSignedIn;
    return Scaffold(
      appBar: AppBar(title: Text(l10n.notificationsTitle)),
      body: !signedIn
          ? ListView(
              padding: const EdgeInsets.all(TktSpace.page),
              children: const [SignedOutPrompt(icon: Icons.notifications_none_rounded, from: Routes.notifications)],
            )
          : switch (ref.watch(notificationPrefsProvider)) {
              AsyncData(:final value) => _PrefsBody(prefs: value),
              AsyncError(:final error) => ErrorState(error: error, onRetry: () => ref.invalidate(notificationPrefsProvider)),
              _ => const RowListSkeleton(count: 3),
            },
    );
  }
}

class _PrefsBody extends ConsumerStatefulWidget {
  const _PrefsBody({required this.prefs});

  final NotificationPrefs prefs;

  @override
  ConsumerState<_PrefsBody> createState() => _PrefsBodyState();
}

class _PrefsBodyState extends ConsumerState<_PrefsBody> {
  late NotificationPrefs _prefs = widget.prefs;
  bool _saving = false;

  Future<void> _update({bool? transactional, bool? eventReminders, bool? marketing}) async {
    if (_saving) return;
    setState(() => _saving = true);
    final messenger = ScaffoldMessenger.of(context);
    try {
      final saved = await ref
          .read(accountRepositoryProvider)
          .updateNotificationPrefs(transactional: transactional, eventReminders: eventReminders, marketing: marketing);
      if (mounted) setState(() => _prefs = saved);
    } catch (e) {
      if (mounted) messenger.showSnackBar(SnackBar(content: Text(errorMessage(context, e))));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final push = ref.watch(pushServiceProvider);
    final permitted = ref.watch(_pushPermittedProvider).value ?? false;
    return ListView(
      padding: const EdgeInsets.all(TktSpace.page),
      children: [
        if (!_prefs.pushAvailable || !push.available)
          _Note(text: l10n.pushNotAvailable)
        else if (!permitted) ...[
          _Note(text: l10n.pushOffInSystem),
          const SizedBox(height: TktSpace.sm),
          TktPrimaryButton(
            key: const Key('enable-push'),
            label: l10n.enablePush,
            icon: Icons.notifications_active_outlined,
            onPressed: () async {
              await push.requestPermission();
              ref.invalidate(_pushPermittedProvider);
            },
          ),
        ],
        const SizedBox(height: TktSpace.md),
        Card(
          margin: EdgeInsets.zero,
          child: Column(
            children: [
              SwitchListTile(
                key: const Key('pref-transactional'),
                value: _prefs.transactional,
                onChanged: _saving ? null : (v) => _update(transactional: v),
                title: Text(l10n.notifTransactional),
                subtitle: Text(l10n.notifTransactionalBody),
              ),
              const Divider(height: 1),
              SwitchListTile(
                key: const Key('pref-reminders'),
                value: _prefs.transactional && _prefs.eventReminders,
                onChanged: _saving || !_prefs.transactional ? null : (v) => _update(eventReminders: v),
                title: Text(l10n.notifReminders),
                subtitle: Text(l10n.notifRemindersBody),
              ),
              const Divider(height: 1),
              SwitchListTile(
                key: const Key('pref-marketing'),
                value: _prefs.marketing,
                onChanged: _saving ? null : (v) => _update(marketing: v),
                title: Text(l10n.notifMarketing),
                subtitle: Text(l10n.notifMarketingBody),
              ),
            ],
          ),
        ),
      ],
    );
  }
}

class _Note extends StatelessWidget {
  const _Note({required this.text});

  final String text;

  @override
  Widget build(BuildContext context) => Card(
    margin: EdgeInsets.zero,
    color: TktColors.warning.withValues(alpha: 0.12),
    child: Padding(
      padding: const EdgeInsets.all(TktSpace.md),
      child: Text(text, style: Theme.of(context).textTheme.bodyMedium?.copyWith(color: TktColors.text)),
    ),
  );
}
