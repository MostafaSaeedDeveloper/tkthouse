import 'package:material_ui/material_ui.dart';

import '../core/theme/tkt_tokens.dart';

/// Yellow call-to-action. Shows a spinner and ignores taps while [loading].
class TktPrimaryButton extends StatelessWidget {
  const TktPrimaryButton({super.key, required this.label, this.onPressed, this.loading = false, this.icon, this.expand = true});

  final String label;
  final VoidCallback? onPressed;
  final bool loading;
  final IconData? icon;
  final bool expand;

  @override
  Widget build(BuildContext context) {
    final child = loading
        ? const SizedBox.square(dimension: 22, child: CircularProgressIndicator(strokeWidth: 2.4, color: TktColors.onPrimary))
        : Row(mainAxisSize: MainAxisSize.min, children: [
            if (icon != null) ...[Icon(icon, size: 20), const SizedBox(width: TktSpace.xs)],
            Flexible(child: Text(label, overflow: TextOverflow.ellipsis)),
          ]);

    final button = FilledButton(onPressed: loading ? null : onPressed, child: child);
    return expand ? SizedBox(width: double.infinity, child: button) : button;
  }
}

/// Outlined secondary action.
class TktSecondaryButton extends StatelessWidget {
  const TktSecondaryButton({super.key, required this.label, this.onPressed, this.icon, this.expand = true});

  final String label;
  final VoidCallback? onPressed;
  final IconData? icon;
  final bool expand;

  @override
  Widget build(BuildContext context) {
    final button = OutlinedButton(
      onPressed: onPressed,
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        if (icon != null) ...[Icon(icon, size: 20), const SizedBox(width: TktSpace.xs)],
        Flexible(child: Text(label, overflow: TextOverflow.ellipsis)),
      ]),
    );
    return expand ? SizedBox(width: double.infinity, child: button) : button;
  }
}
