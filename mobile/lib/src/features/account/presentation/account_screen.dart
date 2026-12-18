import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/locale/locale_controller.dart';
import '../../../core/providers.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/sheets.dart';
import '../../auth/application/auth_controller.dart';
import '../../auth/data/auth_models.dart';
import 'signed_out_prompt.dart';

class AccountScreen extends ConsumerWidget {
  const AccountScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final auth = ref.watch(authControllerProvider);
    return Scaffold(
      appBar: AppBar(title: Text(l10n.accountTitle)),
      body: switch (auth) {
        AuthSignedIn(:final user) => RefreshIndicator(
            onRefresh: () => ref.read(authControllerProvider.notifier).refreshUser(),
            child: ListView(padding: const EdgeInsets.all(TktSpace.page), children: [
              InkWell(
                key: const Key('open-profile'),
                borderRadius: BorderRadius.circular(TktRadius.md),
                onTap: () => context.push(Routes.profile),
                child: Row(children: [Expanded(child: _ProfileHeader(user: user)), const Icon(Icons.edit_outlined, color: TktColors.textMuted)]),
              ),
              const SizedBox(height: TktSpace.lg),
              _Section(children: [
                _Tile(icon: Icons.receipt_long_outlined, title: l10n.myOrders, subtitle: user.ordersCount == null ? null : l10n.ordersCount(user.ordersCount!), onTap: () => context.push(Routes.orders)),
                _Tile(icon: Icons.confirmation_number_outlined, title: l10n.myTickets, subtitle: user.ticketsCount == null ? null : l10n.ticketsCount(user.ticketsCount!), onTap: () => context.go(Routes.tickets)),
                _Tile(icon: Icons.notifications_none_rounded, title: l10n.notifications, onTap: () => context.push(Routes.notifications)),
              ]),
              const SizedBox(height: TktSpace.md),
              _Section(children: [
                _Tile(icon: Icons.manage_accounts_outlined, title: l10n.editProfile, onTap: () => context.push(Routes.profile)),
                const _LanguageTile(),
              ]),
              const SizedBox(height: TktSpace.md),
              const _SupportSection(),
              const SizedBox(height: TktSpace.md),
              const _Section(children: [_StaffTile()]),
              const SizedBox(height: TktSpace.md),
              _Section(children: [
                _Tile(icon: Icons.logout_rounded, title: l10n.signOut, danger: true, onTap: () => _confirmSignOut(context, ref)),
              ]),
            ]),
          ),
        _ => ListView(padding: const EdgeInsets.all(TktSpace.page), children: const [
            SizedBox(height: TktSpace.lg),
            SignedOutPrompt(icon: Icons.person_outline_rounded, from: Routes.account),
            SizedBox(height: TktSpace.lg),
            _Section(children: [_LanguageTile()]),
            SizedBox(height: TktSpace.md),
            _SupportSection(),
            SizedBox(height: TktSpace.md),
            _Section(children: [_StaffTile()]),
          ]),
      },
    );
  }

  Future<void> _confirmSignOut(BuildContext context, WidgetRef ref) async {
    final l10n = AppLocalizations.of(context);
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        content: Text(l10n.signOutConfirm),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(l10n.cancel)),
          TextButton(onPressed: () => Navigator.pop(ctx, true), child: Text(l10n.signOut, style: const TextStyle(color: TktColors.danger))),
        ],
      ),
    );
    if (ok == true) await ref.read(authControllerProvider.notifier).signOut();
  }
}

class _ProfileHeader extends StatelessWidget {
  const _ProfileHeader({required this.user});

  final AppUser user;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Row(children: [
      CircleAvatar(
        radius: 30,
        backgroundColor: TktColors.primary,
        foregroundColor: TktColors.onPrimary,
        child: Text(user.initials, style: theme.textTheme.titleLarge?.copyWith(color: TktColors.onPrimary, fontWeight: FontWeight.w800)),
      ),
      const SizedBox(width: TktSpace.md),
      Expanded(
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(user.name, style: theme.textTheme.titleLarge, maxLines: 1, overflow: TextOverflow.ellipsis),
          const SizedBox(height: 2),
          Text(user.email, style: theme.textTheme.bodyMedium, maxLines: 1, overflow: TextOverflow.ellipsis, textDirection: TextDirection.ltr),
          if (user.phone != null) Text(user.phone!, style: theme.textTheme.bodySmall, textDirection: TextDirection.ltr),
        ]),
      ),
    ]);
  }
}

