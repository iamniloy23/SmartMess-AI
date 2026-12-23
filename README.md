# SmartMess AI - Starter Codebase

This repository is based on the 30-screen UI/UX PDF supplied for the SmartMess AI project.
It contains:

- `mobile/`: Flutter app for students and the Phase 2 security-guard interface.
- `manager_web/`: responsive manager dashboard and read-only kitchen monitor.
- `backend/`: PHP 8 REST API starter and MySQL schema.
- `ai/`: Python forecasting service (baseline first, Random Forest when sufficient history exists).
- `.github/workflows/ci.yml`: GitHub Actions checks for Flutter, JavaScript, PHP, and Python.

## Important implementation status

The mobile and web screens are **navigable UI prototypes using local/demo data**. A small API helper is included for future integration (`mobile/lib/api_client.dart` and `manager_web/assets/api.js`). Their buttons demonstrate the page flow and update local state, but they are not yet connected to the PHP API. The backend contains starter REST endpoints and the database schema; the AI forecast service runs independently. API integration, production authentication/session handling, full error states, and live hosting configuration are the next engineering tasks.

The UI prototype follows the 30 pages in the supplied PDF. The student movement-history and manager entry/exit pages show the Phase 2 state as in the design; the guard gate screen, manager audit/correction preview, and kitchen monitor are included as Phase 2 preview screens.

## 1. Student and guard mobile app

Flutter is not bundled with this repository. Install Flutter first, then create the platform folders and copy the source into a generated Flutter project:

```bash
flutter create smartmess_mobile
```

Copy these files into the generated project:

- Replace `lib/` with this repository's `mobile/lib/`
- Replace `pubspec.yaml` with this repository's `mobile/pubspec.yaml`
- Copy `mobile/test/widget_test.dart` into `test/`

Then run:

```bash
cd smartmess_mobile
flutter pub get
flutter run
```

On the login screen choose **Student** or **Security Guard**. Student sign-in opens the student shell; guard sign-in opens the Gate screen. Sample identity/password values are placeholders for UI demonstration only.

To build an Android APK:

```bash
flutter build apk --release
```

APK output: `build/app/outputs/flutter-apk/app-release.apk`.

## 2. Manager web dashboard

The manager web UI is static HTML/CSS/JavaScript and needs no package installation:

```bash
cd manager_web
python3 -m http.server 5500
```

Open http://localhost:5500. Use the prefilled demo form and click **Log in**. All sidebar pages can be opened. The Reports page contains a link to the read-only kitchen monitor. Data changes are held in browser memory and reset when the page is refreshed.

## 3. PHP API and MySQL

Requirements: PHP 8.2+ with PDO MySQL, and MySQL 8+.

1. Create/import the database:

```bash
mysql -u root -p < backend/database/schema.sql
```

2. Set environment variables (or copy `backend/.env.example` and configure your local environment). PHP does not load `.env` automatically in this starter, so export the variables in your terminal:

```bash
export DB_HOST=127.0.0.1
export DB_PORT=3306
export DB_NAME=smartmess_ai
export DB_USER=root
export DB_PASS=''
export APP_DEBUG=true
```

3. Start the API:

```bash
php -S 127.0.0.1:8000 backend/public/index.php
```

4. Health check:

```bash
curl http://127.0.0.1:8000/api/health
```

The API uses bearer tokens. Register a student or manager using `POST /api/auth/register`, then log in using `POST /api/auth/login`. The schema includes the later gate module as well. Before public deployment, replace the permissive CORS header with your exact web/mobile origins, use HTTPS, set `APP_DEBUG=false`, and keep database credentials outside the repository.

### Example registration

```bash
curl -X POST http://127.0.0.1:8000/api/auth/register \
  -H 'Content-Type: application/json' \
  -d '{"role":"manager","full_name":"Rahat Ahmed","login_id":"rahat","email":"manager@example.com","password":"ChangeMeNow123"}'
```

### API endpoints included

