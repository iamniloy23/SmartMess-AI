# SmartMess AI — Public Website

This is the standalone public marketing/product website. It is intentionally separate from the authenticated manager portal and student mobile app.

## Preview locally

From the repository root, open a terminal and run:

    cd public_website
    python3 -m http.server 5500

Open http://localhost:5500.

No package installation or build step is required.

## Deploy as a separate Vercel project

Create a new Vercel project from the SmartMess AI repository. Do not change the existing manager-portal project.

| Setting | Value |
|---|---|
| Root Directory | public_website |
| Framework Preset | Other |
| Build Command | Leave blank |
| Output Directory | . |
| Install Command | Leave blank |

Deploy a preview first. Check desktop/mobile layout, page anchors, search dialog, monthly/yearly pricing toggle, manager links and FAQ accordions before attaching a public domain.

## Public configuration

Edit site-config.js:

- managerPortalUrl: current manager portal URL.
- studentApkUrl: leave empty until the official APK has a verified public HTTPS URL.
- studentAppVersion: update when an official release is published.

Everything in this configuration file is public. Never put API keys, passwords or private endpoints here.

## Commercial status

The displayed Essential, Growth and Operator prices are proposed pilot prices only. They are not live purchase offers. Online checkout, payment verification and automated subscription activation are not implemented in this static website.

The student APK button remains hidden until a verified official URL is configured. During the pilot, students should receive the current official installer from their mess manager.

The public website search indexes public page content only. It does not search private messes, managers, residents or financial information.

See:
- docs/SMARTMESS_AI_BUSINESS_PLAN.md
- docs/PUBLIC_WEBSITE_PRODUCT_SPEC.md
