import 'dart:io';

import 'package:path_provider/path_provider.dart';
import 'package:share_plus/share_plus.dart';

/// Saves a downloaded PDF to the app's private temporary folder and opens the system share sheet (save to Files,
/// print, send). Nothing is written to shared storage, so no storage permission is needed on Android or iOS.
class DocumentSharer {
  const DocumentSharer();

  Future<void> sharePdf(List<int> bytes, String fileName) async {
    final dir = await getTemporaryDirectory();
    final safeName = fileName.replaceAll(RegExp(r'[^A-Za-z0-9._-]'), '_');
    final file = File('${dir.path}/$safeName');
    await file.writeAsBytes(bytes, flush: true);
    await SharePlus.instance.share(
      ShareParams(
        files: [XFile(file.path, mimeType: 'application/pdf')],
        fileNameOverrides: [safeName],
      ),
    );
  }
}
