import 'package:material_ui/material_ui.dart';

import '../core/theme/tkt_tokens.dart';

/// Branded modal bottom sheet with a title and safe-area padding.
Future<T?> showTktSheet<T>({required BuildContext context, required Widget child, String? title}) => showModalBottomSheet<T>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (context) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.lg),
          child: SingleChildScrollView(
            child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, mainAxisSize: MainAxisSize.min, children: [
              if (title != null) ...[
                Text(title, style: Theme.of(context).textTheme.titleLarge),
                const SizedBox(height: TktSpace.md),
              ],
              child,
            ]),
          ),
        ),
      ),
    );
