import 'dart:ui' show ImageFilter;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/format/formatters.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../demo/demo_notice.dart';
import '../../../ui/buttons.dart';
import '../../../ui/price_text.dart';
import '../../../ui/quantity_stepper.dart';
import '../../../ui/states.dart';
import '../../../ui/status_badge.dart';
import '../../../ui/tkt_image.dart';
import '../../checkout/application/checkout_controller.dart';
import '../data/event_models.dart';
import 'events_providers.dart';
import '../../../ui/bottom_safe_area.dart';

/// Event page with ticket selection built in: the customer picks quantities here and "Continue Booking" opens checkout
/// at the buyer step. Quantities live in the one [CheckoutController] for this event (the same state checkout uses),
/// and every amount shown comes from the server quote — the page never prices tickets itself.
class EventDetailsScreen extends ConsumerWidget {
  const EventDetailsScreen({super.key, required this.slug});

  final String slug;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final details = ref.watch(eventDetailsProvider(slug));

    return details.when(
      loading: () => Scaffold(appBar: AppBar(), body: const SingleChildScrollView(padding: EdgeInsets.all(TktSpace.page), child: EventListSkeleton(count: 1))),
      error: (e, _) => Scaffold(appBar: AppBar(), body: ErrorState(error: e, onRetry: () => ref.invalidate(eventDetailsProvider(slug)))),
      data: (event) => _EventDetailsView(slug: slug, event: event, onRefresh: () => ref.refresh(eventDetailsProvider(slug).future)),
    );
  }
}

class _EventDetailsView extends StatelessWidget {
  const _EventDetailsView({required this.slug, required this.event, required this.onRefresh});

  final String slug;
  final EventDetails event;
  final Future<void> Function() onRefresh;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final s = event.summary;
    final size = MediaQuery.sizeOf(context);
    final heroHeight = (size.width * 0.9).clamp(240.0, size.height * 0.55);
    final bookable = s.isBookable && !s.hasEnded;

    return Scaffold(
      body: RefreshIndicator(
        onRefresh: onRefresh,
        child: CustomScrollView(slivers: [
          SliverAppBar(
            pinned: true,
            expandedHeight: heroHeight,
            backgroundColor: TktColors.background,
            flexibleSpace: FlexibleSpaceBar(background: _Cover(url: s.bannerImageUrl ?? s.coverImageUrl)),
          ),
          SliverPadding(
            padding: const EdgeInsetsDirectional.fromSTEB(TktSpace.page, TktSpace.xs, TktSpace.page, TktSpace.lg),
            sliver: SliverList.list(children: [
              Wrap(spacing: TktSpace.xs, runSpacing: TktSpace.xxs, children: [
                if (s.hasEnded) StatusBadge(label: l10n.eventEnded),
                if (!s.hasEnded && s.isSoldOut) StatusBadge(label: l10n.soldOut, variant: BadgeVariant.danger),
                if (bookable && !s.isSoldOut) StatusBadge(label: l10n.onSale, variant: BadgeVariant.success),
              ]),
              const SizedBox(height: TktSpace.sm),
              Text(s.name, style: theme.textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w800, color: TktColors.text)),
              const SizedBox(height: TktSpace.md),
              _InfoRow(icon: Icons.calendar_today_rounded, text: _dateText(s, lang)),
              if (s.location.isNotEmpty) _InfoRow(icon: Icons.place_outlined, text: s.location),
              if (event.requiresApproval) ...[const SizedBox(height: TktSpace.sm), _Note(text: l10n.eventApprovalNote)],
              if (event.ticketTypes.isNotEmpty || bookable)
                _Section(
                  key: const Key('event-tickets'),
                  title: bookable ? l10n.chooseTickets : l10n.eventTickets,
                  children: [
                    if (bookable) const DemoNotice(DemoNoticeKind.snapshot),
                    _TicketSection(slug: slug, event: event, selectable: bookable),
                  ],
                ),
              if (s.hasEnded) ...[const SizedBox(height: TktSpace.lg), _Note(text: l10n.eventEndedNote, icon: Icons.event_busy_rounded)],
              if ((event.descriptionText ?? '').trim().isNotEmpty)
                _Section(title: l10n.eventAbout, children: [_ExpandableText(text: event.descriptionText!.trim())]),
              if (event.lineup.isNotEmpty) _Section(title: l10n.eventLineup, children: [_Lineup(artists: event.lineup)]),
              if (event.houseRules.isNotEmpty)
                _Section(title: l10n.eventHouseRules, children: [
                  for (final rule in event.houseRules)
                    Padding(
                      padding: const EdgeInsets.only(bottom: TktSpace.xs),
                      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        const Padding(padding: EdgeInsets.only(top: 7), child: Icon(Icons.circle, size: 6, color: TktColors.primary)),
                        const SizedBox(width: TktSpace.sm),
                        Expanded(child: Text(rule, style: theme.textTheme.bodyMedium)),
                      ]),
                    ),
                ]),
            ]),
          ),
        ]),
      ),
      bottomNavigationBar: bookable ? _BookingBar(slug: slug, event: event) : _ClosedBar(label: s.hasEnded ? l10n.eventEnded : l10n.bookingClosed),
    );
  }

  static String _dateText(EventSummary s, String lang) {
    final start = s.startsOn;
    if (start == null) return s.dateLabel ?? '';
    final end = s.endsOn;
    final days = end != null && end.isAfter(start) ? '${Dates.day(start, lang)} – ${Dates.day(end, lang)}' : Dates.day(start, lang);
    return [days, if (s.startTime != null) s.startTime!].join(' · ');
  }
}

