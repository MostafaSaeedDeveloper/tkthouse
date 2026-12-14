/// Event-staff scanner models. Every value here comes from the Laravel staff API (`/api/v1/staff`); the app never
/// decides whether a ticket is valid.
library;

class StaffEvent {
  const StaffEvent({required this.id, required this.name, this.date, this.time, this.location});

  factory StaffEvent.fromJson(Map<String, dynamic> j) => StaffEvent(
        id: (j['id'] as num).toInt(),
        name: '${j['name'] ?? ''}',
        date: j['date'] as String?,
        time: j['time'] as String?,
        location: j['location'] as String?,
      );

  final int id;
  final String name;
  final String? date;
  final String? time;
  final String? location;
}

class StaffSession {
  const StaffSession({required this.name, required this.events, this.tokenExpiresAt});

  factory StaffSession.fromJson(Map<String, dynamic> j) => StaffSession(
        name: '${j['name'] ?? ''}',
        events: [for (final e in (j['events'] as List? ?? const [])) StaffEvent.fromJson((e as Map).cast())],
        tokenExpiresAt: DateTime.tryParse('${j['token_expires_at'] ?? ''}'),
      );

  final String name;
  final List<StaffEvent> events;
  final DateTime? tokenExpiresAt;

  StaffEvent? event(int id) => events.where((e) => e.id == id).firstOrNull;
}

/// What the door shows. [ready] is the lookup answer for a valid ticket that is not checked in yet: nothing has
/// changed on the server, and the staff member must press "Check in" (the same two steps as the website scanner).
/// The next six come from the server; the rest describe why there is no server answer — and in every one of those
/// cases the person is NOT admitted.
enum ScanResultKind {
  ready,
  admitted,
  alreadyCheckedIn,
  canceled,
  refunded,
  wrongEvent,
  invalid,
  offline,
  timeout,
  sessionExpired,
  eventNotPermitted,
  rateLimited,
  scannerDisabled,
  error;

  /// Only a server "admitted" answer lets someone in.
  bool get admits => this == ScanResultKind.admitted;

  /// No answer from the server: the outcome is unknown and the person must not be let in on this scan.
  bool get noServerAnswer => const {offline, timeout, error, scannerDisabled, rateLimited}.contains(this);

  static ScanResultKind fromServer(String? result) => switch (result) {
        'ready' => ready,
        'admitted' => admitted,
        'already_checked_in' => alreadyCheckedIn,
        'canceled' => canceled,
        'refunded' => refunded,
        'wrong_event' => wrongEvent,
        'not_found' => invalid,
        _ => error,
      };
}

/// The minimum the door needs (no e-mail, phone or order data; the server does not send them).
class ScannedTicket {
  const ScannedTicket({required this.ticketNumber, this.holderName, this.ticketType, this.eventName, this.status, this.checkedInAt, this.refundNote});

  factory ScannedTicket.fromJson(Map<String, dynamic> j) => ScannedTicket(
        ticketNumber: '${j['ticket_number'] ?? ''}',
        holderName: j['holder_name'] as String?,
        ticketType: j['ticket_type'] as String?,
        eventName: j['event_name'] as String?,
        status: j['status'] as String?,
        checkedInAt: DateTime.tryParse('${j['checked_in_at'] ?? ''}')?.toLocal(),
        refundNote: j['refund_note'] as String?,
      );

  final String ticketNumber;
  final String? holderName;
  final String? ticketType;
  final String? eventName;
  final String? status;
  final DateTime? checkedInAt;
  final String? refundNote;
}

class ScanOutcome {
  const ScanOutcome(this.kind, {this.ticket, required this.at, this.retryAfterSeconds});

  final ScanResultKind kind;
  final ScannedTicket? ticket;
  final DateTime at;
  final int? retryAfterSeconds;
}

class StaffCounts {
  const StaffCounts({this.checkedIn = 0, this.remaining = 0, this.canceled = 0, this.refunded = 0, this.rejectedScans = 0});

  factory StaffCounts.fromJson(Map<String, dynamic> j) {
    int n(String k) => (j[k] as num?)?.toInt() ?? 0;
    return StaffCounts(checkedIn: n('checked_in'), remaining: n('remaining'), canceled: n('canceled'), refunded: n('refunded'), rejectedScans: n('rejected_scans'));
  }

  final int checkedIn;
  final int remaining;
  final int canceled;
  final int refunded;
  final int rejectedScans;
}

class RecentScan {
  const RecentScan({required this.id, required this.kind, this.at, this.ticketNumber, this.byMe = false});

  factory RecentScan.fromJson(Map<String, dynamic> j) => RecentScan(
        id: (j['id'] as num).toInt(),
        kind: ScanResultKind.fromServer(j['result'] as String?),
        at: DateTime.tryParse('${j['at'] ?? ''}')?.toLocal(),
        ticketNumber: j['ticket_number'] as String?,
        byMe: j['by_me'] == true,
      );

  final int id;
  final ScanResultKind kind;
  final DateTime? at;
  final String? ticketNumber;
  final bool byMe;
}

class StaffSummary {
  const StaffSummary({required this.counts, required this.recent, required this.page, required this.lastPage, required this.total, this.countedAt});

  factory StaffSummary.fromJson(Map<String, dynamic> j) {
    final meta = (j['recent_meta'] as Map?)?.cast<String, dynamic>() ?? const {};
    return StaffSummary(
      counts: StaffCounts.fromJson((j['counts'] as Map?)?.cast() ?? const {}),
      recent: [for (final r in (j['recent'] as List? ?? const [])) RecentScan.fromJson((r as Map).cast())],
      page: (meta['page'] as num?)?.toInt() ?? 1,
      lastPage: (meta['last_page'] as num?)?.toInt() ?? 1,
      total: (meta['total'] as num?)?.toInt() ?? 0,
      countedAt: DateTime.tryParse('${j['counted_at'] ?? ''}')?.toLocal(),
    );
  }

  final StaffCounts counts;
  final List<RecentScan> recent;
  final int page;
  final int lastPage;
  final int total;
  final DateTime? countedAt;

  bool get hasMore => page < lastPage;
}
