import 'dart:async';

import 'package:flutter/services.dart' show HapticFeedback, FilteringTextInputFormatter;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../demo/demo_notice.dart';
import '../application/staff_controllers.dart';
import '../data/staff_models.dart';
import 'scan_result_card.dart';
import 'staff_camera_view.dart';

/// The door scanner for one event, in the same two steps as the website scanner: reading a QR (or typing a number) only
/// looks the ticket up; a valid ticket is checked in when staff press "Check in". Online only: the server alone
/// decides. While a request is in flight or a result is on screen, new camera frames are ignored. After an admission
/// scanning resumes automatically after [autoResumeAfter]; every rejection or missing answer waits for "Continue", so
/// it cannot be missed.
class StaffScannerScreen extends ConsumerStatefulWidget {
  const StaffScannerScreen({super.key, required this.eventId});

  final int eventId;

  static const autoResumeAfter = Duration(milliseconds: 1800);

  @override
  ConsumerState<StaffScannerScreen> createState() => _StaffScannerScreenState();
}

class _StaffScannerScreenState extends ConsumerState<StaffScannerScreen> {
  Timer? _resume;
  bool _cameraProblem = false;

  @override
  void dispose() {
    _resume?.cancel();
    super.dispose();
  }

  Future<void> _submit(String code, {bool manual = false}) async {
    _feedback(await ref.read(scanControllerProvider(widget.eventId).notifier).submit(code, manual: manual));
  }

  Future<void> _checkIn() async {
    _feedback(await ref.read(scanControllerProvider(widget.eventId).notifier).checkIn());
  }

  void _feedback(ScanOutcome? outcome) {
    if (outcome == null || !mounted) return;
    if (outcome.kind == ScanResultKind.ready) {
      unawaited(HapticFeedback.selectionClick());
    } else if (outcome.kind.admits) {
      unawaited(HapticFeedback.heavyImpact());
      _resume?.cancel();
      _resume = Timer(StaffScannerScreen.autoResumeAfter, () {
        if (mounted) ref.read(scanControllerProvider(widget.eventId).notifier).resume();
      });
    } else {
      unawaited(HapticFeedback.vibrate());
    }
  }

  void _continue() {
    _resume?.cancel();
    ref.read(scanControllerProvider(widget.eventId).notifier).resume();
  }

