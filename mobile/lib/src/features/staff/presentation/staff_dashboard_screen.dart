import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../demo/demo_notice.dart';
import '../../../ui/states.dart';
import '../application/staff_controllers.dart';
import '../data/staff_models.dart';
import 'scan_result_card.dart';

/// Door summary for one event. Every number is counted by the server (all scanners, website and app); the phone only
/// shows them. Pull to refresh; recent scans load page by page.
class StaffDashboardScreen extends ConsumerWidget {
  const StaffDashboardScreen({super.key, required this.eventId, this.fromScanner = false});

  final int eventId;

  /// Opened from the scanner: "Open scanner" goes back to it instead of stacking a second camera.
  final bool fromScanner;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final auth = ref.watch(staffSessionProvider);
    final event = auth is StaffSignedIn ? auth.session.event(eventId) : null;
    if (event == null) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (context.mounted) context.go(Routes.staff);
      });
      return const Scaffold(body: Center(child: CircularProgressIndicator()));
    }
    final summary = ref.watch(staffSummaryProvider(eventId));
    final last = ref.watch(scanControllerProvider(eventId)).outcome;
    final locale = Localizations.localeOf(context).toLanguageTag();
    String time(DateTime d) => DateFormat.Hms(locale).format(d);

    return Scaffold(
      appBar: AppBar(
        title: Text(l10n.staffDashboard),
        actions: [
          IconButton(
            key: const Key('dash-refresh'),
            tooltip: l10n.retry,
            icon: const Icon(Icons.refresh_rounded),
            onPressed: () => ref.read(staffSummaryProvider(eventId).notifier).refresh(),
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () => ref.read(staffSummaryProvider(eventId).notifier).refresh(),
        child: ListView(padding: const EdgeInsets.all(TktSpace.page), children: [
          const DemoNotice(DemoNoticeKind.scanner),
          Text(event.name, style: Theme.of(context).textTheme.titleLarge),
          const SizedBox(height: TktSpace.sm),
          Wrap(spacing: TktSpace.sm, runSpacing: TktSpace.sm, children: [
            OutlinedButton.icon(
              key: const Key('dash-open-scanner'),
              onPressed: () => fromScanner ? context.pop() : context.pushReplacement(Routes.staffScan(eventId)),
              icon: const Icon(Icons.qr_code_scanner_rounded),
              label: Text(l10n.dashOpenScanner),
            ),
            OutlinedButton.icon(
              key: const Key('dash-switch-event'),
              onPressed: () => context.go(Routes.staff),
              icon: const Icon(Icons.swap_horiz_rounded),
              label: Text(l10n.staffSwitchEvent),
            ),
          ]),
          const SizedBox(height: TktSpace.md),
          switch (summary) {
            AsyncData(:final value) || AsyncLoading(:final value?) => _Summary(eventId: eventId, summary: value, time: time, loading: summary.isLoading),
            AsyncError(:final error) => ErrorState(error: error, onRetry: () => ref.read(staffSummaryProvider(eventId).notifier).refresh()),
            _ => const Padding(padding: EdgeInsets.all(TktSpace.xl), child: Center(child: CircularProgressIndicator())),
          },
          if (last != null) ...[
            const SizedBox(height: TktSpace.lg),
            Text(l10n.dashLastResult, style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: TktSpace.xs),
            ScanResultCard(outcome: last),
          ],
        ]),
      ),
    );
  }
}

class _Summary extends ConsumerWidget {
  const _Summary({required this.eventId, required this.summary, required this.time, required this.loading});

  final int eventId;
  final StaffSummary summary;
  final String Function(DateTime) time;
  final bool loading;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final c = summary.counts;
    Widget tile(String key, String label, int value, Color color) => Expanded(
          child: Card(
            margin: EdgeInsets.zero,
            child: Padding(
              padding: const EdgeInsets.all(TktSpace.md),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('$value', key: Key('dash-$key'), style: theme.textTheme.headlineMedium?.copyWith(color: color, fontWeight: FontWeight.w800)),
                Text(label, style: theme.textTheme.bodySmall),
              ]),
            ),
          ),
        );
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Row(children: [
        tile('checked-in', l10n.dashCheckedIn, c.checkedIn, TktColors.success),
        const SizedBox(width: TktSpace.sm),
        tile('remaining', l10n.dashRemaining, c.remaining, TktColors.text),
      ]),
      const SizedBox(height: TktSpace.sm),
      Row(children: [
        tile('rejected', l10n.dashRejected, c.rejectedScans, TktColors.danger),
        const SizedBox(width: TktSpace.sm),
        tile('canceled', l10n.dashCanceled, c.canceled, TktColors.textSoft),
        const SizedBox(width: TktSpace.sm),
        tile('refunded', l10n.dashRefunded, c.refunded, TktColors.textSoft),
      ]),
      if (summary.countedAt != null) ...[
        const SizedBox(height: TktSpace.xs),
        Text(l10n.dashUpdatedAt(time(summary.countedAt!)), key: const Key('dash-counted-at'), style: theme.textTheme.bodySmall),
      ],
      if (loading) const LinearProgressIndicator(),
      const SizedBox(height: TktSpace.lg),
      Text(l10n.dashRecent, style: theme.textTheme.titleMedium),
      const SizedBox(height: TktSpace.xs),
      if (summary.recent.isEmpty) Text(l10n.dashNoScans, style: theme.textTheme.bodyMedium),
      for (final r in summary.recent)
        _RecentRow(scan: r, time: time),
      if (summary.hasMore)
        Center(
          child: TextButton(
            key: const Key('dash-load-more'),
            onPressed: () => ref.read(staffSummaryProvider(eventId).notifier).loadMore(),
            child: Text(l10n.dashLoadMore),
          ),
        ),
    ]);
  }
}

class _RecentRow extends StatelessWidget {
  const _RecentRow({required this.scan, required this.time});

  final RecentScan scan;
  final String Function(DateTime) time;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final style = scanResultStyle(l10n, ScanOutcome(scan.kind, at: scan.at ?? DateTime.now()));
    return ListTile(
      key: Key('dash-recent-${scan.id}'),
      contentPadding: EdgeInsets.zero,
      dense: true,
      leading: Icon(style.icon, color: style.color),
      title: Text(style.title, maxLines: 1, overflow: TextOverflow.ellipsis),
      subtitle: Text(
        [if (scan.ticketNumber != null) '\u2066${scan.ticketNumber}\u2069', if (scan.at != null) time(scan.at!), if (scan.byMe) l10n.dashByMe].join(' · '),
      ),
    );
  }
}
