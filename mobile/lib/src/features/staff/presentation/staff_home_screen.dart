import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../demo/demo_notice.dart';
import '../../../ui/buttons.dart';
import '../../../ui/inputs.dart';
import '../../../ui/states.dart';
import '../application/staff_controllers.dart';
import '../data/staff_models.dart';

/// `/staff`: staff sign-in, then the list of events this account may scan for (decided by the server). With exactly
/// one event the scanner opens straight away.
class StaffHomeScreen extends ConsumerStatefulWidget {
  const StaffHomeScreen({super.key});

  @override
  ConsumerState<StaffHomeScreen> createState() => _StaffHomeScreenState();
}

class _StaffHomeScreenState extends ConsumerState<StaffHomeScreen> {
  bool _autoOpened = false;

  @override
  void initState() {
    super.initState();
    if (ref.read(staffSessionProvider) is StaffUnknown) {
      Future.microtask(() => ref.read(staffSessionProvider.notifier).restore());
    }
  }

  void _open(StaffEvent event) {
    ref.read(selectedStaffEventProvider.notifier).select(event.id);
    context.push(Routes.staffScan(event.id));
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final auth = ref.watch(staffSessionProvider);

    ref.listen<StaffAuthState>(staffSessionProvider, (prev, next) {
      // One permitted event: open the scanner directly, once per sign-in.
      if (next is StaffSignedIn && prev is! StaffSignedIn && !_autoOpened && next.session.events.length == 1) {
        _autoOpened = true;
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (mounted) _open(next.session.events.single);
        });
      }
      if (next is StaffSignedOut) _autoOpened = false;
    });

    return Scaffold(
      appBar: AppBar(
        title: Text(l10n.staffEntry),
        actions: [
          if (auth is StaffSignedIn)
            IconButton(
              key: const Key('staff-sign-out'),
              tooltip: l10n.staffSignOut,
              icon: const Icon(Icons.logout_rounded),
              onPressed: () => ref.read(staffSessionProvider.notifier).signOut(),
            ),
        ],
      ),
      body: switch (auth) {
        StaffUnknown() => const Center(child: CircularProgressIndicator()),
        StaffSignedOut(:final sessionExpired) => _StaffLoginForm(sessionExpired: sessionExpired),
        StaffSignedIn(:final session) => RefreshIndicator(
            onRefresh: () => ref.read(staffSessionProvider.notifier).refresh().catchError((_) {}),
            child: ListView(padding: const EdgeInsets.all(TktSpace.page), children: [
              const DemoNotice(DemoNoticeKind.scanner),
              Text(l10n.staffSignedInAs(session.name), style: Theme.of(context).textTheme.bodyMedium),
              const SizedBox(height: TktSpace.md),
              Text(l10n.staffChooseEvent, style: Theme.of(context).textTheme.titleLarge),
              const SizedBox(height: TktSpace.sm),
              if (session.events.isEmpty)
                EmptyState(icon: Icons.event_busy_rounded, title: l10n.staffNoEvents, message: '')
              else
                for (final e in session.events)
                  Card(
                    margin: const EdgeInsets.only(bottom: TktSpace.sm),
                    child: ListTile(
                      key: Key('staff-event-${e.id}'),
                      leading: const Icon(Icons.qr_code_scanner_rounded, color: TktColors.primary),
                      title: Text(e.name),
                      subtitle: Text([e.date, e.time, e.location].whereType<String>().where((s) => s.isNotEmpty).join(' · ')),
                      trailing: IconButton(
                        key: Key('staff-dashboard-${e.id}'),
                        tooltip: l10n.staffDashboard,
                        icon: const Icon(Icons.bar_chart_rounded),
                        onPressed: () {
                          ref.read(selectedStaffEventProvider.notifier).select(e.id);
                          context.push(Routes.staffDashboard(e.id));
                        },
                      ),
                      onTap: () => _open(e),
                    ),
                  ),
            ]),
          ),
      },
    );
  }
}

class _StaffLoginForm extends ConsumerStatefulWidget {
  const _StaffLoginForm({required this.sessionExpired});

  final bool sessionExpired;

  @override
  ConsumerState<_StaffLoginForm> createState() => _StaffLoginFormState();
}

class _StaffLoginFormState extends ConsumerState<_StaffLoginForm> {
  final _login = TextEditingController();
  final _password = TextEditingController();
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _login.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    final l10n = AppLocalizations.of(context);
    if (_login.text.trim().isEmpty || _password.text.isEmpty) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(staffSessionProvider.notifier).signIn(_login.text, _password.text);
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() => _error = e.code == 'scanner_not_permitted' ? l10n.staffNotPermitted : errorMessage(context, e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return ListView(padding: const EdgeInsets.all(TktSpace.page), children: [
      const DemoNotice(DemoNoticeKind.scanner),
      Text(l10n.staffSignInTitle, style: Theme.of(context).textTheme.headlineSmall),
      const SizedBox(height: TktSpace.xs),
      Text(l10n.staffSignInHint, style: Theme.of(context).textTheme.bodyMedium),
      if (widget.sessionExpired) ...[
        const SizedBox(height: TktSpace.md),
        Text(l10n.staffSessionExpired, key: const Key('staff-session-expired'), style: const TextStyle(color: TktColors.warning)),
      ],
      const SizedBox(height: TktSpace.lg),
      AutofillGroup(
        child: Column(children: [
          TktTextField(
            key: const Key('staff-login'),
            label: l10n.staffLoginField,
            controller: _login,
            textDirection: TextDirection.ltr,
            textInputAction: TextInputAction.next,
            autofillHints: const [AutofillHints.username],
            prefixIcon: Icons.badge_outlined,
          ),
          const SizedBox(height: TktSpace.md),
          TktPasswordField(
            key: const Key('staff-password'),
            label: l10n.staffPasswordField,
            controller: _password,
            textInputAction: TextInputAction.done,
            autofillHints: const [AutofillHints.password],
            onSubmitted: (_) => _submit(),
          ),
        ]),
      ),
      if (_error != null) ...[
        const SizedBox(height: TktSpace.md),
        Text(_error!, key: const Key('staff-login-error'), style: const TextStyle(color: TktColors.danger)),
      ],
      const SizedBox(height: TktSpace.lg),
      TktPrimaryButton(key: const Key('staff-sign-in'), label: l10n.signIn, loading: _busy, onPressed: _submit),
    ]);
  }
}
