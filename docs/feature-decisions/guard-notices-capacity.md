# SmartMess — approved feature decisions

Run reference: SMARTMESS-001  
Repository: iamniloy23/SmartMess-AI  
Approved by the Product Owner in the project conversation: 2026-12-24

## Q-001 — Pending request when capacity becomes full

**Decision: Keep the join request pending.**

When a request is pending but the mess reaches its configured capacity before manager approval:

- The approval endpoint must lock the target mess row and count only active memberships inside the approval transaction.
- If active membership count is greater than or equal to capacity, return HTTP 409 with a clear capacity-full error.
- Do not change the pending membership row.
- Do not create or activate a membership, and do not increase active-member counts.
- The manager may retry approval later if a place becomes available.
- Pending requests are excluded from active-member and available-capacity calculations.

## Q-002 — Student application version

**Decision: Set the next version to `1.2.1+13`.**

- Flutter package version: `1.2.1+13`.
- Android version name: `1.2.1`.
- Android version code/build number: `13`.
- Keep the existing Android application ID `com.example.mobile_app`; do not change the package identifier.

## Existing approved decisions retained

- DEC-001: Firebase Cloud Messaging is approved for student push notifications. Existing in-app notifications remain persistent and available if push is denied or delivery fails. This approval does not authorize paid Firebase services or production deployment.
- DEC-002: The documented feature scope is approved.

## Delivery constraints

- Preserve per-mess authorization and multi-mess data isolation.
- Removing a guard removes only the guard's assignment from the selected mess; preserve the user row and historical `entry_exit_records`.
- Use additive, non-destructive MySQL migrations.
- Do not deploy to production.
- Store FCM service-account credentials only as protected server environment secrets; never commit credentials or Firebase service-account JSON.
