import '../../../core/format/formatters.dart';

/// Event card data from `GET /events`. Field names mirror docs/mobile/03-api-contract.md.
class EventSummary {
  const EventSummary({
    required this.id,
    required this.slug,
    required this.name,
    required this.status,
    required this.isBookable,
    required this.isSoldOut,
    required this.location,
    this.startsOn,
    this.startTime,
    this.endsOn,
    this.dateLabel,
    this.coverImageUrl,
    this.bannerImageUrl,
    this.priceFrom,
  });

  factory EventSummary.fromJson(Map<String, dynamic> json) => EventSummary(
        id: (json['id'] as num).toInt(),
        slug: json['slug'] as String,
        name: json['name'] as String? ?? '',
        status: json['status'] as String? ?? 'upcoming',
        isBookable: json['is_bookable'] as bool? ?? false,
        isSoldOut: json['is_sold_out'] as bool? ?? false,
        location: json['location'] as String? ?? '',
        startsOn: Dates.parseDate(json['starts_on']),
        startTime: json['start_time'] as String?,
        endsOn: Dates.parseDate(json['ends_on']),
        dateLabel: json['date_label'] as String?,
        coverImageUrl: json['cover_image_url'] as String?,
        bannerImageUrl: json['banner_image_url'] as String?,
        priceFrom: Money.fromJson(json['price_from']),
      );

  final int id;
  final String slug;
  final String name;
  final String status;
  final bool isBookable;
  final bool isSoldOut;
  final String location;
  final DateTime? startsOn;
  final String? startTime;
  final DateTime? endsOn;
  final String? dateLabel;
  final String? coverImageUrl;
  final String? bannerImageUrl;
  final Money? priceFrom;

  bool get hasEnded => status == 'ended';
}

class TicketType {
  const TicketType({
    required this.id,
    required this.name,
    required this.isAvailable,
    required this.isSoldOut,
    required this.isCouple,
    required this.maxQuantity,
    this.label,
    this.description,
    this.price,
    this.currentPrice,
    this.discountLabel,
    this.discountEndsAt,
  });

  factory TicketType.fromJson(Map<String, dynamic> json) {
    final discount = json['discount'] as Map?;
    final quantity = (json['quantity'] as Map?) ?? const {};
    return TicketType(
      id: (json['id'] as num).toInt(),
      name: json['name'] as String? ?? '',
      label: json['label'] as String?,
      description: json['description'] as String?,
      isAvailable: json['is_available'] as bool? ?? false,
      isSoldOut: json['status'] == 'sold_out',
      isCouple: json['is_couple'] as bool? ?? false,
      maxQuantity: (quantity['max'] as num?)?.toInt() ?? 1,
      price: Money.fromJson(json['price']),
      currentPrice: Money.fromJson(json['current_price']),
      discountLabel: discount?['label'] as String?,
      discountEndsAt: discount == null ? null : DateTime.tryParse('${discount['ends_at']}'),
    );
  }

  final int id;
  final String name;
  final String? label;
  final String? description;
  final bool isAvailable;
  final bool isSoldOut;
  final bool isCouple;
  final int maxQuantity;
  final Money? price;
  final Money? currentPrice;
  final String? discountLabel;
  final DateTime? discountEndsAt;

  bool get isDiscounted => price != null && currentPrice != null && currentPrice!.amount < price!.amount;
}

class LineupArtist {
  const LineupArtist({required this.name, this.imageUrl, this.performanceTime});

  factory LineupArtist.fromJson(Map<String, dynamic> json) => LineupArtist(
        name: json['artist_name'] as String? ?? '',
        imageUrl: json['image_url'] as String?,
        performanceTime: json['performance_time'] as String?,
      );

  final String name;
  final String? imageUrl;
  final String? performanceTime;
}

class EventDetails {
  const EventDetails({
    required this.summary,
    required this.houseRules,
    required this.lineup,
    required this.ticketTypes,
    required this.gallery,
    required this.requiresApproval,
    required this.hasFees,
    this.descriptionText,
    this.mapUrl,
    this.shareUrl,
  });

  factory EventDetails.fromJson(Map<String, dynamic> json) => EventDetails(
        summary: EventSummary.fromJson(json),
        descriptionText: json['description_text'] as String?,
        houseRules: ((json['house_rules'] as List?) ?? const []).map((e) => '$e').toList(),
        lineup: ((json['lineup'] as List?) ?? const []).map((e) => LineupArtist.fromJson((e as Map).cast())).toList(),
        ticketTypes: ((json['ticket_types'] as List?) ?? const []).map((e) => TicketType.fromJson((e as Map).cast())).toList(),
        gallery: ((json['gallery'] as List?) ?? const []).map((e) => '${(e as Map)['url']}').toList(),
        requiresApproval: json['requires_booking_approval'] as bool? ?? false,
        hasFees: ((json['fees'] as List?) ?? const []).isNotEmpty,
        mapUrl: json['map_url'] as String?,
        shareUrl: json['share_url'] as String?,
      );

  final EventSummary summary;
  final String? descriptionText;
  final List<String> houseRules;
  final List<LineupArtist> lineup;
  final List<TicketType> ticketTypes;
  final List<String> gallery;
  final bool requiresApproval;
  final bool hasFees;
  final String? mapUrl;
  final String? shareUrl;
}
