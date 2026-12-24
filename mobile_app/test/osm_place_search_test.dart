import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:latlong2/latlong.dart';
import 'package:smartmess_ai/osm_place_search.dart';

void main() {
  setUp(OpenStreetMapPlaceSearch.resetCacheForTesting);

  test('searches Bangladesh places and caches normalized queries', () async {
    var requestCount = 0;
    final client = MockClient((request) async {
      requestCount++;
      expect(request.url.host, 'nominatim.openstreetmap.org');
      expect(request.url.path, '/search');
      expect(request.url.queryParameters['countrycodes'], 'bd');
      expect(request.url.queryParameters['format'], 'jsonv2');
      final userAgent = request.headers.entries
          .firstWhere((entry) => entry.key.toLowerCase() == 'user-agent')
          .value;
      expect(userAgent, startsWith('SmartMessAI/'));

      return http.Response(
        jsonEncode([
          {
            'lat': '23.7465',
            'lon': '90.3760',
            'display_name': 'Dhanmondi, Dhaka, Bangladesh',
          },
          {
            'lat': '999',
            'lon': '90.4',
            'display_name': 'Invalid latitude',
          },
        ]),
        200,
        headers: const {'content-type': 'application/json'},
      );
    });

    final search = OpenStreetMapPlaceSearch(
      client: client,
      minimumRequestInterval: Duration.zero,
    );
    addTearDown(client.close);

    final firstResults = await search.search('Dhanmondi, Dhaka');
    final cachedResults = await search.search('  dhanmondi, dhaka  ');

    expect(requestCount, 1);
    expect(firstResults, hasLength(1));
    expect(cachedResults, same(firstResults));
    expect(firstResults.single.displayName, 'Dhanmondi, Dhaka, Bangladesh');
    expect(firstResults.single.primaryName, 'Dhanmondi');
    expect(firstResults.single.secondaryName, 'Dhaka, Bangladesh');
    expect(firstResults.single.position, const LatLng(23.7465, 90.376));
  });

  test('rejects searches shorter than two characters', () async {
    final client = MockClient((_) async {
      fail('A short search should not make a network request.');
    });
    final search = OpenStreetMapPlaceSearch(
      client: client,
      minimumRequestInterval: Duration.zero,
    );
    addTearDown(client.close);

    await expectLater(
      search.search(' '),
      throwsA(isA<OsmPlaceSearchException>()),
    );
  });
}
