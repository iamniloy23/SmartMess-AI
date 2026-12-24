# Guard management, notices, FCM and capacity — API contract draft

Status: Draft for PM/API review  
Run: SMARTMESS-001  
Branch: feature/guard-notices-capacity  
Product Owner decisions: Q-001 and Q-002 approved on 2026-12-24

This document is an engineering draft on the feature branch. It does not change the local `.sdlc` task state or substitute for its blocked evidence collector.

## Common conventions

- Base path: `/api`.
- Authentication: existing bearer token authentication.
- Manager endpoints must call `manager_mess(manager_id)` and scope every read/write to the selected owned mess. The optional `X-Mess-Id` is an input selector, never proof of ownership.
- Student-facing endpoints derive the user ID from the authenticated token; never accept an arbitrary user ID as the owner of a device token or notification read.
- JSON errors use the existing `{ "error": "..." }` shape.
- New database objects are additive. Existing notification rows and historical gate records are preserved.

## Guard management

### Existing: `GET /staff`

Manager authentication. Returns guard rows for the authenticated manager's selected mess, including `staff_record_id` and `user_id`.

### New: `PUT /staff/{staff_record_id}/password`

Manager authentication; selected mess required/resolved with `manager_mess`.

Request:

```json
{ "new_password": "at-least-8-characters" }
```

Behavior:
- Verify that the staff record belongs to the selected mess and has `staff_role = guard`.
- Validate password length (minimum 8 characters).
- Store `password_hash` using `password_hash(..., PASSWORD_DEFAULT)`; never store or return plaintext.
- Revoke existing API tokens for the guard so sessions authenticated with the old password cannot continue.
- Do not reveal whether an unrelated user or another mess has a matching identifier.

Success: `200 { "ok": true, "message": "Guard password updated." }`  
Errors: `401` unauthenticated, `403` wrong role, `404` guard not assigned to selected mess, `422` invalid password.

### New: `DELETE /staff/{staff_record_id}`

Manager authentication; selected mess required/resolved with `manager_mess`.

Behavior:
- In a transaction, verify the guard assignment belongs to the selected mess, then delete only that `mess_staff` association.
- Never delete the `users` row or any `entry_exit_records`.
- If the guard has no remaining `mess_staff` assignments, revoke that guard's API tokens. If another assignment remains, do not revoke access to that other assignment.
- Return `history_preserved: true` for explicit confirmation.

Success: `200 { "ok": true, "history_preserved": true }`  
Errors: `401`, `403`, `404`.

### Guard session and assigned-mess selection

#### New: `GET /guard/messes`

Guard authentication. Returns every mess assignment belonging to the authenticated guard, including each mess ID, name and code. The app uses this list to let guards with multiple assignments choose the active mess. An account with no assignments receives an empty list and cannot read students or record events.

#### Updated: `GET /guard/members?mess_id={mess_id}` and `GET /gate-events?mess_id={mess_id}`

The selected mess ID must belong to that guard's `mess_staff` assignments. For backward compatibility, `mess_id` may be omitted only when the guard has exactly one assignment. Multiple assignments without a selection return `409` with `mess_selection_required: true`; a mess outside the guard's assignments returns `403`.

#### Updated: `POST /gate-events`

The request includes `mess_id`, `membership_id` and `event_type` when the guard has multiple assignments. The backend verifies both that the guard is assigned to that mess and that the membership is an active member of the same mess before writing the gate record. Single-assignment guards may omit `mess_id` for backward compatibility.

Guard login is rejected with `403` when the account has no remaining assignment. Removing one assignment preserves access to other assignments; removing the final assignment revokes sessions while preserving the user row and historical gate records.

## Manager notices

### New: `POST /notices`

Manager authentication; selected mess required/resolved with `manager_mess`.

Request examples:

Whole mess:
```json
{ "title": "Water supply", "body": "Water will be unavailable from 2 PM.", "target_type": "whole_mess" }
```

Floor:
```json
{ "title": "Floor maintenance", "body": "Keep the corridor clear.", "target_type": "floor", "floor_id": 12 }
```

Block:
```json
{ "title": "Block notice", "body": "Please check the notice board.", "target_type": "block", "block_id": 34 }
```

Individual student:
```json
{ "title": "Please contact the manager", "body": "Please visit the office.", "target_type": "individual_student", "student_id": 56 }
```

Rules:
- `title`: trimmed, non-empty, maximum 120 characters.
- `body`: trimmed, non-empty, maximum 2000 characters.
- `target_type` must be one of `whole_mess`, `floor`, `block`, `individual_student`.
- Validate a floor or block belongs to the manager's selected mess. For an individual target, validate an active student membership in that mess.
- Resolve recipients from active memberships in the selected mess only; use distinct student IDs. Floor and block targeting filters the corresponding membership columns.
- Persist one row per recipient in the existing `notifications` table inside a transaction.
- Commit persistent in-app notices before attempting FCM delivery. FCM failures must never roll back notices or change a successful save into a failed save response.
- No recipients: return `409` and do not create partial notifications.
- Return `201 { "ok": true, "recipients_count": N, "push_sent_count": S, "push_failed_count": F }`. Counts describe delivery attempts, not read state.

