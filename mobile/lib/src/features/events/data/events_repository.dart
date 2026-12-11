import '../../../core/network/api_client.dart';
import '../../../core/network/paginated.dart';
import 'event_models.dart';

enum EventsWhen { upcoming, previous }

class EventsRepository {
  const EventsRepository(this._api);

  final ApiClient _api;

  Future<Paginated<EventSummary>> list({EventsWhen when = EventsWhen.upcoming, String? query, int page = 1, int perPage = 12}) async {
    final json = await _api.get('events', query: {'when': when.name, 'q': query, 'page': page, 'per_page': perPage});
    return Paginated.fromJson(json, EventSummary.fromJson);
  }

  Future<List<EventSummary>> featured() async {
    final json = await _api.get('events/featured');
    return ((json['data'] as List?) ?? const []).map((e) => EventSummary.fromJson((e as Map).cast())).toList();
  }

  Future<EventDetails> details(String slug) async {
    final json = await _api.get('events/${Uri.encodeComponent(slug)}');
    return EventDetails.fromJson((json['data'] as Map).cast());
  }
}
