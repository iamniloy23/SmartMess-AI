import 'dart:async';

import 'package:latlong2/latlong.dart';

import 'api_client.dart';

typedef OsmPlaceSearchRequest = Future<Map<String, dynamic>> Function(
  String query,
);

class OsmPlaceSearchResult {
  const OsmPlaceSearchResult({
    required this.displayName,
    required this.position,
  });

  final String displayName;
  final LatLng position;

  String get primaryName => displayName.split(',').first.trim();

  String get secondaryName {
    final parts = displayName.split(',');
    return parts.length > 1 ? parts.skip(1).join(',').trim() : '';
  }
}

class OsmPlaceSearchException implements Exception {
  const OsmPlaceSearchException(this.message);

  final String message;

  @override
  String toString() => message;
}

class OpenStreetMapPlaceSearch {
  OpenStreetMapPlaceSearch({
    required String baseUrl,
    OsmPlaceSearchRequest? searchRequest,
    Duration minimumRequestInterval = const Duration(seconds: 1),
  })  : _baseUrl = baseUrl.replaceFirst(RegExp(r'/$'), ''),
        _searchRequest = searchRequest ?? _requestThroughSmartMessApi,
        _minimumRequestInterval = minimumRequestInterval;

  static final Map<String, List<OsmPlaceSearchResult>> _queryCache = {};
  static DateTime? _lastRequestStartedAt;
  static Future<void> _rateLimitQueue = Future<void>.value();

  final String _baseUrl;
  final OsmPlaceSearchRequest _searchRequest;
  final Duration _minimumRequestInterval;

  static Future<Map<String, dynamic>> _requestThroughSmartMessApi(
    String query,
  ) {
    final path =
        '/maps/places/search?q=' + Uri.encodeQueryComponent(query);
    return smartMessApi.get(path);
  }

  Future<List<OsmPlaceSearchResult>> search(String query) async {
    final normalizedQuery = query.trim().replaceAll(RegExp(r'\s+'), ' ');
    if (normalizedQuery.length < 2) {
      throw const OsmPlaceSearchException(
        'Enter at least two characters to search.',
      );
    }

    final cacheKey = _baseUrl + '|' + normalizedQuery.toLowerCase();
    final cachedResults = _queryCache[cacheKey];
    if (cachedResults != null) return cachedResults;

    await _reserveRequestSlot();

    late final Map<String, dynamic> response;
    try {
      response = await _searchRequest(normalizedQuery);
    } on SmartMessApiException catch (error) {
      if (error.statusCode == 429) {
        throw const OsmPlaceSearchException(
          'Place search is busy. Please wait a moment and try again.',
        );
      }
      throw OsmPlaceSearchException(
        'Place search is unavailable right now (' +
            error.statusCode.toString() + ').',
      );
    } on TimeoutException {
      throw const OsmPlaceSearchException(
        'Place search timed out. Check your connection and try again.',
      );
    } catch (_) {
      throw const OsmPlaceSearchException(
        'Place search failed. Check your connection and try again.',
      );
    }

    final dynamic decoded = response['results'];
    if (decoded is! List) {
      throw const OsmPlaceSearchException(
        'Place search returned an unexpected response. Please try again.',
      );
    }

    final results = <OsmPlaceSearchResult>[];
    for (final item in decoded) {
      if (item is! Map) continue;

      final latitude = double.tryParse(item['lat']?.toString() ?? '');
      final longitude = double.tryParse(item['lon']?.toString() ?? '');
      final displayName = item['display_name']?.toString().trim() ?? '';

      if (latitude == null ||
          longitude == null ||
          !latitude.isFinite ||
          !longitude.isFinite ||
          latitude < -90 ||
          latitude > 90 ||
          longitude < -180 ||
          longitude > 180 ||
          displayName.isEmpty) {
        continue;
      }

      results.add(
        OsmPlaceSearchResult(
          displayName: displayName,
          position: LatLng(latitude, longitude),
        ),
      );
    }

    final immutableResults = List<OsmPlaceSearchResult>.unmodifiable(results);
    _queryCache[cacheKey] = immutableResults;
    return immutableResults;
  }

  Future<void> _reserveRequestSlot() {
    final nextRequest = _rateLimitQueue.then((_) async {
      final lastRequest = _lastRequestStartedAt;
      if (lastRequest != null) {
        final elapsed = DateTime.now().difference(lastRequest);
        final remaining = _minimumRequestInterval - elapsed;
        if (remaining > Duration.zero) {
          await Future<void>.delayed(remaining);
        }
      }
      _lastRequestStartedAt = DateTime.now();
    });

    _rateLimitQueue = nextRequest;
    return nextRequest;
  }

  static void resetCacheForTesting() {
    _queryCache.clear();
    _lastRequestStartedAt = null;
    _rateLimitQueue = Future<void>.value();
  }
}