- `GET /api/health`
- `PUT /api/me` for profile updates; `POST /api/staff` for manager-created guard/kitchen staff accounts
- `POST /api/auth/register`, `POST /api/auth/login`, `POST /api/auth/logout`, `GET /api/me`
- `POST /api/messes`, `GET /api/messes`, `GET /api/messes/{MESS_CODE}`, `POST /api/messes/nearby`, `POST /api/messes/join`, `POST /api/messes/leave`
- `GET /api/messes/{MESS_ID}/members`, `GET /api/messes/{MESS_ID}/join-requests`
- `POST /api/join-requests/{membership_id}/review`, `POST /api/members/{membership_id}/remove`, `POST /api/members/{membership_id}/rent`
- `POST /api/rent-payments`, `GET /api/rent-payments`, `POST /api/rent-payments/{id}/review`
- `POST /api/expenses`, `GET /api/expenses`
- `POST /api/meal-plans`, `GET /api/meal-plans`, `POST /api/menus`, `GET /api/menus`, `POST /api/meal-records/actual`, `POST /api/ratings`
- `POST /api/cleaning-duties`, `GET /api/cleaning-duties`
- `POST /api/issues`, `GET /api/issues`, `POST /api/issues/{id}/reply`, `GET /api/notifications`
- Phase 2: `POST /api/gate-events`, `GET /api/gate-events`, `POST /api/gate-events/{id}/correct`, `GET /api/predictions`
- `GET /api/reports`

Nearby mess discovery uses `POST /api/messes/nearby` with the student's current `latitude`, `longitude` and `radius_km`. The API returns available messes within the requested radius, sorted by distance. The student's coordinates are used only for that request and are not stored. Managers set each mess's coordinates in Manager Portal → Manage mess; they can capture the current browser location while physically at the mess or enter coordinates manually. Existing messes without coordinates remain visible in normal name/address/Mess ID search but are omitted from Nearby results.

Some endpoints are a first implementation scaffold; add pagination, full input validation, audit logging for every sensitive change, and authorization tests before production use. The demo mobile and web page buttons are not yet wired to these endpoints.

## 4. AI forecast service

Requirements: Python 3.10+.

```bash
cd ai
python -m venv .venv
source .venv/bin/activate        # Windows: .venv\\Scripts\\activate
pip install -r requirements.txt
uvicorn app:app --reload --port 8001
```

Open http://127.0.0.1:8001/docs for the API documentation. `POST /predict` accepts planned count, active members, meal type, target date, and historical meal records. With limited history it uses a weekday show-up-ratio baseline; with at least 15 historical rows for that meal type it trains a small Random Forest. It always labels the result as decision support. The PHP API and frontends need a follow-up integration step to call this service and save the response in `predictions`.

Run tests:

```bash
pytest -q
```

## 5. GitHub and CI

Push this folder as the project root. The included workflow runs:

- Flutter analyze and widget test.
- Node syntax validation for the manager web JavaScript.
- PHP syntax checks.
- Python forecast tests.

Recommended team workflow:

1. Keep `main` protected.
2. Create one `feature/...` branch per task.
3. Commit small changes with useful messages.
4. Open a pull request.
5. Wait for CI checks and request one teammate review.
6. Merge only after checks pass.

The included workflow is CI. An optional SSH/VPS CD template is in `docs/deploy-ssh-template.yml`. Copy it to `.github/workflows/deploy.yml` only after choosing a VPS, then add the four named GitHub Secrets. It copies files; configure the PHP web root, MySQL credentials, HTTPS, and AI service on the server before exposing the app.

## Screen mapping

The original PDF's 30 pages map to the code as follows:

