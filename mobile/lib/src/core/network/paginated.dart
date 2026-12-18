/// A page of results from a Laravel paginated resource (`data` + `meta`).
class Paginated<T> {
  const Paginated({
    required this.items,
    required this.currentPage,
    required this.lastPage,
    required this.total,
  });

  factory Paginated.fromJson(Map<String, dynamic> json, T Function(Map<String, dynamic>) parse) {
    final meta = (json['meta'] as Map?)?.cast<String, dynamic>() ?? const {};
    return Paginated(
      items: ((json['data'] as List?) ?? const []).map((e) => parse((e as Map).cast<String, dynamic>())).toList(),
      currentPage: (meta['current_page'] as num?)?.toInt() ?? 1,
      lastPage: (meta['last_page'] as num?)?.toInt() ?? 1,
      total: (meta['total'] as num?)?.toInt() ?? 0,
    );
  }

  final List<T> items;
  final int currentPage;
  final int lastPage;
  final int total;

  bool get hasMore => currentPage < lastPage;
}