Errors: `401`, `403`, `404` for a target not belonging to the selected mess, `409` no eligible recipients, `422` invalid payload.

Existing `GET /notifications` and `POST /notifications/{id}/read` remain backward compatible and continue to supply the student's persistent in-app notice list.

## FCM device tokens

### New: `PUT /devices/fcm-token`

Student authentication only. The user ID comes from the bearer token.

Request for the current Firebase Installation ID flow:
```json
{
  "identifier": "<Firebase Installation ID>",
  "identifier_type": "fid",
  "platform": "android"
}
```

A legacy FCM registration token may be supplied as `identifier` with `identifier_type: "token"` during migration.

Behavior:
- Validate a non-empty identifier, supported identifier type (`fid` or `token`), and Android platform.
- Upsert the authenticated student's device identifier, refreshing last-seen and active state.
- Support multiple devices per student and FID changes.
- Never accept `user_id` or `mess_id` from the request.
- Store identifier rows in an additive table. Use a SHA-256 hash for uniqueness and index lookup; store the identifier only for server-side delivery.
- Send FIDs via the FCM HTTP v1 `message.fid` field and legacy registration tokens via `message.token`.
- Registration is optional when notification permission is denied or Firebase is unavailable.

Success: `200 { "ok": true }`.

### New: `DELETE /devices/fcm-token`

Student authentication only. Request body contains the caller's current `identifier` and `identifier_type`. Remove only the matching identifier owned by the authenticated user.

Success: `200 { "ok": true }`.

## FCM delivery and secrets

- Use Firebase Cloud Messaging HTTP v1.
- Server credentials are supplied only through protected Railway environment configuration (service-account JSON or equivalent protected individual fields); never commit a service-account file, private key, or token.
- Obtain OAuth access tokens server-side and send to active registered tokens for the notice recipient.
- Handle invalid/unregistered tokens by disabling them.
- Log delivery failures without logging raw device tokens, access tokens, or private-key material.
- If FCM credentials are absent or a delivery fails, keep the in-app notice and return the persisted recipient count with delivery failure counts.
- FCM was approved under DEC-001; this contract does not authorize paid Firebase services or production deployment.

## Capacity enforcement

### Existing: `POST /messes/join` — strengthen transaction

Request remains:
```json
{ "mess_code": "SM-EXAMPLE" }
```

Transaction and lock order:
1. Lock the authenticated student's `users` row (`FOR UPDATE`).
2. Confirm the student has no active membership in any mess.
3. Lock the target `messes` row by `mess_code` (`FOR UPDATE`).
4. Count memberships with `status = active` for that mess.
5. If active count is greater than or equal to capacity, roll back and return `409` without creating or changing a pending request.
6. Otherwise create/update the pending membership and commit.

Pending requests are never included in active-member counts.

Success remains `201 { "ok": true, "status": "pending" }`. Full mess: `409 { "error": "This mess is full and cannot accept new join requests." }`.

### Existing: `POST /join-requests/{membership_id}/review` — strengthen approval

Request remains:
```json
{ "decision": "approve" }
```

Transaction:
1. Resolve the manager's selected mess and identify the candidate student for the pending request.
2. Lock the student row first, preserving the existing cross-mess student serialization.
3. Lock the selected target mess row (`FOR UPDATE`). This serializes approvals by different students for the same mess.
4. Re-read and lock the pending request, verifying it still belongs to the manager's selected mess.
5. For approval only, reject with HTTP 409 if the student already has an active membership elsewhere.
6. Count active memberships for the selected mess while holding its row lock.
7. If active count is at capacity, roll back and return HTTP 409. The pending request remains pending and can be retried after a vacancy opens.
8. Otherwise activate the request and close the student's other pending requests as the existing behavior requires; commit.

The manager's reject decision remains available even when the mess is full. Counts include only active memberships. Lock ordering is consistently student row then mess row then membership rows for both new join requests and approvals.

## Versioning

- Update `mobile_app/pubspec.yaml` to `version: 1.2.1+13`.
- Preserve `applicationId = com.example.mobile_app`.
- Update any generated Android version references only if they are not derived from the Flutter version.

## Additive migration proposal

Add a `device_fcm_tokens` table with:
- `id` primary key;
- `user_id` foreign key to `users(id)` with cascade only when the user account itself is deleted;
- `token_hash CHAR(64)` unique;
- `token_value` stored for server delivery;
- `platform` (initially Android);
- `is_active`, `created_at`, `updated_at`, `last_seen_at`;
- indexes on `user_id, is_active`.

No change is required to the existing `notifications` table for notice persistence. The migration must not delete, rewrite, or backfill unrelated project data.

## Security and compatibility requirements

- All manager endpoints must check role and selected-mess ownership, including target-resource ownership.
- All student device-token operations must be scoped to the authenticated user.
- Password hashes use PHP's `password_hash`; password changes invalidate existing sessions.
- Guard removal deletes only the selected `mess_staff` assignment and preserves the user row and all historical gate records.
- Existing notification list/read endpoints and existing success responses remain compatible.
- No production deployment or destructive migration is included in this work.
