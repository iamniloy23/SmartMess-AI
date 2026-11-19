import 'dart:convert';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:http/http.dart' as http;

String _defaultApiUrl() {
  const configuredUrl = String.fromEnvironment('SMARTMESS_API_URL');

  if (configuredUrl.isNotEmpty) {
    return configuredUrl;
  }

  // Chrome running on your Mac.
  if (kIsWeb) {
    return 'http://127.0.0.1:8000/api';
  }

  // Android emulator.
  return 'http://10.0.2.2:8000/api';
}

class SmartMessApiClient {
  SmartMessApiClient({String? baseUrl, http.Client? client})
      : baseUrl = (baseUrl ?? _defaultApiUrl()).replaceAll(RegExp(r'/$'), ''),
        _client = client ?? http.Client();

  final String baseUrl;
  final http.Client _client;

  String? token;

  Map<String, String> get _headers => {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        if (token != null) 'Authorization': 'Bearer $token',
      };

  Future<Map<String, dynamic>> get(String path) => _send('GET', path);

  Future<Map<String, dynamic>> post(
    String path,
    Map<String, dynamic> body,
  ) =>
      _send('POST', path, body: body);

  Future<Map<String, dynamic>> put(
    String path,
    Map<String, dynamic> body,
  ) =>
      _send('PUT', path, body: body);

  Future<Map<String, dynamic>> registerStudent({
    required String fullName,
    required String loginId,
    String? email,
    String? phone,
    required String password,
  }) async {
    final result = await post('/auth/register', {
      'role': 'student',
      'full_name': fullName,
      'login_id': loginId,
      'email': email,
      'phone': phone,
      'password': password,
    });

    token = result['token'] as String?;
    return result;
  }

  Future<Map<String, dynamic>> login(
    String loginId,
    String password,
  ) async {
    final result = await post('/auth/login', {
      'login_id': loginId,
      'password': password,
    });

    token = result['token'] as String?;
    return result;
  }

  void clearToken() {
    token = null;
  }

  Future<Map<String, dynamic>> _send(
    String method,
    String path, {
    Map<String, dynamic>? body,
  }) async {
    final uri = Uri.parse('$baseUrl$path');

    late http.Response response;

    switch (method) {
      case 'GET':
        response = await _client.get(uri, headers: _headers);
        break;

      case 'POST':
        response = await _client.post(
          uri,
          headers: _headers,
          body: jsonEncode(body ?? {}),
        );
        break;

      case 'PUT':
        response = await _client.put(
          uri,
          headers: _headers,
          body: jsonEncode(body ?? {}),
        );
        break;

      default:
        throw ArgumentError.value(
          method,
          'method',
          'Unsupported HTTP method',
        );
    }

    final decoded =
        response.body.isEmpty ? <String, dynamic>{} : jsonDecode(response.body);

    if (response.statusCode < 200 || response.statusCode >= 300) {
      final message = decoded is Map<String, dynamic>
          ? (decoded['error']?.toString() ?? 'Request failed')
          : 'Request failed';

      throw SmartMessApiException(
        response.statusCode,
        message,
      );
    }

    if (decoded is Map<String, dynamic>) {
      return decoded;
    }

    throw const FormatException(
      'API response must be a JSON object',
    );
  }

  void close() {
    _client.close();
  }
}

final smartMessApi = SmartMessApiClient();

class SmartMessApiException implements Exception {
  const SmartMessApiException(this.statusCode, this.message);

  final int statusCode;
  final String message;

  @override
  String toString() => 'SmartMessApiException($statusCode): $message';
}