| PDF page | Screen | Code location |
|---:|---|---|
| 1 | Shared login / role choice | `mobile/lib/main.dart` |
| 2 | Student join a mess | `mobile/lib/student_pages.dart` |
| 3 | Student profile / leave mess | `student_pages.dart` |
| 4 | Student account / edit profile form | `main.dart` and `student_pages.dart` |
| 5 | Student menu drawer | `StudentShell` in `student_pages.dart` |
| 6 | Student home | `StudentHomePage` |
| 7 | Meal planning ON/OFF | `MealPlanPage` |
| 8 | Daily menu and history | `DailyMenuPage` |
| 9 | Meal rating | `RateMealPage` |
| 10 | Bills and expenses | `BillsPage` |
| 11 | My rent / submit payment | `RentPage` |
| 12 | Cleaning duty | `CleaningDutyPage` |
| 13 | Movement history empty state | `MovementHistoryPage` |
| 14 | Notifications | `NotificationsPage` |
| 15 | Report a problem | `ReportProblemPage` |
| 16-17 | Manager signup and login | `manager_web/assets/app.js` |
| 18 | Manager dashboard / forecast | `dashboard()` |
| 19 | Manage mess | `manageMess()` |
| 20 | Members and join requests | `members()` |
| 21 | Rent and payments | `rents()` |
| 22 | Shared bills | `bills()` |
| 23 | Meals and menu | `meals()` |
| 24 | Cleaning schedule | `cleaning()` |
| 25 | Manager entry/exit empty state / Phase 2 | `entryExit()` |
| 26 | Issues and comments | `issues()` |
| 27 | Reports and analytics | `reports()` |
| 28 | Guard gate interface / Phase 2 | `mobile/lib/guard_page.dart` |
| 29 | Manager gate audit and correction / Phase 2 | `gateAuditPreview()` |
| 30 | Kitchen read-only monitor / Phase 2 | `kitchen()` |

## AI receipt scanner setup

The receipt scan endpoint is called by the authenticated PHP API and protected by a shared service token. In Railway, set the same `AI_SERVICE_TOKEN` value on both the PHP backend service and the Python AI service. Keep it private and do not commit it to this repository. The Python AI Docker image installs Tesseract OCR with English and Bengali language data. The existing `AI_SERVICE_URL` variable should point from the backend to the AI service URL.


## Google Maps location picker setup

SmartMess uses Google Maps to let managers pin a mess location and students search around any selected place. The existing nearby API still calculates distances and does not store a student's selected search point.

Configure two separate, restricted client keys in Google Cloud:

1. **Manager Portal web key**: enable Maps JavaScript API and Places API (New). Restrict the key to Websites and add `https://smartmess-ai-manager.vercel.app/*` (plus your exact local development origin if needed). In the Railway API service, add the variable `GOOGLE_MAPS_WEB_API_KEY`. The `GET /api/maps/config` endpoint returns this browser key; Google must restrict it to the Manager Portal origin and the two APIs.
2. **Android app key**: enable Maps SDK for Android and Places API (New). Restrict the key to Android apps, package `com.example.mobile_app`, and the SHA-1 certificate fingerprint used to sign the APK. From the project, run `cd mobile_app/android && ./gradlew signingReport` and copy the SHA-1 for the signing configuration you use.

For a local Android build, set the key in the terminal (do not commit it):
```bash
export GOOGLE_MAPS_ANDROID_API_KEY="YOUR_RESTRICTED_ANDROID_KEY"
cd ~/Desktop/smartmess_ai_code/mobile_app
flutter pub get
flutter build apk --release --dart-define=GOOGLE_MAPS_ANDROID_API_KEY="$GOOGLE_MAPS_ANDROID_API_KEY"
```

For the GitHub Actions APK workflow to build an APK that can use the same Android-restricted key, add two repository Actions secrets:

- `GOOGLE_MAPS_ANDROID_API_KEY`: the Android key described above.
- `ANDROID_DEBUG_KEYSTORE_BASE64`: Base64 text of the same local debug keystore whose SHA-1 you allowed in Google Cloud. On your Mac, run `base64 -i ~/.android/debug.keystore | pbcopy`, then paste the clipboard value into this GitHub secret. This makes the CI APK use the same debug signing certificate as your local build, so the Android package + SHA-1 restriction matches.

If you do not set the keystore secret, GitHub uses a different runner debug certificate; an Android-restricted key set up for your Mac will not authenticate the CI APK. The workflow still builds, but the map may not load. Never commit either key or keystore to Git.

Google Maps Platform requires billing to be enabled for production keys. Pricing depends on the API and actual usage; the Maps SDK for Android currently has an unlimited no-cost usage cap, while web Dynamic Maps and Places have monthly free usage caps followed by pay-as-you-go charges. Set API restrictions, quotas and budget alerts before sharing the app widely.
