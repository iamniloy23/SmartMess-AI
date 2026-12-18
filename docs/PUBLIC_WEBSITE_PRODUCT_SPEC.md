# SmartMess AI Public Website — Product Specification

**Status:** first static website build  
**Audience:** prospective mess managers, hostel operators, residents and referrals  
**Repository path:** public_website/

## 1. Purpose

Create a polished public-facing product and acquisition website for SmartMess AI. It introduces the product, explains manager and resident experiences, supports public information discovery, shows proposed subscription packages and explains student app access.

It is deliberately separate from the authenticated Manager Web Portal and Flutter application.

## 2. Experience principles

- Product-led, premium SaaS presentation rather than a generic corporate template.
- Clear hierarchy with custom interface previews, device mockups, feature stories and a guided setup journey.
- Forest green, mint and lime brand palette consistent with the existing manager portal.
- Responsive behavior and reduced-motion support.
- No external font, stock-photo or runtime framework dependency in the first build.
- Search only published public website information.
- Clearly label capabilities that are not yet commercially enabled.

## 3. Information architecture

| Section | Purpose | Main action |
|---|---|---|
| Home / hero | Position SmartMess AI and introduce the connected system | Explore platform / manager portal |
| Platform | Separate manager and resident experiences | Manager portal / student app |
| Features | Explain meals, money, people, coordination, AI and multi-mess | Explore details |
| How it works | Explain registration through active mess use | Manager portal |
| AI assistance | Position forecasts and receipt extraction as decision support | Explore features |
| Pricing | Compare proposed pilot plans and billing periods | Manager portal (not checkout) |
| Student app | Explain mobile value and app availability | Official download when configured |
| FAQ | Answer buyer, app, privacy and purchase questions | Search public information |
| Closing CTA/footer | Direct managers and residents to relevant sections | Manager portal / app section |

## 4. Search behavior

The search dialog indexes only public website content and authored FAQ, feature and pricing labels. It must never query the backend for mess records, manager names, member names, phone numbers, account data, payment balances or private operational information.

Keyboard shortcut: Cmd/Ctrl + K, with slash as an additional shortcut when focus is not in an editable field. Search results navigate to public page anchors.

A future public mess directory is out of scope. If introduced later, visibility must be opt-in, fields must be selected by the manager and the manager must be able to remove the listing.

## 5. Integrations and current status

### Existing integration
Manager portal: https://smartmess-ai-manager.vercel.app/

This URL is configurable in site-config.js.

### Not connected in this build
- Online checkout or payment gateway.
- Subscription purchase, activation, renewal, suspension or expiry enforcement.
- Official public Android APK hosting/version feed.
- Customer support CRM or lead capture.
- Analytics or ad pixels.
- Public mess search/directory.
- Business-specific legal pages.

The website must not imply that a visitor purchased a plan after clicking a manager portal link. Pricing is labeled as proposed pilot pricing. The app section must not show a fake download button or guessed APK URL.

## 6. Pricing content model

Current content contains three illustrative packages:

| Plan | Monthly (BDT) | Yearly (BDT) | Initial proposed limits |
|---|---:|---:|---|
| Essential | 199 | 1,990 | 1 mess; up to 30 residents |
| Growth | 499 | 4,990 | 3 messes; up to 60 residents per mess |
| Operator | 999 | 9,990 | 10 messes; up to 100 residents per mess |

These values are business hypotheses only. Before public advertising:
- Validate manager willingness to pay.
- Confirm limits can be enforced in the backend.
- Define the effect of plan expiry and downgrade on existing messes, residents and data.
- Define refunds, renewal dates, tax/receipt requirements, grace periods and support scope.
- Update the website and business plan from approved commercial terms.

## 7. Student APK publishing requirements

The download button remains hidden until studentApkUrl contains a verified public HTTPS URL in site-config.js.

Before enabling:
1. Build a release APK from the merged and tested production main branch.
2. Store it in an official controlled location.
3. Confirm the exact public file URL works without a personal login.
4. Test the downloaded APK installation/update path on supported Android devices.
5. Publish version name, build number, release date and release notes.
6. Add checksum/integrity information if practical.
7. Update the config and test the public website on mobile.
8. Retain release notes or document the minimum supported app version.

Do not hotlink a temporary sandbox file, personal cloud link or private repository asset without confirming public access and ownership.

## 8. Subscription and checkout requirements for a later release

Recommended pilot sequence:
1. Manager registers or logs in.
2. Manager selects an approved package.
3. System creates a pending subscription/payment record.
4. Manager submits a permitted payment reference or receipt using a documented process.
5. Authorized administrator verifies settlement.
6. Subscription becomes active with plan, start date, expiry date and audit record.
7. Backend checks entitlements on protected manager operations.
8. Manager sees current plan, renewal date, payment history and support route.

Production requirements:
- Server-side entitlement enforcement; never rely only on front-end hiding.
- Payment gateway webhook signature verification, idempotency and duplicate-event handling where a gateway is used.
- Reconciliation and immutable payment/subscription audit events.
- Renewal reminders, failure behavior, grace period, cancellation, refund and downgrade rules.
- No storage of card credentials.
- Confirm current merchant eligibility, gateway fees, settlement terms and compliance before integration.

Manual payment verification is suitable only for a limited pilot with explicit records and a named verifier. It must not be presented as automatic checkout.

## 9. Security, privacy and accessibility

- Use HTTPS and configure only intended public origins.
- Never expose secrets in site-config.js; it is public client-side configuration.
- Do not embed credentials, private API tokens or internal manager endpoints.
- Keep public search local to the page content.
- Avoid collecting personal data until a lead/contact flow and privacy notice exist.
- Publish privacy notice, terms, support details, cancellation and refund policies before public paid marketing.
- Maintain text contrast, visible focus states, keyboard navigation and accessible labels.
- Respect prefers-reduced-motion.
- Test mobile navigation and the search dialog with keyboard and touch.

## 10. Hosting and deployment

The website is a standalone static site in the existing repository.

Recommended Vercel configuration:
- Create a new Vercel project connected to the SmartMess AI repository.
- Root Directory: public_website
- Framework Preset: Other
- Build Command: none / leave blank
- Output Directory: . (public_website root)
- Install Command: none required
- Deploy a preview first and verify paths, assets, mobile breakpoints, search, pricing toggle, FAQ, manager links and disabled APK state.
- Connect a chosen public domain only after domain ownership and DNS are confirmed.

Do not change the existing manager portal Vercel project’s root directory or deployment configuration. The marketing website needs its own Vercel project and, eventually, its own domain.

## 11. Launch acceptance checklist

- [ ] Public landing page and sections render on desktop and mobile.
- [ ] No console errors or broken assets.
- [ ] Search returns public site information only.
- [ ] Monthly/yearly pricing toggle displays proposal values and labels correctly.
- [ ] All manager CTAs point to the existing manager portal.
- [ ] No purchase or checkout success is implied.
- [ ] APK button remains hidden until official hosting is configured.
- [ ] Privacy, terms, support, cancellation and refund pages are published and reviewed.
- [ ] SEO metadata, canonical URL, sitemap and robots policy are updated for the chosen domain.
- [ ] Separate Vercel project is verified without altering the manager portal.
- [ ] Analytics, if added, respect the privacy notice and applicable consent requirements.
- [ ] Subscription enforcement and payment verification are tested before paid checkout.
- [ ] Production release has an owner, rollback procedure and monitoring.
