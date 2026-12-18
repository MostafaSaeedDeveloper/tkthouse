import 'package:material_ui/material_ui.dart';

import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/tkt_logo.dart';

/// Shared scaffold for auth screens: logo, title, subtitle, and a width-capped form for large phones.
class AuthLayout extends StatelessWidget {
  const AuthLayout({super.key, required this.title, this.subtitle, required this.child});

  final String title;
  final String? subtitle;
  final Widget child;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(),
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.xl),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 440),
              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                const Align(alignment: AlignmentDirectional.centerStart, child: TktLogo(height: 24)),
                const SizedBox(height: TktSpace.lg),
                Text(title, style: theme.textTheme.headlineMedium),
                if (subtitle != null) ...[
                  const SizedBox(height: TktSpace.xs),
                  Text(subtitle!, style: theme.textTheme.bodyLarge),
                ],
                const SizedBox(height: TktSpace.lg),
                child,
              ]),
            ),
          ),
        ),
      ),
    );
  }
}

/// Inline error banner for form-level errors returned by the server.
class FormErrorBanner extends StatelessWidget {
  const FormErrorBanner({super.key, required this.message});

  final String message;

  @override
  Widget build(BuildContext context) => Semantics(
        liveRegion: true,
        child: Container(
          margin: const EdgeInsets.only(bottom: TktSpace.md),
          padding: const EdgeInsets.all(TktSpace.sm),
          decoration: BoxDecoration(color: TktColors.danger.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(TktRadius.md)),
          child: Row(children: [
            const Icon(Icons.error_outline_rounded, color: TktColors.danger, size: 20),
            const SizedBox(width: TktSpace.sm),
            Expanded(child: Text(message, style: Theme.of(context).textTheme.bodyMedium?.copyWith(color: TktColors.text))),
          ]),
        ),
      );
}

final emailPattern = RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$');
