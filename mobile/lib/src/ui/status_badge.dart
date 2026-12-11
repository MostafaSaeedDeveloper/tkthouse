import 'package:material_ui/material_ui.dart';

import '../core/theme/tkt_tokens.dart';

enum BadgeVariant { success, warning, danger, neutral, accent }

/// Small pill for statuses. Variants match the website portal's badge variants (success / warning / danger / default).
class StatusBadge extends StatelessWidget {
  const StatusBadge({super.key, required this.label, this.variant = BadgeVariant.neutral, this.icon});

  /// Maps the API's `status_variant` / `payment_status.variant` strings.
  factory StatusBadge.fromVariant(String label, String variant, {Key? key}) => StatusBadge(
        key: key,
        label: label,
        variant: switch (variant) {
          'success' => BadgeVariant.success,
          'warning' => BadgeVariant.warning,
          'danger' => BadgeVariant.danger,
          _ => BadgeVariant.neutral,
        },
      );

  final String label;
  final BadgeVariant variant;
  final IconData? icon;

  @override
  Widget build(BuildContext context) {
    final (fg, bg) = switch (variant) {
      BadgeVariant.success => (TktColors.success, TktColors.success.withValues(alpha: 0.14)),
      BadgeVariant.warning => (TktColors.warning, TktColors.warning.withValues(alpha: 0.14)),
      BadgeVariant.danger => (TktColors.danger, TktColors.danger.withValues(alpha: 0.14)),
      BadgeVariant.accent => (TktColors.onPrimary, TktColors.primary),
      BadgeVariant.neutral => (TktColors.textSoft, TktColors.surfaceHigh),
    };

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(TktRadius.pill)),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        if (icon != null) ...[Icon(icon, size: 13, color: fg), const SizedBox(width: 4)],
        Text(label, style: Theme.of(context).textTheme.labelSmall?.copyWith(color: fg, letterSpacing: 0.2)),
      ]),
    );
  }
}
