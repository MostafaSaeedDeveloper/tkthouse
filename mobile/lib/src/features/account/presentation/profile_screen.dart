import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/buttons.dart';
import '../../../ui/inputs.dart';
import '../../../ui/sheets.dart';
import '../../../ui/states.dart';
import '../../auth/application/auth_controller.dart';
import '../../auth/data/auth_models.dart';
import '../data/account_repository.dart';

/// Profile: name and phone; e-mail change with a code; first password for code-only accounts; deletion request.
/// The server applies the website's rules (who may change what, and when); the app only collects the input.
class ProfileScreen extends ConsumerWidget {
  const ProfileScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final auth = ref.watch(authControllerProvider);
    if (auth is! AuthSignedIn) {
      return Scaffold(appBar: AppBar(title: Text(l10n.profileTitle)), body: const SizedBox.shrink());
    }
    final user = auth.user;
    final theme = Theme.of(context);

    return Scaffold(
      appBar: AppBar(title: Text(l10n.profileTitle)),
      body: ListView(
        padding: const EdgeInsets.all(TktSpace.page),
        children: [
          _DetailsForm(key: ValueKey('details-${user.id}'), user: user),
          const SizedBox(height: TktSpace.xl),
          Text(l10n.emailSection, style: theme.textTheme.titleMedium),
          const SizedBox(height: TktSpace.xs),
          Text(user.email, style: theme.textTheme.bodyLarge, textDirection: TextDirection.ltr),
          const SizedBox(height: TktSpace.sm),
          TktSecondaryButton(
            key: const Key('change-email'),
            label: l10n.changeEmailAction,
            icon: Icons.alternate_email_rounded,
            onPressed: () => showTktSheet<void>(
              context: context,
              title: l10n.changeEmailAction,
              child: _ChangeEmailFlow(user: user),
            ),
          ),
          const SizedBox(height: TktSpace.xl),
          Text(l10n.passwordSection, style: theme.textTheme.titleMedium),
          const SizedBox(height: TktSpace.xs),
          if (user.hasPassword)
            Text(l10n.changePasswordHint, style: theme.textTheme.bodyMedium)
          else ...[
            Text(l10n.setPasswordBody, style: theme.textTheme.bodyMedium),
            const SizedBox(height: TktSpace.sm),
            TktSecondaryButton(
              key: const Key('set-password'),
              label: l10n.setPasswordAction,
              icon: Icons.password_rounded,
              onPressed: () => showTktSheet<void>(context: context, title: l10n.setPasswordAction, child: const _SetPasswordForm()),
            ),
          ],
          const SizedBox(height: TktSpace.xxl),
          const _DeletionSection(),
        ],
      ),
    );
  }
}

void _toast(BuildContext context, String message) => ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));

class _DetailsForm extends ConsumerStatefulWidget {
  const _DetailsForm({super.key, required this.user});

  final AppUser user;

  @override
  ConsumerState<_DetailsForm> createState() => _DetailsFormState();
}

class _DetailsFormState extends ConsumerState<_DetailsForm> {
  final _form = GlobalKey<FormState>();
  late final _name = TextEditingController(text: widget.user.name);
  late final _phone = TextEditingController(text: widget.user.phone ?? '');
  bool _saving = false;
  Map<String, List<String>> _errors = const {};

  @override
  void dispose() {
    _name.dispose();
    _phone.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (_saving || !(_form.currentState?.validate() ?? false)) return;
    setState(() {
      _saving = true;
      _errors = const {};
    });
    final l10n = AppLocalizations.of(context);
    try {
      final user = await ref
          .read(accountRepositoryProvider)
          .updateProfile(name: _name.text.trim(), phone: _phone.text.trim().isEmpty ? null : _phone.text.trim());
      ref.read(authControllerProvider.notifier).signedIn(user);
      await ref.read(authControllerProvider.notifier).refreshUser();
      if (mounted) _toast(context, l10n.profileSaved);
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() => _errors = e.fieldErrors);
      if (e.fieldErrors.isEmpty) _toast(context, errorMessage(context, e));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return Form(
      key: _form,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          TktTextField(
            key: const Key('profile-name'),
            label: l10n.fieldFullName,
            controller: _name,
            autofillHints: const [AutofillHints.name],
            errorText: _errors['name']?.first,
            maxLength: 255,
            validator: (v) => (v ?? '').trim().isEmpty ? l10n.validationRequired : null,
          ),
          const SizedBox(height: TktSpace.sm),
          TktTextField(
            key: const Key('profile-phone'),
            label: l10n.fieldPhone,
            controller: _phone,
            keyboardType: TextInputType.phone,
            textDirection: TextDirection.ltr,
            autofillHints: const [AutofillHints.telephoneNumber],
            inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[0-9+ ]'))],
            errorText: _errors['phone']?.first,
            maxLength: 40,
          ),
          const SizedBox(height: TktSpace.md),
          TktPrimaryButton(key: const Key('profile-save'), label: l10n.save, loading: _saving, onPressed: _save),
        ],
      ),
    );
  }
}

