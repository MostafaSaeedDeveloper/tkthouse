import 'package:material_ui/material_ui.dart';

import '../core/format/formatters.dart';
import '../core/theme/tkt_tokens.dart';

/// Displays a server-computed price; when [original] is higher, it is shown struck through (timed discounts).
class PriceText extends StatelessWidget {
  const PriceText({super.key, required this.price, this.original, this.style, this.freeLabel});

  final Money price;
  final Money? original;
  final TextStyle? style;
  final String? freeLabel;

  @override
  Widget build(BuildContext context) {
    final lang = Localizations.localeOf(context).languageCode;
    final base = style ?? Theme.of(context).textTheme.titleMedium?.copyWith(color: TktColors.text, fontWeight: FontWeight.w700);
    final text = price.isFree && freeLabel != null ? freeLabel! : price.format(lang);
    final showOriginal = original != null && original!.amount > price.amount;

    return Wrap(
      crossAxisAlignment: WrapCrossAlignment.center,
      spacing: TktSpace.xs,
      children: [
        Text(text, style: base),
        if (showOriginal)
          Text(
            original!.format(lang),
            style: Theme.of(context).textTheme.bodySmall?.copyWith(decoration: TextDecoration.lineThrough, decorationColor: TktColors.textMuted),
          ),
      ],
    );
  }
}
