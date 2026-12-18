import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/buttons.dart';
import '../../../ui/states.dart';
import '../application/auth_controller.dart';
import '../data/auth_models.dart';
import 'auth_layout.dart';

/// Enter the 6-digit e-mail code (sign-in or registration). The code is bound server-side to this challenge.
class CodeVerifyScreen extends ConsumerStatefulWidget {
  const CodeVerifyScreen({super.key, required this.args});

  final CodeVerifyArgs args;

  @override
  ConsumerState<CodeVerifyScreen> createState() => _CodeVerifyScreenState();
}

class _CodeVerifyScreenState extends ConsumerState<CodeVerifyScreen> {
  final _code = TextEditingController();
  late CodeChallenge _challenge = widget.args.challenge;
  bool _busy = false;
  String? _error;
  int _resendIn = 0;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _startCountdown(_challenge.resendAfterSeconds);
  }

  @override
  void dispose() {
    _timer?.cancel();
    _code.dispose();
    super.dispose();
  }

  void _startCountdown(int seconds) {
    _timer?.cancel();
    setState(() => _resendIn = seconds);
    _timer = Timer.periodic(const Duration(seconds: 1), (t) {
      if (!mounted) return t.cancel();
      setState(() => _resendIn = (_resendIn - 1).clamp(0, 999));
      if (_resendIn == 0) t.cancel();
    });
  }

  Future<void> _verify() async {
    final l10n = AppLocalizations.of(context);
    if (!RegExp(r'^\d{6}$').hasMatch(_code.text.trim())) {
      setState(() => _error = l10n.validationCode);
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    final repo = ref.read(authRepositoryProvider);
    try {
      final user = widget.args.purpose == CodePurpose.login ? await repo.verifyLoginCode(_challenge, _code.text) : await repo.verifyRegistration(_challenge, _code.text);
      ref.read(authControllerProvider.notifier).signedIn(user);
      if (mounted) continueAfterSignIn(context, widget.args.from);
    } on ApiException catch (e) {
      setState(() => _error = e.fieldError('code') ?? errorMessage(context, e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _resend() async {
    if (widget.args.purpose != CodePurpose.login) return; // registration: go back and submit the form again
    try {
      final next = await ref.read(authRepositoryProvider).requestLoginCode(_challenge.email);
      setState(() => _challenge = next);
      _startCountdown(next.resendAfterSeconds);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = errorMessage(context, e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);

    return AuthLayout(
      title: l10n.verifyEmailTitle,
      subtitle: l10n.codeSentTo(_challenge.email),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        if (_error != null) FormErrorBanner(message: _error!),
        TextField(
          key: const Key('code-field'),
          controller: _code,
          autofocus: true,
          keyboardType: TextInputType.number,
          textAlign: TextAlign.center,
          textDirection: TextDirection.ltr,
          autofillHints: const [AutofillHints.oneTimeCode],
          inputFormatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(6)],
          style: theme.textTheme.headlineMedium?.copyWith(letterSpacing: 12, color: TktColors.text),
          decoration: InputDecoration(hintText: '••••••', labelText: l10n.fieldCode),
          onChanged: (v) {
            if (v.length == 6) _verify();
          },
        ),
        const SizedBox(height: TktSpace.lg),
        TktPrimaryButton(label: l10n.verify, loading: _busy, onPressed: _verify),
        if (widget.args.purpose == CodePurpose.login) ...[
          const SizedBox(height: TktSpace.sm),
          TextButton(
            onPressed: _resendIn > 0 ? null : _resend,
            child: Text(_resendIn > 0 ? l10n.resendIn(_resendIn) : l10n.resendCode),
          ),
        ],
      ]),
    );
  }
}