/// The poster at its own aspect ratio (never cropped), over a blurred copy that fills the header.
class _Cover extends StatelessWidget {
  const _Cover({required this.url});

  final String? url;

  @override
  Widget build(BuildContext context) {
    final top = MediaQuery.paddingOf(context).top + kToolbarHeight * 0.6;
    return Stack(fit: StackFit.expand, children: [
      ImageFiltered(imageFilter: ImageFilter.blur(sigmaX: 24, sigmaY: 24), child: TktImage(url: url)),
      const ColoredBox(color: Color(0x99000000)),
      Padding(
        padding: EdgeInsets.fromLTRB(TktSpace.page, top, TktSpace.page, TktSpace.md),
        child: Semantics(image: true, child: TktImage(url: url, fit: BoxFit.contain, borderRadius: BorderRadius.circular(TktRadius.md))),
      ),
      const IgnorePointer(
        child: DecoratedBox(
          decoration: BoxDecoration(
            gradient: LinearGradient(
              begin: Alignment.topCenter,
              end: Alignment.bottomCenter,
              colors: [Color(0x66000000), Color(0x00000000), Color(0x00000000), TktColors.background],
              stops: [0, 0.25, 0.8, 1],
            ),
          ),
        ),
      ),
    ]);
  }
}

/* =================================================================== tickets */

class _TicketSection extends ConsumerWidget {
  const _TicketSection({required this.slug, required this.event, required this.selectable});

  final String slug;
  final EventDetails event;
  final bool selectable;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final open = event.ticketTypes.where((t) => t.isAvailable).toList();
    final closed = event.ticketTypes.where((t) => !t.isAvailable).toList();
    final state = selectable ? ref.watch(checkoutControllerProvider(slug)) : null;
    final ctrl = selectable ? ref.read(checkoutControllerProvider(slug).notifier) : null;

    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      if (selectable && open.isEmpty) EmptyState(icon: Icons.event_busy_rounded, title: l10n.soldOut, message: l10n.checkoutNoTicketsAvailable),
      for (final t in open) ...[
        _TicketOption(
          key: Key('ticket-${t.id}'),
          ticket: t,
          quantity: state?.quantities[t.id] ?? 0,
          onChanged: selectable && state?.ready == true ? (q) => ctrl!.setQuantity(t.id, q) : null,
        ),
        const SizedBox(height: TktSpace.sm),
      ],
      if (closed.isNotEmpty) _SoldOutGroup(tickets: closed, startOpen: open.isEmpty),
      if (event.hasFees) Padding(padding: const EdgeInsets.only(top: TktSpace.xs), child: Text(l10n.eventFees, style: theme.textTheme.bodySmall)),
    ]);
  }
}

class _TicketOption extends StatelessWidget {
  const _TicketOption({super.key, required this.ticket, required this.quantity, this.onChanged});

  final TicketType ticket;
  final int quantity;

  /// Null when the ticket cannot be selected (sold out, event closed).
  final ValueChanged<int>? onChanged;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final selected = quantity > 0;
    final available = ticket.isAvailable;
    final endsAt = ticket.discountEndsAt;
    final hint = ticket.isCouple ? l10n.quantityCoupleHint : l10n.ticketMaxPerOrder(ticket.maxQuantity);