  Future<void> _manualEntry() async {
    final code = await showModalBottomSheet<String>(context: context, isScrollControlled: true, builder: (_) => const _ManualEntrySheet());
    if (code != null && code.trim().isNotEmpty) await _submit(code, manual: true);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final auth = ref.watch(staffSessionProvider);
    final scan = ref.watch(scanControllerProvider(widget.eventId));
    final event = auth is StaffSignedIn ? auth.session.event(widget.eventId) : null;
    final cameraBuilder = ref.watch(staffCameraViewProvider);

    if (auth is! StaffSignedIn || event == null) {
      // Signed out, session expired, or this event is not (or no longer) permitted: back to the staff home.
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) context.go(Routes.staff);
      });
      return const Scaffold(body: Center(child: CircularProgressIndicator()));
    }

    return Scaffold(
      resizeToAvoidBottomInset: false, // the manual-entry sheet moves above the keyboard by itself
      appBar: AppBar(
        title: Text(event.name, maxLines: 1, overflow: TextOverflow.ellipsis),
        actions: [
          IconButton(
            key: const Key('scan-open-dashboard'),
            tooltip: l10n.staffDashboard,
            icon: const Icon(Icons.bar_chart_rounded),
            onPressed: () => context.push(Routes.staffDashboard(widget.eventId), extra: const FromScanner()),
          ),
        ],
      ),
      body: Column(children: [
        if (scan.offline)
          Container(
            key: const Key('scan-offline-banner'),
            width: double.infinity,
            color: TktColors.danger,
            padding: const EdgeInsets.all(TktSpace.sm),
            child: Row(children: [
              const Icon(Icons.wifi_off_rounded, color: Colors.black),
              const SizedBox(width: TktSpace.xs),
              Expanded(child: Text(l10n.staffOfflineBanner, style: const TextStyle(color: Colors.black, fontWeight: FontWeight.w700))),
            ]),
          ),
        const Padding(padding: EdgeInsets.symmetric(horizontal: TktSpace.md), child: DemoNotice(DemoNoticeKind.scanner)),
        Expanded(
          child: LayoutBuilder(
            builder: (context, box) => Stack(fit: StackFit.expand, children: [
              cameraBuilder(
                context,
                onCode: (code) => _submit(code),
                onCameraProblem: (problem) {
                  if (mounted && problem != _cameraProblem) setState(() => _cameraProblem = problem);
                },
              ),
              if (scan.busy)
                ColoredBox(
                  color: Colors.black54,
                  child: Center(
                    child: Column(mainAxisSize: MainAxisSize.min, children: [
                      const CircularProgressIndicator(),
                      const SizedBox(height: TktSpace.sm),
                      Text(l10n.scanChecking, key: const Key('scan-checking')),
                    ]),
                  ),
                ),
              // The result sits over the preview, so it is seen at once; long content scrolls inside the card area.
              if (scan.outcome != null)
                Positioned(
                  left: TktSpace.md,
                  right: TktSpace.md,
                  bottom: TktSpace.md,
                  child: ConstrainedBox(
                    constraints: BoxConstraints(maxHeight: box.maxHeight - TktSpace.lg),
                    child: SingleChildScrollView(
                      child: Material(
                        color: TktColors.background,
                        borderRadius: BorderRadius.circular(TktRadius.lg),
                        child: ScanResultCard(outcome: scan.outcome!, onContinue: _continue, onCheckIn: _checkIn, busy: scan.busy),
                      ),
                    ),
                  ),
                ),
            ]),
          ),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(TktSpace.md, TktSpace.sm, TktSpace.md, 0),
          child: SizedBox(
            width: double.infinity,
            // Without a camera (denied / unavailable) manual entry becomes the main action.
            child: _cameraProblem
                ? FilledButton.icon(
                    key: const Key('scan-manual'),
                    onPressed: scan.busy || scan.showingResult ? null : _manualEntry,
                    icon: const Icon(Icons.keyboard_rounded),
                    label: Text(l10n.scanManualEntry),
                  )
                : OutlinedButton.icon(
                    key: const Key('scan-manual'),
                    onPressed: scan.busy || scan.showingResult ? null : _manualEntry,
                    icon: const Icon(Icons.keyboard_rounded),
                    label: Text(l10n.scanManualEntry),
                  ),
          ),
        ),
        SizedBox(height: MediaQuery.paddingOf(context).bottom + TktSpace.md),
      ]),
    );
  }
}

class _ManualEntrySheet extends StatefulWidget {
  const _ManualEntrySheet();

  @override
  State<_ManualEntrySheet> createState() => _ManualEntrySheetState();
}

class _ManualEntrySheetState extends State<_ManualEntrySheet> {
  final _controller = TextEditingController();

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return Padding(
      padding: EdgeInsets.only(left: TktSpace.page, right: TktSpace.page, top: TktSpace.lg, bottom: MediaQuery.viewInsetsOf(context).bottom + TktSpace.lg),
      child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text(l10n.scanManualEntry, style: Theme.of(context).textTheme.titleLarge),
        const SizedBox(height: TktSpace.md),
        TextField(
          key: const Key('scan-manual-field'),
          controller: _controller,
          autofocus: true,
          textDirection: TextDirection.ltr,
          maxLength: 64,
          inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[A-Za-z0-9\-]'))],
          decoration: InputDecoration(labelText: l10n.scanManualHint, counterText: ''),
          onSubmitted: (v) => Navigator.pop(context, v),
        ),
        const SizedBox(height: TktSpace.md),
        FilledButton(key: const Key('scan-manual-submit'), onPressed: () => Navigator.pop(context, _controller.text), child: Text(l10n.scanCheck)),
      ]),
    );
  }
}
