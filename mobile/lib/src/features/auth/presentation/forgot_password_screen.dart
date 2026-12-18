import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/buttons.dart';
import '../../../ui/inputs.dart';
import '../../../ui/states.dart';
import 'auth_layout.dart';

/// Requests the website's password reset e-mail. The reset itself is completed on tkthouse.com.
class ForgotPasswordScreen extends ConsumerStatefulWidget {
  const ForgotPasswordScreen({super.key});

  @override
  ConsumerState<ForgotPasswordScreen> createState() => _ForgotPasswordScreenState();
}

class _ForgotPasswordScreenState extends ConsumerState<ForgotPasswordScreen> {
  final _formKey = GlobalKey<FormState>();
  final _email = TextEditingController();
  bool _busy = false;
  String? _error;
  String? _done;

  @override
  void dispose() {
    _email.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(authRepositoryProvider).requestPasswordReset(_email.text);
      setState(() => _done = 'If an account exists for this email, a password reset link is on its way.');
    } on ApiException catch (e) {
      setState(() => _error = errorMessage(context, e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return AuthLayout(
      title: l10n.forgotPasswordTitle,
      subtitle: l10n.forgotPasswordBody,
      child: Form(
        key: _formKey,
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          if (_error != null) FormErrorBanner(message: _error!),
          if (_done != null)
            Container(
              margin: const EdgeInsets.only(bottom: TktSpace.md),
              padding: const EdgeInsets.all(TktSpace.sm),
              decoration: BoxDecoration(color: TktColors.success.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(TktRadius.md)),
              child: Text(_done!, style: Theme.of(context).textTheme.bodyMedium?.copyWith(color: TktColors.text)),
            ),
          TktTextField(
            controller: _email,
            label: l10n.fieldEmail,
            prefixIcon: Icons.alternate_email_rounded,
            keyboardType: TextInputType.emailAddress,
            validator: (v) => v == null || !emailPattern.hasMatch(v.trim()) ? l10n.validationEmail : null,
            onSubmitted: (_) => _submit(),
          ),
          const SizedBox(height: TktSpace.lg),
          TktPrimaryButton(label: l10n.sendResetLink, loading: _busy, onPressed: _submit),
        ]),
      ),
    );
  }
}