class _Section extends StatelessWidget {
  const _Section({required this.children});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) => Card(
        margin: EdgeInsets.zero,
        clipBehavior: Clip.antiAlias,
        child: Column(children: [
          for (var i = 0; i < children.length; i++) ...[
            if (i > 0) const Divider(height: 1, indent: 56),
            children[i],
          ],
        ]),
      );
}

class _Tile extends StatelessWidget {
  const _Tile({super.key, required this.icon, required this.title, required this.onTap, this.subtitle, this.danger = false});

  final IconData icon;
  final String title;
  final String? subtitle;
  final VoidCallback onTap;
  final bool danger;

  @override
  Widget build(BuildContext context) {
    final color = danger ? TktColors.danger : TktColors.text;
    return ListTile(
      minTileHeight: 56,
      leading: Icon(icon, color: danger ? TktColors.danger : TktColors.textMuted),
      title: Text(title, style: TextStyle(color: color, fontWeight: FontWeight.w600)),
      subtitle: subtitle == null ? null : Text(subtitle!),
      trailing: danger ? null : const Icon(Icons.chevron_right_rounded, color: TktColors.textMuted),
      onTap: onTap,
    );
  }
}

class _LanguageTile extends ConsumerWidget {
  const _LanguageTile();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final selected = ref.watch(localeControllerProvider);
    String label(Locale? l) => switch (l?.languageCode) { 'en' => 'English', 'ar' => 'العربية', _ => l10n.languageSystem };

    return _Tile(
      icon: Icons.language_rounded,
      title: l10n.language,
      subtitle: label(selected),
      onTap: () => showTktSheet<void>(
        context: context,
        title: l10n.language,
        child: Builder(builder: (ctx) => RadioGroup<String>(
          groupValue: selected?.languageCode ?? 'system',
          onChanged: (v) {
            ref.read(localeControllerProvider.notifier).set(v == null || v == 'system' ? null : Locale(v));
            Navigator.pop(ctx);
          },
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            for (final (value, text) in [('system', l10n.languageSystem), ('en', 'English'), ('ar', 'العربية')])
              RadioListTile<String>(value: value, title: Text(text)),
          ]),
        )),
      ),
    );
  }
}

/// Help & support: the website's own contact, refund/cancellation rules (terms #refunds), privacy and terms pages (opened in the browser; no in-app copies).
class _SupportSection extends ConsumerWidget {
  const _SupportSection();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final config = ref.watch(appConfigProvider);
    void open(String path) => launchUrl(config.websitePage(path), mode: LaunchMode.externalApplication);
    return _Section(children: [
      _Tile(icon: Icons.support_agent_rounded, title: l10n.contactUs, onTap: () => open('/contact')),
      _Tile(icon: Icons.privacy_tip_outlined, title: l10n.privacyPolicy, onTap: () => open('/privacy-policy')),
      _Tile(icon: Icons.currency_exchange_rounded, title: l10n.refundsCancellations, onTap: () => open('/terms-and-conditions#refunds')),
      _Tile(icon: Icons.description_outlined, title: l10n.termsConditions, onTap: () => open('/terms-and-conditions')),
    ]);
  }
}

/// Entry to the event-staff scanner. Visible to everyone; only accounts the server grants scanner access can sign in.
class _StaffTile extends StatelessWidget {
  const _StaffTile();

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return _Tile(
      key: const Key('open-staff-scanner'),
      icon: Icons.qr_code_scanner_rounded,
      title: l10n.staffEntry,
      subtitle: l10n.staffEntrySubtitle,
      onTap: () => context.push(Routes.staff),
    );
  }
}
