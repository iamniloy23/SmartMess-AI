import 'dart:async';

import 'package:flutter/material.dart';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'api_client.dart';

class SmartMessNotifications {
  SmartMessNotifications._();

  static const FlutterSecureStorage _storage = FlutterSecureStorage();
  static const String _permissionAskedKey =
      'smartmess_notification_permission_asked';
  static bool _initialized = false;
  static bool _permissionGranted = false;
  static StreamSubscription<String>? _registrationSubscription;
  static StreamSubscription<RemoteMessage>? _foregroundMessageSubscription;
  static final GlobalKey<ScaffoldMessengerState> messengerKey =
      GlobalKey<ScaffoldMessengerState>();

  static Future<void> initialize() async {
    if (_initialized) return;

    try {
      await Firebase.initializeApp();
      _initialized = true;

      final alreadyAsked =
          await _storage.read(key: _permissionAskedKey) == 'true';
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
        final settings =
            await FirebaseMessaging.instance.getNotificationSettings();
        _permissionGranted =
            settings.authorizationStatus == AuthorizationStatus.authorized;
      }

      await _registrationSubscription?.cancel();
      _registrationSubscription =
          FirebaseMessaging.instance.onRegistered.listen(
        (installationId) => _registerIdentifier(installationId, 'fid'),
        onError: (Object error) {
          // Registration is best-effort; persistent in-app notices remain available.
        },
      );

      await _foregroundMessageSubscription?.cancel();
      _foregroundMessageSubscription = FirebaseMessaging.onMessage.listen(
        _showForegroundNotice,
        onError: (Object error) {
          // Foreground display is best-effort; the saved in-app notice remains available.
        },
      );
    } catch (_) {
      // Keep the rest of SmartMess usable if Firebase setup is temporarily unavailable.
    }
  }

  static void _showForegroundNotice(RemoteMessage message) {
    final title = message.notification?.title?.trim();
    final body = message.notification?.body?.trim();
    if ((title == null || title.isEmpty) && (body == null || body.isEmpty)) {
      return;
    }

    final messenger = messengerKey.currentState;
    if (messenger == null) return;

    messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(
        SnackBar(
          content: Text(
            [
              if (title != null && title.isNotEmpty) title,
              if (body != null && body.isNotEmpty) body,
            ].join('\\n'),
          ),
          duration: const Duration(seconds: 5),
          behavior: SnackBarBehavior.floating,
        ),
      );
  }

  static Future<void> registerForCurrentStudent() async {
    if (!_initialized ||
        !_permissionGranted ||
        _registrationSubscription == null ||
        smartMessApi.token == null) {
      return;
    }

    try {
      // The FID is delivered asynchronously through the onRegistered stream.
      await FirebaseMessaging.instance.register();
    } catch (_) {
      // The next authenticated app session will retry registration.
    }
  }

  static Future<void> _registerIdentifier(
    String identifier,
    String identifierType,
  ) async {
    if (!_initialized ||
        !_permissionGranted ||
        smartMessApi.token == null ||
        identifier.isEmpty) {
      return;
    }

    try {
      await smartMessApi.put('/devices/fcm-token', {
        'identifier': identifier,
        'identifier_type': identifierType,
        'platform': 'android',
      });
    } catch (_) {
      // A later FID callback or authenticated app session retries registration.
    }
  }

  static Future<void> dispose() async {
    await _registrationSubscription?.cancel();
    await _foregroundMessageSubscription?.cancel();
    _registrationSubscription = null;
    _foregroundMessageSubscription = null;
  }
}
