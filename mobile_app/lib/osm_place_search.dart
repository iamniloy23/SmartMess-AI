import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:latlong2/latlong.dart';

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
    http.Client? client,
    Duration minimumRequestInterval = const Duration(seconds: 1),
  })  : _client = client ?? http.Client(),
        _ownsClient = client == null,
        _minimumRequestInterval = minimumRequestInterval;

  static const String _userAgent =
      'SmartMessAI/1.2 (+https://smartmess-ai-public.vercel.app; contact: smartmessai@gmail.com)';

  static final Map<String, List<OsmPlaceSearchResult>> _queryCache = {};
  static DateTime? _lastRequestStartedAt;
  static Future<void> _rateLimitQueue = Future<void>.value();

  final http.Client _client;
  final bool _ownsClient;
  final Duration _minimumRequestInterval;

  Future<List<OsmPlaceSearchResult>> search(String query) async {
    final normalizedQuery = query.trim().replaceAll(RegExp(r'\s+'), ' ');
    if (normalizedQuery.length < 2) {
      throw const OsmPlaceSearchException(
        'Enter at least two characters to search.',
      );
    }

    final cacheKey = normalizedQuery.toLowerCase();
    final cachedResults = _queryCache[cacheKey];
    if (cachedResults != null) return cachedResults;

    await _reserveRequestSlot();

    final uri = Uri.https(
      'nominatim.openstreetmap.org',
      '/search',
      {
        'q': normalizedQuery,
        'format': 'jsonv2',
        'addressdetails': '1',
        'countrycodes': 'bd',
        'limit': '6',
      },
    );

    final response = await _client
        .get(
          uri,
          headers: const {
            'Accept': 'application/json',
            'Accept-Language': 'en',
            'User-Agent': _userAgent,
          },
        )
        .timeout(const Duration(seconds: 12));

    if (response.statusCode == 429) {
      throw const OsmPlaceSearchException(
        'Place search is temporarily busy. Please try again shortly.',
      );
    }
    if (response.statusCode != 200) {
      throw OsmPlaceSearchException(
        'Place search is unavailable right now (HTTP ${response.statusCode}).',
      );
    }

    final dynamic decoded;
    try {
      decoded = jsonDecode(response.body);
    } on FormatException {
      throw const OsmPlaceSearchException(
        'Place search returned an invalid response. Please try again.',
      );
    }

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

  void dispose() {
    if (_ownsClient) _client.close();
  }

  static void resetCacheForTesting() {
    _queryCache.clear();
    _lastRequestStartedAt = null;
    _rateLimitQueue = Future<void>.value();
  }
}
