import 'dart:async';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'api_client.dart';

class SmartMessNotifications {
  SmartMessNotifications._();

  static const FlutterSecureStorage _storage = FlutterSecureStorage();
  static const String _permissionAskedKey = 'smartmess_notification_permission_asked';
  static bool _initialized = false;
  static bool _permissionGranted = false;
  static StreamSubscription<String>? _tokenSubscription;

  static Future<void> initialize() async {
    if (_initialized) return;

    try {
      await Firebase.initializeApp();
      _initialized = true;

      final alreadyAsked = await _storage.read(key: _permissionAskedKey) == 'true';
      if (!alreadyAsked) {
        final settings = await FirebaseMessaging.instance.requestPermission(
          alert: true,
          badge: true,
          sound: true,
          provisional: false,
        );
        _permissionGranted =
            settings.authorizationStatus == AuthorizationStatus.authorized;
        if (settings.authorizationStatus != AuthorizationStatus.notDetermined) {
          await _storage.write(key: _permissionAskedKey, value: 'true');
        }
      } else {
        final settings = await FirebaseMessaging.instance.getNotificationSettings();
        _permissionGranted =
            settings.authorizationStatus == AuthorizationStatus.authorized;
      }

      await _tokenSubscription?.cancel();
      _tokenSubscription = FirebaseMessaging.instance.onTokenRefresh.listen(
        (token) => _registerToken(token),
        onError: (Object error) {
          // Token refresh is best-effort; persistent in-app notices remain available.
        },
      );
    } catch (error) {
      // Firebase is optional until the Android app is registered/configured.
      // The rest of SmartMess must continue to work without push setup.
    }
  }

  static Future<void> registerForCurrentStudent() async {
    if (!_initialized || !_permissionGranted || smartMessApi.token == null) return;
    try {
      final token = await FirebaseMessaging.instance.getToken();
      if (token != null && token.isNotEmpty) {
        await _registerToken(token);
      }
    } catch (_) {
      // Keep the app usable when FCM registration is temporarily unavailable.
    }
  }

  static Future<void> _registerToken(String token) async {
    if (!_initialized || !_permissionGranted || smartMessApi.token == null) return;
    try {
      await smartMessApi.put('/devices/fcm-token', {
        'token': token,
        'platform': 'android',
      });
    } catch (_) {
      // The next app launch/session restore will retry token registration.
    }
  }

  static Future<void> dispose() async {
    await _tokenSubscription?.cancel();
    _tokenSubscription = null;
  }
}