class _ChangeEmailFlow extends ConsumerStatefulWidget {
  const _ChangeEmailFlow({required this.user});

  final AppUser user;

  @override
  ConsumerState<_ChangeEmailFlow> createState() => _ChangeEmailFlowState();
}

class _ChangeEmailFlowState extends ConsumerState<_ChangeEmailFlow> {
  final _email = TextEditingController();
  final _password = TextEditingController();
  final _code = TextEditingController();
  bool _codeSent = false;
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _email.dispose();
    _password.dispose();
    _code.dispose();
    super.dispose();
  }

  Future<void> _step() async {
    if (_busy) return;
    final l10n = AppLocalizations.of(context);
    final repo = ref.read(accountRepositoryProvider);
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      if (!_codeSent) {
        if (!RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(_email.text.trim())) {
          throw ApiException(kind: ApiErrorKind.validation, message: l10n.validationEmail);
        }
        await repo.requestEmailChange(email: _email.text.trim(), currentPassword: widget.user.hasPassword ? _password.text : null);
        setState(() => _codeSent = true);
      } else {
        final user = await repo.confirmEmailChange(_code.text.trim());
        ref.read(authControllerProvider.notifier).signedIn(user);
        await ref.read(authControllerProvider.notifier).refreshUser();
        if (!mounted) return;
        Navigator.pop(context);
        _toast(context, l10n.emailChanged);
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.code == 'reauth_required' ? l10n.reauthNeeded : errorMessage(context, e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(_codeSent ? l10n.codeSentTo(_email.text.trim()) : l10n.emailChangeCodeHint, style: Theme.of(context).textTheme.bodyMedium),
        const SizedBox(height: TktSpace.md),
        if (!_codeSent) ...[
          TktTextField(
            key: const Key('new-email'),
            label: l10n.newEmail,
            controller: _email,
            keyboardType: TextInputType.emailAddress,
            textDirection: TextDirection.ltr,
          ),
          if (widget.user.hasPassword) ...[
            const SizedBox(height: TktSpace.sm),
            TktPasswordField(key: const Key('current-password'), label: l10n.currentPassword, controller: _password),
          ],
        ] else
          TktTextField(
            key: const Key('email-code'),
            label: l10n.fieldCode,
            controller: _code,
            keyboardType: TextInputType.number,
            inputFormatters: [FilteringTextInputFormatter.digitsOnly],
            maxLength: 6,
            textDirection: TextDirection.ltr,
          ),
        if (_error != null) ...[const SizedBox(height: TktSpace.sm), Text(_error!, style: const TextStyle(color: TktColors.danger))],
        const SizedBox(height: TktSpace.md),
        TktPrimaryButton(key: const Key('email-step'), label: _codeSent ? l10n.confirmEmailChange : l10n.sendCode, loading: _busy, onPressed: _step),
      ],
    );
  }
}

class _SetPasswordForm extends ConsumerStatefulWidget {
  const _SetPasswordForm();

  @override
  ConsumerState<_SetPasswordForm> createState() => _SetPasswordFormState();
}

class _SetPasswordFormState extends ConsumerState<_SetPasswordForm> {
  final _password = TextEditingController();
  final _confirm = TextEditingController();
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _password.dispose();
    _confirm.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    final l10n = AppLocalizations.of(context);
    if (_password.text.length < 8) {
      setState(() => _error = l10n.validationPasswordLength);
      return;
    }
    if (_password.text != _confirm.text) {
      setState(() => _error = l10n.validationPasswordMatch);
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(accountRepositoryProvider).setPassword(_password.text);
      await ref.read(authControllerProvider.notifier).refreshUser();
      if (!mounted) return;
      Navigator.pop(context);
      _toast(context, l10n.passwordSetDone);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.code == 'reauth_required' ? l10n.reauthNeeded : errorMessage(context, e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        TktPasswordField(label: l10n.fieldPassword, controller: _password, autofillHints: const [AutofillHints.newPassword]),
        const SizedBox(height: TktSpace.sm),
        TktPasswordField(label: l10n.fieldConfirmPassword, controller: _confirm, autofillHints: const [AutofillHints.newPassword]),
        if (_error != null) ...[const SizedBox(height: TktSpace.sm), Text(_error!, style: const TextStyle(color: TktColors.danger))],
        const SizedBox(height: TktSpace.md),
        TktPrimaryButton(label: l10n.save, loading: _busy, onPressed: _save),
      ],
    );
  }
}

