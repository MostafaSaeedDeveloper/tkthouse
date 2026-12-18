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
import 'auth_layout.dart';

class RegisterScreen extends ConsumerStatefulWidget {
  const RegisterScreen({super.key, this.from});

  final String? from;

  @override
  ConsumerState<RegisterScreen> createState() => _RegisterScreenState();
}

class _RegisterScreenState extends ConsumerState<RegisterScreen> {
  final _formKey = GlobalKey<FormState>();
  final _name = TextEditingController();
  final _email = TextEditingController();
  final _password = TextEditingController();
  final _confirm = TextEditingController();
  String _phone = '';
  bool _busy = false;
  String? _error;
  Map<String, List<String>> _fieldErrors = const {};

  @override
  void dispose() {
    for (final c in [_name, _email, _password, _confirm]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _submit() async {
    setState(() {
      _error = null;
      _fieldErrors = const {};
    });
    if (!_formKey.currentState!.validate()) return;
    setState(() => _busy = true);
    try {
      final challenge = await ref.read(authRepositoryProvider).register(name: _name.text, email: _email.text, phone: _phone, password: _password.text);
      if (!mounted) return;
      context.push(Routes.verify, extra: CodeVerifyArgs(challenge: challenge, purpose: CodePurpose.register, from: widget.from));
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
    String? err(String f) => _fieldErrors[f]?.first;

    return AuthLayout(
      title: l10n.registerTitle,
      subtitle: l10n.registerSubtitle,
      child: AutofillGroup(
        child: Form(
          key: _formKey,
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (_error != null) FormErrorBanner(message: _error!),
            TktTextField(
              controller: _name,
              label: l10n.fieldName,
              prefixIcon: Icons.person_outline_rounded,
              textInputAction: TextInputAction.next,
              autofillHints: const [AutofillHints.name],
              errorText: err('name'),
              validator: (v) => v == null || v.trim().isEmpty ? l10n.validationRequired : null,
            ),
            const SizedBox(height: TktSpace.md),
            TktTextField(
              controller: _email,
              label: l10n.fieldEmail,
              prefixIcon: Icons.alternate_email_rounded,
              keyboardType: TextInputType.emailAddress,
              textInputAction: TextInputAction.next,
              autofillHints: const [AutofillHints.email],
              errorText: err('email'),
              validator: (v) => v == null || !emailPattern.hasMatch(v.trim()) ? l10n.validationEmail : null,
            ),
            const SizedBox(height: TktSpace.md),
            PhoneField(
              label: l10n.fieldPhone,
              errorText: err('phone'),
              onChanged: (v) => _phone = v,
              validator: (_) => _phone.replaceAll(RegExp(r'\D'), '').length < 8 ? l10n.validationPhone : null,
            ),
            const SizedBox(height: TktSpace.md),
            TktPasswordField(
              controller: _password,
              label: l10n.fieldPassword,
              textInputAction: TextInputAction.next,
              autofillHints: const [AutofillHints.newPassword],
              errorText: err('password'),
              validator: (v) => v == null || v.length < 8 ? l10n.validationPasswordLength : null,
            ),
            const SizedBox(height: TktSpace.md),
            TktPasswordField(
              controller: _confirm,
              label: l10n.fieldConfirmPassword,
              textInputAction: TextInputAction.done,
              autofillHints: const [AutofillHints.newPassword],
              validator: (v) => v != _password.text ? l10n.validationPasswordMatch : null,
              onSubmitted: (_) => _submit(),
            ),
            const SizedBox(height: TktSpace.lg),
            TktPrimaryButton(label: l10n.createAccount, loading: _busy, onPressed: _submit),
            const SizedBox(height: TktSpace.lg),
            Wrap(alignment: WrapAlignment.center, crossAxisAlignment: WrapCrossAlignment.center, children: [
              Text(l10n.haveAccount, style: Theme.of(context).textTheme.bodyMedium),
              TextButton(
                onPressed: () => context.pushReplacement(Uri(path: Routes.login, queryParameters: widget.from == null ? null : {'from': widget.from}).toString()),
                child: Text(l10n.signIn, style: const TextStyle(color: TktColors.primary)),
              ),
            ]),
          ]),
        ),
      ),
    );
  }
}