    return AnimatedContainer(
      duration: TktDurations.fast,
      padding: const EdgeInsets.all(TktSpace.md),
      decoration: BoxDecoration(
        color: available ? TktColors.surface : TktColors.background,
        borderRadius: BorderRadius.circular(TktRadius.lg),
        border: Border.all(color: selected ? TktColors.primary : TktColors.line, width: selected ? 1.5 : 1),
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        if (ticket.label != null || ticket.isDiscounted || !available)
          Padding(
            padding: const EdgeInsets.only(bottom: TktSpace.xs),
            child: Wrap(spacing: TktSpace.xs, runSpacing: TktSpace.xxs, children: [
              if (ticket.label != null && available) StatusBadge(label: ticket.label!, variant: BadgeVariant.accent),
              if (ticket.isDiscounted && available) StatusBadge(label: ticket.discountLabel ?? l10n.limitedOffer, variant: BadgeVariant.warning),
              if (!available) StatusBadge(label: ticket.isSoldOut ? l10n.soldOut : l10n.bookingClosed, variant: BadgeVariant.danger),
            ]),
          ),
        Text(
          ticket.name,
          style: theme.textTheme.titleMedium?.copyWith(color: available ? TktColors.text : TktColors.textMuted, fontWeight: FontWeight.w600),
        ),
        if ((ticket.description ?? '').trim().isNotEmpty) ...[
          const SizedBox(height: TktSpace.xxs),
          Text(ticket.description!.trim(), style: theme.textTheme.bodySmall, maxLines: 3, overflow: TextOverflow.ellipsis),
        ],
        const SizedBox(height: TktSpace.xs),
        Row(crossAxisAlignment: CrossAxisAlignment.center, children: [
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              if (ticket.currentPrice != null)
                PriceText(
                  price: ticket.currentPrice!,
                  original: ticket.price,
                  freeLabel: l10n.free,
                  style: available ? null : theme.textTheme.titleMedium?.copyWith(color: TktColors.textMuted, decoration: TextDecoration.lineThrough),
                ),
              if (available) Text(hint, style: theme.textTheme.bodySmall),
              if (available && ticket.isDiscounted && endsAt != null)
                Text(l10n.offerEnds(Dates.dateTime(endsAt, lang)), style: theme.textTheme.bodySmall?.copyWith(color: TktColors.warning)),
            ]),
          ),
          if (onChanged != null) ...[
            const SizedBox(width: TktSpace.xs),
            QuantityStepper(
              value: quantity,
              max: ticket.isCouple ? 2 : ticket.maxQuantity,
              step: ticket.isCouple ? 2 : 1,
              enabled: available,
              onChanged: onChanged!,
              increaseLabel: l10n.quantityIncrease(ticket.name),
              decreaseLabel: l10n.quantityDecrease(ticket.name),
            ),
          ],
        ]),
      ]),
    );
  }
}

/// Sold-out types, folded away so they never push the bookable ones off screen. Never selectable.
class _SoldOutGroup extends StatefulWidget {
  const _SoldOutGroup({required this.tickets, required this.startOpen});

  final List<TicketType> tickets;
  final bool startOpen;

  @override
  State<_SoldOutGroup> createState() => _SoldOutGroupState();
}

class _SoldOutGroupState extends State<_SoldOutGroup> {
  late bool _open = widget.startOpen;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      InkWell(
        key: const Key('sold-out-toggle'),
        borderRadius: BorderRadius.circular(TktRadius.md),
        onTap: () => setState(() => _open = !_open),
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: TktSpace.sm),
          child: Row(children: [
            const Icon(Icons.block_rounded, size: 18, color: TktColors.textMuted),
            const SizedBox(width: TktSpace.sm),
            Expanded(child: Text(l10n.soldOutTickets(widget.tickets.length), style: Theme.of(context).textTheme.titleSmall?.copyWith(color: TktColors.textSoft))),
            Icon(_open ? Icons.expand_less_rounded : Icons.expand_more_rounded, color: TktColors.textMuted),
          ]),
        ),
      ),
      if (_open)
        for (final t in widget.tickets) ...[
          _TicketOption(key: Key('ticket-${t.id}'), ticket: t, quantity: 0),
          const SizedBox(height: TktSpace.sm),
        ],
    ]);
  }
}

/* =================================================================== sticky bars */

class _BookingBar extends ConsumerWidget {
  const _BookingBar({required this.slug, required this.event});

