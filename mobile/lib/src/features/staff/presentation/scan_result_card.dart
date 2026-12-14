import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../data/staff_models.dart';

/// Colour, icon and headline per result. Green appears ONLY for a server "admitted"; "ready" (found, not checked in
/// yet) is blue, so nobody mistakes a lookup for an admission.
({Color color, IconData icon, String title}) scanResultStyle(AppLocalizations l10n, ScanOutcome o) => switch (o.kind) {
      ScanResultKind.ready => (color: TktColors.info, icon: Icons.confirmation_number_rounded, title: l10n.scanResultReady),
      ScanResultKind.admitted => (color: TktColors.success, icon: Icons.check_circle_rounded, title: l10n.scanResultAdmitted),
      ScanResultKind.alreadyCheckedIn => (color: TktColors.warning, icon: Icons.replay_circle_filled_rounded, title: l10n.scanResultAlreadyCheckedIn),
      ScanResultKind.canceled => (color: TktColors.danger, icon: Icons.block_rounded, title: l10n.scanResultCanceled),
      ScanResultKind.refunded => (color: TktColors.danger, icon: Icons.money_off_rounded, title: l10n.scanResultRefunded),
      ScanResultKind.wrongEvent => (color: TktColors.danger, icon: Icons.event_busy_rounded, title: l10n.scanResultWrongEvent),
      ScanResultKind.invalid => (color: TktColors.danger, icon: Icons.qr_code_2_rounded, title: l10n.scanResultInvalid),
      ScanResultKind.offline => (color: TktColors.danger, icon: Icons.wifi_off_rounded, title: l10n.scanResultOffline),
      ScanResultKind.timeout => (color: TktColors.danger, icon: Icons.hourglass_disabled_rounded, title: l10n.scanResultTimeout),
      ScanResultKind.sessionExpired => (color: TktColors.danger, icon: Icons.lock_clock_rounded, title: l10n.scanResultSessionExpired),
      ScanResultKind.eventNotPermitted => (color: TktColors.danger, icon: Icons.lock_rounded, title: l10n.scanResultEventNotPermitted),
      ScanResultKind.rateLimited => (color: TktColors.danger, icon: Icons.speed_rounded, title: l10n.scanResultRateLimited(o.retryAfterSeconds ?? 60)),
      ScanResultKind.scannerDisabled => (color: TktColors.danger, icon: Icons.power_settings_new_rounded, title: l10n.scanResultDisabled),
      ScanResultKind.error => (color: TktColors.danger, icon: Icons.error_rounded, title: l10n.scanResultError),
    };

/// The answer for the person at the door: big, coloured, minimal data (name, type, ticket number).
class ScanResultCard extends StatelessWidget {
  const ScanResultCard({super.key, required this.outcome, this.onContinue, this.onCheckIn, this.busy = false});

  final ScanOutcome outcome;
  final VoidCallback? onContinue;

  /// Shown only for a [ScanResultKind.ready] answer: the explicit staff action that checks the ticket in.
  final VoidCallback? onCheckIn;

  /// A check-in request is in flight: both buttons are disabled.
  final bool busy;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final style = scanResultStyle(l10n, outcome);
    final t = outcome.ticket;
    final locale = Localizations.localeOf(context).toLanguageTag();
    String time(DateTime d) => DateFormat.Hm(locale).format(d);

    final details = <(String, String)>[
      if (t?.holderName case final String n when n.isNotEmpty) (l10n.scanHolder, n),
      if (t?.ticketType case final String type when type.isNotEmpty) (l10n.scanTicketType, type),
      if (t != null && t.ticketNumber.isNotEmpty) (l10n.scanTicketNumber, t.ticketNumber),
    ];

    return Semantics(
      liveRegion: true,
      container: true,
      child: Container(
        key: Key('scan-result-${outcome.kind.name}'),
        width: double.infinity,
        padding: const EdgeInsets.all(TktSpace.md),
        decoration: BoxDecoration(
          color: style.color.withValues(alpha: 0.16),
          borderRadius: BorderRadius.circular(TktRadius.lg),
          border: Border.all(color: style.color, width: 2),
        ),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
          Row(children: [
            Icon(style.icon, color: style.color, size: 40),
            const SizedBox(width: TktSpace.sm),
            Expanded(child: Text(style.title, style: theme.textTheme.titleLarge?.copyWith(color: style.color, fontWeight: FontWeight.w800))),
          ]),
          if (outcome.kind == ScanResultKind.alreadyCheckedIn && t?.checkedInAt != null) ...[
            const SizedBox(height: TktSpace.xs),
            Text(l10n.scanResultCheckedInAt(time(t!.checkedInAt!)), style: theme.textTheme.titleMedium),
          ],
          if (outcome.kind == ScanResultKind.wrongEvent && (t?.eventName?.isNotEmpty ?? false)) ...[
            const SizedBox(height: TktSpace.xs),
            Text(l10n.scanResultWrongEventDetail(t!.eventName!), style: theme.textTheme.titleMedium),
          ],
          if (outcome.kind == ScanResultKind.refunded && (t?.refundNote?.isNotEmpty ?? false)) ...[
            const SizedBox(height: TktSpace.xs),
            Text(t!.refundNote!, style: theme.textTheme.bodyMedium),
          ],
          for (final (label, value) in details)
            Padding(
              padding: const EdgeInsets.only(top: TktSpace.xs),
              child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                SizedBox(width: 96, child: Text(label, style: theme.textTheme.bodySmall?.copyWith(color: TktColors.textMuted))),
                Expanded(child: Text(value, style: theme.textTheme.bodyLarge, textDirection: label == l10n.scanTicketNumber ? TextDirection.ltr : null)),
              ]),
            ),
          if (outcome.kind == ScanResultKind.ready && onCheckIn != null) ...[
            const SizedBox(height: TktSpace.md),
            SizedBox(
              width: double.infinity,
              child: FilledButton.icon(
                key: const Key('scan-check-in'),
                style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(56)),
                onPressed: busy ? null : onCheckIn,
                icon: const Icon(Icons.how_to_reg_rounded),
                label: Text(l10n.scanCheckIn),
              ),
            ),
            if (onContinue != null) ...[
              const SizedBox(height: TktSpace.xs),
              SizedBox(
                width: double.infinity,
                child: OutlinedButton(key: const Key('scan-continue'), onPressed: busy ? null : onContinue, child: Text(l10n.scanNotNow)),
              ),
            ],
          ] else if (onContinue != null) ...[
            const SizedBox(height: TktSpace.md),
            SizedBox(
              width: double.infinity,
              child: FilledButton.icon(
                key: const Key('scan-continue'),
                onPressed: busy ? null : onContinue,
                icon: const Icon(Icons.qr_code_scanner_rounded),
                label: Text(l10n.scanContinue),
              ),
            ),
          ],
        ]),
      ),
    );
  }
}
