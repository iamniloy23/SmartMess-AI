# Firebase Cloud Messaging setup for SmartMess Android

The application uses Firebase Cloud Messaging (FCM) HTTP v1. The app's Android package identifier remains `com.example.mobile_app`.

## Firebase Android app configuration

1. Open the Firebase console and create/select the SmartMess Firebase project.
2. Add an Android app with package name exactly `com.example.mobile_app`.
3. Download the Android `google-services.json` file.
4. Place it at `mobile_app/android/app/google-services.json` in your local checkout.
5. Do not rename the package identifier. The Google Services Gradle plugin matches the Firebase Android app by application ID.
6. Run `flutter pub get` and build the Android app.

The JSON file contains Firebase app identifiers and API configuration, not the server service-account private key. It is still project configuration and should be handled according to the team's repository policy.

## Server-side FCM credentials

1. In Firebase/Google Cloud, enable the Firebase Cloud Messaging API for the project.
2. Create or select a service account with permission to send FCM messages.
3. Generate a service-account JSON key only if required by the deployment's credential process.
4. Grant the service account the Firebase Cloud Messaging API Admin role (or a project role containing `cloudmessaging.messages.create`).
5. Store the complete JSON in Railway as a protected environment variable named `FCM_SERVICE_ACCOUNT_JSON` on the intended environment and API service.
6. Never commit this service-account JSON, private key, or OAuth access token to GitHub.
7. Redeploy the backend only after the PR is reviewed and merged and the Product Owner separately authorizes deployment.

If `FCM_SERVICE_ACCOUNT_JSON` is absent, notices are still saved to the existing in-app notifications table. Push delivery is reported as unavailable/failed and cannot roll back a saved notice.

## Permission and registration behavior

- On first app launch, the app requests Android notification permission through Firebase Messaging.
- The app stores a local flag after the permission response and does not repeatedly prompt on later launches.
- A student who grants permission registers the Firebase Installation ID (FID) after student authentication/session restoration. The app uses the Firebase Messaging `onRegistered` callback and `register()` API.
- FID changes are synchronized to the authenticated student's own device-registration endpoint. Legacy registration tokens remain supported during migration.
- Notification messages received while the app is in the foreground are shown in an in-app banner. When the Android app is in the background, Android displays the notification payload.
- Students who deny permission continue to receive persistent in-app notices.

## Local verification

From the repository root:

```bash
cd mobile_app
flutter pub get
flutter analyze
flutter test
flutter build apk --debug
```

The Android build requires the Firebase `google-services.json` file. Backend push delivery additionally requires the protected Railway service-account environment variable. Neither credential is committed to this repository.
