import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/files/document_sharer.dart';
import '../../../ui/buttons.dart';
import '../../../ui/states.dart';

final documentSharerProvider = Provider<DocumentSharer>((ref) => const DocumentSharer());

/// Downloads a PDF with the customer's token (never a public or signed link) and opens the share sheet.
class DocumentButton extends ConsumerStatefulWidget {
  const DocumentButton({super.key, required this.label, required this.fileName, required this.load});

  final String label;
  final String fileName;
  final Future<List<int>> Function(WidgetRef ref) load;

  @override
  ConsumerState<DocumentButton> createState() => _DocumentButtonState();
}

class _DocumentButtonState extends ConsumerState<DocumentButton> {
  bool _busy = false;

  Future<void> _run() async {
    if (_busy) return;
    setState(() => _busy = true);
    final messenger = ScaffoldMessenger.of(context);
    try {
      final bytes = await widget.load(ref);
      await ref.read(documentSharerProvider).sharePdf(bytes, widget.fileName);
    } catch (e) {
      if (mounted) messenger.showSnackBar(SnackBar(content: Text(errorMessage(context, e))));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => TktSecondaryButton(
    label: _busy ? AppLocalizations.of(context).preparingDocument : widget.label,
    icon: Icons.download_rounded,
    onPressed: _busy ? null : _run,
  );
}
