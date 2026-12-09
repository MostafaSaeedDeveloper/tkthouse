import 'package:material_ui/material_ui.dart';

import '../core/theme/tkt_tokens.dart';

/// − value + control. [step] is 2 for couple tickets (0 ↔ 2). Buttons are 48 dp touch targets with spoken labels.
class QuantityStepper extends StatelessWidget {
  const QuantityStepper({
    super.key,
    required this.value,
    required this.max,
    required this.onChanged,
    required this.increaseLabel,
    required this.decreaseLabel,
    this.step = 1,
    this.enabled = true,
  });

  final int value;
  final int max;
  final int step;
  final bool enabled;
  final ValueChanged<int> onChanged;
  final String increaseLabel;
  final String decreaseLabel;

  @override
  Widget build(BuildContext context) {
    final canDecrease = enabled && value > 0;
    final canIncrease = enabled && value + step <= max;

    return Container(
      decoration: BoxDecoration(color: TktColors.surfaceRaised, borderRadius: BorderRadius.circular(TktRadius.pill), border: Border.all(color: TktColors.line)),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        _RoundButton(icon: Icons.remove_rounded, label: decreaseLabel, onPressed: canDecrease ? () => onChanged((value - step).clamp(0, max)) : null),
        SizedBox(
          width: 32,
          child: Semantics(
            liveRegion: true,
            child: Text('$value', textAlign: TextAlign.center, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: TktColors.text, fontWeight: FontWeight.w700)),
          ),
        ),
        _RoundButton(icon: Icons.add_rounded, label: increaseLabel, onPressed: canIncrease ? () => onChanged(value + step) : null),
      ]),
    );
  }
}

class _RoundButton extends StatelessWidget {
  const _RoundButton({required this.icon, required this.label, this.onPressed});

  final IconData icon;
  final String label;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) => IconButton(
        tooltip: label,
        onPressed: onPressed,
        constraints: const BoxConstraints.tightFor(width: kTktMinTouch, height: kTktMinTouch),
        icon: Icon(icon, color: onPressed == null ? TktColors.textMuted.withValues(alpha: 0.5) : TktColors.primary),
      );
}