  final String slug;
  final EventDetails event;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final state = ref.watch(checkoutControllerProvider(slug));
    final ctrl = ref.read(checkoutControllerProvider(slug).notifier);
    final count = state.selectedCount;
    final quote = state.quote;

    final error = state.quoteError;
    if (error is ApiException && error.code == 'checkout_disabled') {
      // Booking in the app is switched off on the server: send the customer to the event's page on the website.
      final url = event.shareUrl == null ? null : Uri.tryParse(event.shareUrl!);
      final web = url != null && (url.scheme == 'https' || url.scheme == 'http');
      return BottomSafeArea(
        child: Container(
          key: const Key('booking-on-website'),
          padding: const EdgeInsets.fromLTRB(TktSpace.page, TktSpace.sm, TktSpace.page, TktSpace.sm),
          decoration: const BoxDecoration(color: TktColors.surface, border: Border(top: BorderSide(color: TktColors.line))),
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text(l10n.checkoutComingSoonBody, style: theme.textTheme.bodySmall),
            if (web) ...[
              const SizedBox(height: TktSpace.xs),
              TktSecondaryButton(label: l10n.bookOnWebsite, icon: Icons.open_in_new_rounded, onPressed: () => launchUrl(url, mode: LaunchMode.externalApplication)),
            ],
          ]),
        ),
      );
    }

    final Widget summary;
    if (count == 0) {
      summary = Text(l10n.selectTicketsToContinue, style: theme.textTheme.bodyMedium);
    } else if (state.quoteError != null && !state.quoting) {
      summary = Row(children: [
        Expanded(child: Text(errorMessage(context, state.quoteError!), maxLines: 2, overflow: TextOverflow.ellipsis, style: theme.textTheme.bodySmall?.copyWith(color: TktColors.danger))),
        TextButton(onPressed: ctrl.requote, child: Text(l10n.retry)),
      ]);
    } else {
      summary = Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
        Text('${l10n.checkoutPeople(count)} · ${l10n.ticketsSubtotal}', key: const Key('booking-count'), style: theme.textTheme.bodySmall, maxLines: 1, overflow: TextOverflow.ellipsis),
        if (state.quoting || quote == null)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 3),
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              const SizedBox.square(dimension: 14, child: CircularProgressIndicator(strokeWidth: 2)),
              const SizedBox(width: TktSpace.xs),
              Flexible(child: Text(l10n.checkoutUpdatingPrice, style: theme.textTheme.bodySmall)),
            ]),
          )
        else
          Text(
            quote.subtotal.format(lang),
            key: const Key('booking-subtotal'),
            style: theme.textTheme.titleMedium?.copyWith(color: TktColors.text, fontWeight: FontWeight.w800),
          ),
        Text(l10n.subtotalHint, style: theme.textTheme.labelSmall?.copyWith(color: TktColors.textMuted), maxLines: 2, overflow: TextOverflow.ellipsis),
      ]);
    }

    return BottomSafeArea(
      child: Container(
        padding: const EdgeInsets.fromLTRB(TktSpace.page, TktSpace.sm, TktSpace.page, TktSpace.sm),
        decoration: const BoxDecoration(color: TktColors.surface, border: Border(top: BorderSide(color: TktColors.line))),
        child: Semantics(
          liveRegion: true,
          child: LayoutBuilder(builder: (context, c) {
            final button = TktPrimaryButton(
              key: const Key('continue-booking'),
              label: l10n.continueBooking,
              expand: c.maxWidth < 340,
              onPressed: state.quoteCurrent
                  ? () {
                      if (ctrl.continueFromTickets()) context.push(Routes.checkout(slug));
                    }
                  : null,
            );
            // Narrow phones: the summary above a full-width button, so the label is never cut.
            if (c.maxWidth < 340) {
              return Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [summary, const SizedBox(height: TktSpace.xs), button]);
            }
            return Row(children: [
              Expanded(child: summary),
              const SizedBox(width: TktSpace.sm),
              ConstrainedBox(constraints: BoxConstraints(maxWidth: c.maxWidth * 0.5), child: button),
            ]);
          }),
        ),
      ),
    );
  }
}

class _ClosedBar extends StatelessWidget {
  const _ClosedBar({required this.label});

  final String label;

