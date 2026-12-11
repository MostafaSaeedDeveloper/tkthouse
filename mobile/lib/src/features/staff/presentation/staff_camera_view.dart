import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/theme/tkt_tokens.dart';

/// Builds the camera area. [onCode] receives each decoded QR value; [onCameraProblem] is told when the camera is
/// unavailable or permission is denied (the screen then offers manual entry). Replaced in widget tests, where no
/// camera exists.
typedef StaffCameraViewBuilder = Widget Function(BuildContext context, {required ValueChanged<String> onCode, required ValueChanged<bool> onCameraProblem});

final staffCameraViewProvider = Provider<StaffCameraViewBuilder>(
  (ref) => (context, {required onCode, required onCameraProblem}) => NativeQrCameraView(onCode: onCode, onCameraProblem: onCameraProblem),
);

/// Native camera preview (CameraX + ML Kit on Android, AVFoundation + Vision on iOS, via `mobile_scanner`). QR codes
/// only. Frames are decoded on the device; nothing is recorded or uploaded — only the decoded text goes to the server.
class NativeQrCameraView extends StatefulWidget {
  const NativeQrCameraView({super.key, required this.onCode, required this.onCameraProblem});

  final ValueChanged<String> onCode;
  final ValueChanged<bool> onCameraProblem;

  @override
  State<NativeQrCameraView> createState() => _NativeQrCameraViewState();
}

class _NativeQrCameraViewState extends State<NativeQrCameraView> {
  final _controller = MobileScannerController(formats: const [BarcodeFormat.qrCode], detectionSpeed: DetectionSpeed.normal, detectionTimeoutMs: 400);

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  void _onDetect(BarcodeCapture capture) {
    for (final b in capture.barcodes) {
      final v = b.rawValue;
      if (v != null && v.trim().isNotEmpty) {
        widget.onCode(v);
        return;
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return LayoutBuilder(builder: (context, c) {
      final side = (c.biggest.shortestSide * 0.7).clamp(180.0, 340.0);
      final window = Rect.fromCenter(center: c.biggest.center(Offset.zero), width: side, height: side);
      return Stack(fit: StackFit.expand, children: [
        MobileScanner(
          controller: _controller,
          onDetect: _onDetect,
          scanWindow: window,
          errorBuilder: (context, error) {
            WidgetsBinding.instance.addPostFrameCallback((_) => widget.onCameraProblem(true));
            final denied = error.errorCode == MobileScannerErrorCode.permissionDenied;
            return _CameraProblem(
              message: denied ? l10n.scanCameraDenied : l10n.scanCameraUnavailable,
              onRetry: () async {
                widget.onCameraProblem(false);
                await _controller.start();
              },
            );
          },
        ),
        IgnorePointer(child: CustomPaint(painter: _FramePainter(window))),
        Positioned(
          left: 0,
          right: 0,
          bottom: TktSpace.md,
          child: Text(l10n.scanAimHint, textAlign: TextAlign.center, style: const TextStyle(color: Colors.white, shadows: [Shadow(blurRadius: 4)])),
        ),
        PositionedDirectional(
          top: TktSpace.sm,
          end: TktSpace.sm,
          child: ValueListenableBuilder<MobileScannerState>(
            valueListenable: _controller,
            builder: (context, state, _) => state.error != null || !state.isInitialized
                ? const SizedBox.shrink() // no camera controls while the camera is not running
                : Column(children: [
              if (state.torchState != TorchState.unavailable)
                IconButton.filled(
                  key: const Key('scan-torch'),
                  tooltip: l10n.scanTorch,
                  onPressed: _controller.toggleTorch,
                  icon: Icon(state.torchState == TorchState.on ? Icons.flash_on_rounded : Icons.flash_off_rounded),
                ),
              const SizedBox(height: TktSpace.xs),
              if ((state.availableCameras ?? 2) > 1)
                IconButton.filled(
                  key: const Key('scan-switch-camera'),
                  tooltip: l10n.scanSwitchCamera,
                  onPressed: () => _controller.switchCamera(),
                  icon: const Icon(Icons.cameraswitch_rounded),
                ),
            ]),
          ),
        ),
      ]);
    });
  }
}

class _CameraProblem extends StatelessWidget {
  const _CameraProblem({required this.message, required this.onRetry});

  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) => ColoredBox(
        color: TktColors.surface,
        child: Center(
          child: Padding(
            padding: const EdgeInsets.all(TktSpace.lg),
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              const Icon(Icons.no_photography_outlined, size: 48, color: TktColors.textMuted),
              const SizedBox(height: TktSpace.sm),
              Text(message, key: const Key('scan-camera-problem'), textAlign: TextAlign.center),
              const SizedBox(height: TktSpace.md),
              OutlinedButton(onPressed: onRetry, child: Text(AppLocalizations.of(context).retry)),
            ]),
          ),
        ),
      );
}

class _FramePainter extends CustomPainter {
  _FramePainter(this.window);

  final Rect window;

  @override
  void paint(Canvas canvas, Size size) {
    final shade = Paint()..color = Colors.black.withValues(alpha: 0.45);
    canvas.drawPath(
      Path.combine(PathOperation.difference, Path()..addRect(Offset.zero & size), Path()..addRRect(RRect.fromRectAndRadius(window, const Radius.circular(16)))),
      shade,
    );
    final corner = Paint()
      ..color = TktColors.primary
      ..strokeWidth = 5
      ..style = PaintingStyle.stroke
      ..strokeCap = StrokeCap.round;
    const l = 28.0;
    final r = window;
    for (final (p, dx, dy) in [(r.topLeft, 1.0, 1.0), (r.topRight, -1.0, 1.0), (r.bottomLeft, 1.0, -1.0), (r.bottomRight, -1.0, -1.0)]) {
      canvas.drawLine(p, p + Offset(l * dx, 0), corner);
      canvas.drawLine(p, p + Offset(0, l * dy), corner);
    }
  }

  @override
  bool shouldRepaint(_FramePainter old) => old.window != window;
}