/// The account's open deletion request (if the customer signed in again while it is reviewed), else the delete button.
final _deletionStatusProvider = FutureProvider.autoDispose<DeletionRequest?>((ref) async {
  try {
    return await ref.watch(accountRepositoryProvider).deletionStatus();
  } on ApiException {
    return null; // older API or offline: just offer the request button
  }
});

class _DeletionSection extends ConsumerWidget {
  const _DeletionSection();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final request = ref.watch(_deletionStatusProvider).value;
    if (request != null && request.open) {
      final date = request.requestedAt == null ? '' : MaterialLocalizations.of(context).formatMediumDate(request.requestedAt!.toLocal());
      return Container(
        key: const Key('deletion-status'),
        padding: const EdgeInsets.all(TktSpace.md),
        decoration: BoxDecoration(border: Border.all(color: TktColors.danger.withValues(alpha: 0.4)), borderRadius: BorderRadius.circular(TktRadius.md)),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(l10n.deletionStatusTitle, style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: TktSpace.xs),
          Text(request.onHold ? l10n.deletionStatusOnHold(request.reference) : l10n.deletionStatusBody(request.reference, date)),
        ]),
      );
    }
    return TextButton.icon(
      key: const Key('delete-account'),
      onPressed: () => showTktSheet<void>(context: context, title: l10n.deleteAccount, child: const _DeleteAccountForm()),
      icon: const Icon(Icons.delete_outline_rounded, color: TktColors.danger),
      label: Text(l10n.deleteAccount, style: const TextStyle(color: TktColors.danger)),
    );
  }
}

class _DeleteAccountForm extends ConsumerStatefulWidget {
  const _DeleteAccountForm();

  @override
  ConsumerState<_DeleteAccountForm> createState() => _DeleteAccountFormState();
}

class _DeleteAccountFormState extends ConsumerState<_DeleteAccountForm> {
  final _reason = TextEditingController();
  bool _busy = false;
  bool _understood = false;
  String? _error;

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    final l10n = AppLocalizations.of(context);
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final platform = switch (defaultTargetPlatform) { TargetPlatform.iOS => 'ios', TargetPlatform.android => 'android', _ => null };
      final locale = Localizations.localeOf(context).languageCode == 'ar' ? 'ar' : 'en';
      final request = await ref.read(accountRepositoryProvider).requestDeletion(reason: _reason.text, platform: platform, locale: locale);
      // The server has revoked every app token; finish the sign-out locally.
      if (!mounted) return;
      final messenger = ScaffoldMessenger.of(context);
      final router = GoRouter.of(context);
      Navigator.pop(context);
      await ref.read(authControllerProvider.notifier).endLocalSession();
      router.go(Routes.account);
      messenger.showSnackBar(SnackBar(
        duration: const Duration(seconds: 8),
        content: Text(request.status == 'pending' || request.reference.isEmpty ? l10n.deletionRequested(request.reference) : l10n.deletionRequestedAgain(request.reference)),
      ));
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = errorMessage(context, e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(l10n.deleteAccountBody, style: Theme.of(context).textTheme.bodyMedium),
        const SizedBox(height: TktSpace.md),
        TktTextField(label: l10n.deleteReason, controller: _reason, maxLength: 500),
        CheckboxListTile(
          key: const Key('delete-understand'),
          contentPadding: EdgeInsets.zero,
          controlAffinity: ListTileControlAffinity.leading,
          value: _understood,
          onChanged: _busy ? null : (v) => setState(() => _understood = v ?? false),
          title: Text(l10n.deleteAccountUnderstand, style: Theme.of(context).textTheme.bodyMedium),
        ),
        if (_error != null) ...[const SizedBox(height: TktSpace.sm), Text(_error!, style: const TextStyle(color: TktColors.danger))],
        const SizedBox(height: TktSpace.md),
        FilledButton(
          key: const Key('confirm-delete'),
          style: FilledButton.styleFrom(backgroundColor: TktColors.danger, foregroundColor: Colors.white, minimumSize: const Size.fromHeight(52)),
          onPressed: _busy || !_understood ? null : _submit,
          child: _busy ? const SizedBox.square(dimension: 20, child: CircularProgressIndicator(strokeWidth: 2)) : Text(l10n.deleteAccountConfirm),
        ),
      ],
    );
  }
}