  @override
  Widget build(BuildContext context) => BottomSafeArea(
        child: Container(
          key: const Key('booking-closed'),
          padding: const EdgeInsets.symmetric(horizontal: TktSpace.page, vertical: TktSpace.md),
          decoration: const BoxDecoration(color: TktColors.surface, border: Border(top: BorderSide(color: TktColors.line))),
          child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
            const Icon(Icons.event_busy_rounded, size: 20, color: TktColors.textMuted),
            const SizedBox(width: TktSpace.sm),
            Flexible(child: Text(label, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: TktColors.textSoft))),
          ]),
        ),
      );
}

/* =================================================================== content pieces */

class _ExpandableText extends StatefulWidget {
  const _ExpandableText({required this.text});

  final String text;

  static const collapsedLines = 6;

  @override
  State<_ExpandableText> createState() => _ExpandableTextState();
}

class _ExpandableTextState extends State<_ExpandableText> {
  bool _expanded = false;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final style = Theme.of(context).textTheme.bodyLarge;
    return LayoutBuilder(builder: (context, constraints) {
      final painter = TextPainter(
        text: TextSpan(text: widget.text, style: style),
        maxLines: _ExpandableText.collapsedLines,
        textDirection: Directionality.of(context),
        textScaler: MediaQuery.textScalerOf(context),
      )..layout(maxWidth: constraints.maxWidth);
      final overflows = painter.didExceedMaxLines;
      painter.dispose();
      return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        AnimatedSize(
          duration: TktDurations.normal,
          alignment: AlignmentDirectional.topStart,
          child: Text(
            widget.text,
            style: style,
            maxLines: _expanded ? null : _ExpandableText.collapsedLines,
            overflow: _expanded ? TextOverflow.visible : TextOverflow.ellipsis,
          ),
        ),
        if (overflows || _expanded)
          TextButton(
            key: const Key('description-toggle'),
            style: TextButton.styleFrom(padding: EdgeInsets.zero, alignment: AlignmentDirectional.centerStart),
            onPressed: () => setState(() => _expanded = !_expanded),
            child: Text(_expanded ? l10n.showLess : l10n.readMore),
          ),
      ]);
    });
  }
}

class _InfoRow extends StatelessWidget {
  const _InfoRow({required this.icon, required this.text});

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: TktSpace.xs),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Padding(padding: const EdgeInsets.only(top: 2), child: Icon(icon, size: 18, color: TktColors.primary)),
          const SizedBox(width: TktSpace.sm),
          Expanded(child: Text(text, style: Theme.of(context).textTheme.bodyLarge?.copyWith(color: TktColors.text))),
        ]),
      );
}

class _Note extends StatelessWidget {
  const _Note({required this.text, this.icon = Icons.info_outline_rounded});

  final String text;
  final IconData icon;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.all(TktSpace.sm),
        decoration: BoxDecoration(color: TktColors.surfaceRaised, borderRadius: BorderRadius.circular(TktRadius.md)),
        child: Row(children: [
          Icon(icon, size: 18, color: TktColors.info),
          const SizedBox(width: TktSpace.sm),
          Expanded(child: Text(text, style: Theme.of(context).textTheme.bodySmall?.copyWith(color: TktColors.textSoft))),
        ]),
      );
}

class _Section extends StatelessWidget {
  const _Section({super.key, required this.title, required this.children});

  final String title;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: TktSpace.xl),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(title, style: Theme.of(context).textTheme.titleLarge),
          const SizedBox(height: TktSpace.sm),
          ...children,
        ]),
      );
}

/// Artist names as chips (wraps instead of a second, horizontal scroller).
class _Lineup extends StatelessWidget {
  const _Lineup({required this.artists});

  final List<LineupArtist> artists;

  @override
  Widget build(BuildContext context) => Wrap(
        spacing: TktSpace.xs,
        runSpacing: TktSpace.xs,
        children: [
          for (final a in artists)
            Container(
              padding: const EdgeInsetsDirectional.fromSTEB(4, 4, TktSpace.md, 4),
              decoration: BoxDecoration(color: TktColors.surfaceRaised, borderRadius: BorderRadius.circular(TktRadius.pill), border: Border.all(color: TktColors.line)),
              child: Row(mainAxisSize: MainAxisSize.min, children: [
                ClipOval(child: SizedBox.square(dimension: 32, child: TktImage(url: a.imageUrl))),
                const SizedBox(width: TktSpace.xs),
                Flexible(child: Text(a.name, style: Theme.of(context).textTheme.labelLarge?.copyWith(color: TktColors.text))),
              ]),
            ),
        ],
      );
}
