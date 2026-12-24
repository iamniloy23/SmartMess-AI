import 'package:flutter_test/flutter_test.dart';
import 'package:latlong2/latlong.dart';
import 'package:smartmess_ai/api_client.dart';
import 'package:smartmess_ai/osm_place_search.dart';

void main() {
  setUp(OpenStreetMapPlaceSearch.resetCacheForTesting);

  test('parses Bangladesh results and caches normalized queries', () async {
    var requestCount = 0;
    String? requestedQuery;
    final search = OpenStreetMapPlaceSearch(
      baseUrl: 'https://nominatim.openstreetmap.org',
      minimumRequestInterval: Duration.zero,
      searchRequest: (query) async {
        requestCount++;
        requestedQuery = query;
        return {
          'results': [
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
          ],
        };
      },
    );

    final firstResults = await search.search('Dhanmondi, Dhaka');
    final cachedResults = await search.search('  dhanmondi, dhaka  ');

    expect(requestCount, 1);
    expect(requestedQuery, 'Dhanmondi, Dhaka');
    expect(firstResults, hasLength(1));
    expect(cachedResults, same(firstResults));
    expect(firstResults.single.displayName, 'Dhanmondi, Dhaka, Bangladesh');
    expect(firstResults.single.primaryName, 'Dhanmondi');
    expect(firstResults.single.secondaryName, 'Dhaka, Bangladesh');
    expect(firstResults.single.position, const LatLng(23.7465, 90.376));
  });

  test('rejects searches shorter than two characters', () async {
    var requestCount = 0;
    final search = OpenStreetMapPlaceSearch(
      baseUrl: 'https://nominatim.openstreetmap.org',
      minimumRequestInterval: Duration.zero,
      searchRequest: (_) async {
        requestCount++;
        return const {'results': []};
      },
    );

    await expectLater(
      search.search(' '),
      throwsA(isA<OsmPlaceSearchException>()),
    );
    expect(requestCount, 0);
  });

  test('reports the shared API rate limit clearly', () async {
    final search = OpenStreetMapPlaceSearch(
      baseUrl: 'https://nominatim.openstreetmap.org',
      minimumRequestInterval: Duration.zero,
      searchRequest: (_) async => throw const SmartMessApiException(
        429,
        'rate limited',
      ),
    );

    await expectLater(
      search.search('Dhanmondi'),
      throwsA(
        isA<OsmPlaceSearchException>().having(
          (error) => error.message,
          'message',
          contains('wait a moment'),
        ),
      ),
    );
  });
}
