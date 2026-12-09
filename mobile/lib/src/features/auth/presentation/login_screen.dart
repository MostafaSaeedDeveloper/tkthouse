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
import '../../../ui/states.dart';
import '../application/auth_controller.dart';
import 'auth_layout.dart';

enum _Method { password, code }

class LoginScreen extends ConsumerStatefulWidget {
  const LoginScreen({super.key, this.from});

  final String? from;

  @override
  ConsumerState<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends ConsumerState<LoginScreen> {
  final _formKey = GlobalKey<FormState>();
  final _login = TextEditingController();
  final _password = TextEditingController();
  _Method _method = _Method.password;
  bool _busy = false;
  String? _error;
  Map<String, List<String>> _fieldErrors = const {};

  @override
  void dispose() {
    _login.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    setState(() {
      _error = null;
      _fieldErrors = const {};
    });
    if (!_formKey.currentState!.validate()) return;
    setState(() => _busy = true);
    final repo = ref.read(authRepositoryProvider);
    try {
      if (_method == _Method.password) {
        final user = await repo.loginWithPassword(_login.text, _password.text);
        ref.read(authControllerProvider.notifier).signedIn(user);
        if (mounted) continueAfterSignIn(context, widget.from);
      } else {
        final challenge = await repo.requestLoginCode(_login.text);
        if (!mounted) return;
        context.push(Routes.verify, extra: CodeVerifyArgs(challenge: challenge, purpose: CodePurpose.login, from: widget.from));
      }
    } on ApiException catch (e) {
      setState(() {
        _fieldErrors = e.fieldErrors;
        _error = e.fieldErrors.isEmpty ? errorMessage(context, e) : null;
      });
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final auth = ref.watch(authControllerProvider);
    final expired = auth is AuthSignedOut && auth.sessionExpired;
    final isCode = _method == _Method.code;

    return AuthLayout(
      title: l10n.loginTitle,
      subtitle: l10n.loginSubtitle,
      child: AutofillGroup(
        child: Form(
          key: _formKey,
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (expired && _error == null) FormErrorBanner(message: l10n.errorSessionExpired),
            if (_error != null) FormErrorBanner(message: _error!),
            SegmentedButton<_Method>(
              segments: [
                ButtonSegment(value: _Method.password, label: Text(l10n.loginWithPassword), icon: const Icon(Icons.password_rounded)),
                ButtonSegment(value: _Method.code, label: Text(l10n.loginWithCode), icon: const Icon(Icons.mark_email_read_outlined)),
              ],
              selected: {_method},
              showSelectedIcon: false,
              onSelectionChanged: (v) => setState(() {
                _method = v.first;
                _error = null;
                _fieldErrors = const {};
              }),
              style: SegmentedButton.styleFrom(
                selectedBackgroundColor: TktColors.primary,
                selectedForegroundColor: TktColors.onPrimary,
                side: const BorderSide(color: TktColors.lineStrong),
              ),
            ),
            const SizedBox(height: TktSpace.lg),
            TktTextField(
              key: const Key('login-field'),
              controller: _login,
              label: isCode ? l10n.fieldEmail : l10n.fieldEmailOrUsername,
              keyboardType: TextInputType.emailAddress,
              textInputAction: isCode ? TextInputAction.done : TextInputAction.next,
              autofillHints: const [AutofillHints.email, AutofillHints.username],
              prefixIcon: Icons.alternate_email_rounded,
              errorText: _fieldErrors['login']?.first ?? _fieldErrors['email']?.first,
              validator: (v) {
                if (v == null || v.trim().isEmpty) return l10n.validationRequired;
                if (isCode && !emailPattern.hasMatch(v.trim())) return l10n.validationEmail;
                return null;
              },
              onSubmitted: isCode ? (_) => _submit() : null,
            ),
            if (!isCode) ...[
              const SizedBox(height: TktSpace.md),
              TktPasswordField(
                key: const Key('password-field'),
                controller: _password,
                label: l10n.fieldPassword,
                textInputAction: TextInputAction.done,
                errorText: _fieldErrors['password']?.first,
                validator: (v) => v == null || v.isEmpty ? l10n.validationRequired : null,
                onSubmitted: (_) => _submit(),
              ),
              Align(
                alignment: AlignmentDirectional.centerEnd,
                child: TextButton(onPressed: () => context.push(Routes.forgotPassword), child: Text(l10n.forgotPassword)),
              ),
            ] else
              const SizedBox(height: TktSpace.lg),
            TktPrimaryButton(key: const Key('login-submit'), label: isCode ? l10n.sendCode : l10n.signIn, loading: _busy, onPressed: _submit),
            const SizedBox(height: TktSpace.lg),
            Wrap(alignment: WrapAlignment.center, crossAxisAlignment: WrapCrossAlignment.center, children: [
              Text(l10n.noAccount, style: Theme.of(context).textTheme.bodyMedium),
              TextButton(
                onPressed: () => context.pushReplacement(Uri(path: Routes.register, queryParameters: widget.from == null ? null : {'from': widget.from}).toString()),
                child: Text(l10n.createAccount),
              ),
            ]),
          ]),
        ),
      ),
    );
  }
}
