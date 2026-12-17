import 'dart:convert';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:http/http.dart' as http;

String _defaultApiUrl() {
  const configuredUrl = String.fromEnvironment('SMARTMESS_API_URL');

  if (configuredUrl.isNotEmpty) {
    return configuredUrl;
  }

  // Use the deployed Railway API by default.
  return 'https://smartmess-api-production.up.railway.app/api';
}

class SmartMessApiClient {
  SmartMessApiClient({String? baseUrl, http.Client? client})
      : baseUrl = (baseUrl ?? _defaultApiUrl()).replaceAll(RegExp(r'/$'), ''),
        _client = client ?? http.Client();

  final String baseUrl;
  final http.Client _client;
  final FlutterSecureStorage _secureStorage = FlutterSecureStorage();

  static const String _tokenStorageKey = 'smartmess_access_token';

  String? token;

  Map<String, String> get _headers => {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        if (token != null) 'Authorization': 'Bearer $token',
      };

  /// Restore a previously authenticated session from encrypted device storage.
  Future<void> restoreToken() async {
    token = await _secureStorage.read(key: _tokenStorageKey);
  }

  Future<void> _saveTokenFromResponse(Map<String, dynamic> result) async {
    final issuedToken = result['token']?.toString();

    if (issuedToken == null || issuedToken.trim().isEmpty) {
      throw const FormatException('The server did not return a session token.');
    }

    await _secureStorage.write(
      key: _tokenStorageKey,
      value: issuedToken,
    );
    token = issuedToken;
  }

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
  }) {
    return post('/auth/register', {
      'role': 'student',
      'full_name': fullName,
      'login_id': loginId,
      'email': email,
      'phone': phone,
      'password': password,
    });
  }

  Future<Map<String, dynamic>> verifyRegistration({
    required String challengeId,
    required String otp,
  }) async {
    final result = await post('/auth/verify-registration', {
      'challenge_id': challengeId,
      'otp': otp,
    });
    await _saveTokenFromResponse(result);
    return result;
  }

  Future<Map<String, dynamic>> requestPasswordReset({
    required String identity,
  }) {
    return post('/auth/forgot-password', {
      'identity': identity,
      'method': 'email',
    });
  }

  Future<Map<String, dynamic>> resetPassword({
    required String challengeId,
    required String otp,
    required String newPassword,
  }) {
    return post('/auth/reset-password', {
      'challenge_id': challengeId,
      'otp': otp,
      'new_password': newPassword,
    });
  }

  Future<Map<String, dynamic>> requestContactChange({
    required String contactType,
    required String value,
  }) {
    return post('/me/contact/request', {
      'contact_type': contactType,
      'value': value,
    });
  }

  Future<Map<String, dynamic>> verifyContactChange({
    required String contactType,
    required String challengeId,
    required String otp,
  }) {
    return post('/me/contact/verify', {
      'contact_type': contactType,
      'challenge_id': challengeId,
      'otp': otp,
    });
  }

  Future<Map<String, dynamic>> updatePhoneNumber(String value) {
    return post('/me/contact/phone', {'value': value});
  }

  Future<Map<String, dynamic>> login(
    String identity,
    String password,
  ) async {
    final result = await post('/auth/login', {
      'identity': identity,
      'password': password,
    });

    await _saveTokenFromResponse(result);
    return result;
  }

  /// Remove the local session token from memory and encrypted storage.
  Future<void> clearToken() async {
    token = null;
    await _secureStorage.delete(key: _tokenStorageKey);
  }

  /// Invalidate the server token when possible, then always clear the local one.
  Future<void> logout() async {
    try {
      if (token != null && token!.isNotEmpty) {
        await post('/auth/logout', {}).timeout(const Duration(seconds: 6));
      }
    } finally {
      await clearToken();
    }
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
