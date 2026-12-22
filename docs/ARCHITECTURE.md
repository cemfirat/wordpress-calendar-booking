# Architecture

## Naming convention

The canonical product name is **WordPress Calendar Booking** and the canonical plugin slug/text domain is `wordpress-calendar-booking`.

Technical identifiers use one derived prefix consistently:

- PHP namespace: `Wpcb\\...`
- PHP constants: `WPCB_*`
- WordPress hooks, options, cron events and database tables: `wpcb_*`
- frontend handles, CSS classes and data attributes: `wpcb-*`
- Gutenberg block namespace: `wpcb/*`
- shortcodes: `wpcb_*`
- main plugin file: `wordpress-calendar-booking.php`

Do not introduce a second product abbreviation or identifier prefix.

## Domain boundaries

The booking domain owns availability, reservation/capacity decisions and lifecycle state. Optional adapters are deliberately downstream:

- calendar providers contribute busy intervals and optional event write-back;
- payment adapters contribute payment state, never slot truth;
- video-meeting providers create/update/delete remote meetings from booking lifecycle effects;
- webhooks publish privacy-safe lifecycle events;
- mail transports deliver notifications;
- the customer portal and REST API invoke the same domain services used by wp-admin/public flows.

No adapter may bypass canonical availability or booking transitions.

## Resource and capacity model

Booking types can map to one or more resources/staff through `wpcb_booking_type_resources`. Resources carry active/public metadata and capacity; booking types can further constrain capacity and public remaining-seat display.

Availability may be global, booking-type scoped or resource scoped. External calendar connections are routed per booking type/resource configuration so a provider blocks only the resources it is intended to represent.

## Booking-channel semantics

Booking behavior is selected by the persisted `booking_types.channel` value (`phone`, `online`, `in_person`, `custom` or `review`), never by an editable or translated type name. Phone caller choices likewise submit stable `business_calls` / `customer_calls` values separately from their administrator-editable labels. Server-side location and phone computation uses the channel, canonical caller value and trusted settings; submitted display fields cannot override the configured in-person address or business phone.

Schema migration recognizes only the exact legacy seeded slug/name pairs. Renamed or otherwise ambiguous types remain `review`, which has generic behavior and is shown for administrator review. Legacy backups without a channel remain importable but restore those types as `review`; restore previews warn before applying. Only the exact historical default caller-label pair is automatically mapped. Other legacy caller options are flagged for administrator review and do not infer a direction from their text.

### Reservation concurrency

Reservation writers are serialized **per resource** using `ResourceLock`. Independent resources therefore reserve concurrently.

The reservation path is:

1. Resolve and validate the signed slot token, booking type, resource and requested party size.
2. Acquire the advisory lock for the selected resource.
3. Re-resolve the slot while the lock is held.
4. Recalculate occupied seats/capacity for the interval.
5. Insert the unconfirmed reservation only if capacity still fits.
6. Create any configured payment obligation.
7. Release the resource lock in a `finally` path.

The second availability/capacity check is authoritative. Expired unconfirmed reservations stop blocking once their reservation TTL is exceeded. Legacy/unscoped bookings are treated conservatively by conflict queries until assigned.

Every committed reservation also records a privacy-minimal durable `booking_effect:created` intent in the same database transaction. `ReservationFollowUpService` consumes that created effect for the primary booking (single booking or occurrence zero of a series) and establishes the DOI customer notification plus optional internal reservation notification through deterministic delivery keys. Replaying the effect cannot create a second logical mail delivery; DOI tokens are rotated only while no delivery could have been accepted yet, and definite mail failures rely on the durable email-retry job. This is the shared post-reservation path for the public form, waiting-list conversion and other reservation writers.

Hosted payment redirection is deliberately separate from durable mail intent. `CheckoutHandoffService` performs the common payment-readiness check and secure Stripe Checkout/resume hand-off used by the public booking form, waiting-list acceptance and authenticated portal. A waiting-list offer for a paid type is not converted while the required provider configuration is unavailable; after conversion, a transient Checkout failure leaves the already-created reservation/payment pending and resumable instead of pretending payment succeeded.

## Availability pipeline

1. Resolve booking type, eligible resources and requested presentation time zone.
2. Generate candidate slots from weekly rules and exceptions using immutable date/time objects.
3. Normalize instants to UTC for storage and comparison.
4. Merge internal blocking bookings with resource-routed external busy intervals.
5. Apply buffers, notice, booking horizon and capacity.
6. Return signed, short-lived canonical slot tokens containing no personal data.
7. Revalidate after acquiring the resource lock during reservation or reschedule.

External event summaries, attendee data and locations are never required to make a public availability decision.

## Booking lifecycle

Canonical booking states include:

- `reserved_unconfirmed`
- `pending_approval`
- `confirmed`
- `rejected`
- `cancelled`
- `expired`

Callers emit semantic lifecycle events rather than writing target states directly. Transition writes are compare-and-swap guarded by the expected current state. Successful effects are designed to remain idempotent when queues retry.

Rescheduling changes position while preserving the appropriate lifecycle state. Confirmation and reschedule paths revalidate current availability/capacity before committing.

Audit history records booking ID, state/event/actor/time and generic notes; it does not duplicate customer identity.

## Public tokens and state-changing links

Public email links are safe to prefetch. GET requests inspect a one-time token and render status/confirmation UI; they do not mutate bookings.

Mutation requires a protected POST with:

- the expected action-specific selector/verifier token;
- a nonce bound to the action;
- a lifecycle state that allows the event;
- canonical server-side validation where a slot changes;
- the relevant lock/atomicity rules.

Tokens are consumed only after the domain action succeeds.

## Time and recurrence

- Store booking-domain instants in UTC.
- Store IANA time-zone identifiers rather than fixed offsets.
- Render in the visitor-selected time zone when enabled, otherwise the configured booking time zone.
- Recurring customer series preserve local wall-clock cadence across offset/DST changes.
- Recurrence expansion is bounded by occurrence count and booking horizon.
- External iCalendar recurrence expansion is bounded to the requested availability window.

## Calendar provider architecture

Providers register through the provider registry and advertise capabilities such as busy read, event create/update/cancel and calendar discovery.

Implemented adapters include public ICS, generic CalDAV/iCloud, Google Calendar and Microsoft Graph. Connection records store non-secret configuration separately from authenticated-encrypted credentials. Ordinary repository reads do not expose credential payloads.

Booking/resource routing is separate from provider implementation so domain services do not contain Google/Microsoft/Apple-specific branching.

The **public month calendar** is a busy-only projection, not a provider/resource directory. Its scope is the union of (a) explicitly configured public ICS feeds, (b) blocking routed calendar connections for active public booking types and their assigned active resources, and (c) displayable internal bookings belonging to public booking types. It deduplicates identical busy intervals and never exposes connection names, resource names, event summaries, attendees or customer identity. Multi-day intervals are clipped across every affected local calendar day using the configured IANA booking timezone; all-day `DTEND` remains exclusive. Provider-read failures mark the month projection incomplete rather than silently claiming a complete calendar.

## Queue and delivery model

Background work uses leased jobs:

- pending jobs can be claimed by one worker;
- running jobs carry a lease and stale work can be reclaimed;
- retries use bounded attempts/backoff;
- idempotency keys prevent duplicate logical side effects.

The queue dispatches calendar synchronization, webhook delivery, notification-related work and video-meeting jobs. Delivery/audit tables store technical status and redacted errors rather than message bodies, customer payload copies or secrets.

## REST API

The versioned REST namespace is `wpcb/v1`.

Public routes expose only privacy-safe booking types, explicitly public resource labels and availability. Administrative booking and integration routes require WordPress capabilities and validate request schemas. Mutation paths use idempotency support where external retries are expected.

The REST API is an adapter around domain services; it is not a second booking engine and does not write tables directly to bypass lifecycle rules.

## Outbound webhooks

Webhook endpoint secrets are encrypted at rest and only returned at creation/rotation boundaries. Idempotent replays of those requests restore the secret from the same authenticated encryption; the persisted idempotency response never contains it in cleartext, and a stored value that fails authentication is omitted from the replay. Outbound lifecycle payloads have stable event/delivery identifiers and a schema version, are signed with HMAC-SHA256 and are queued through the leased retry system.

Endpoints require valid HTTPS URLs. Delivery history is redacted and does not expose signing secrets.

## Customer portal

The customer portal uses short-lived/revocable authentication material and authorizes every lookup against the authenticated customer identity. Self-service cancellation/rescheduling invokes the canonical booking lifecycle services. Portal UI never exposes another customer's booking or administrator-only audit/provider data.

## Payments

Payment handling is provider-neutral. A booking may have a payment obligation with amount, currency, provider reference and explicit payment state. Provider callbacks are idempotent and cannot attach a payment to a different booking.

Raw PAN/CVC or equivalent card credentials are not stored by the plugin. Expired/abandoned payment obligations integrate with reservation expiry so held capacity can be released safely.

A paid recurring series uses one payment obligation owned by its first occurrence. The amount is computed server-side as the booking-type unit price multiplied by the bounded occurrence count; the stored payment amount/currency are the immutable price snapshot. Every occurrence resolves to that same payment for confirmation gating and customer display. Payment expiry releases the complete reserved series. Authenticated portal sessions can resume an open provider Checkout session without creating another payment obligation; expired provider sessions are replaced under serialized checkout preparation. Cancellation can refund one occurrence or the selected occurrence plus the remaining series. Refund allocations use the immutable original amount in integer minor units. The #156 candidate tracks queued, provider-inflight and confirmed amounts separately, retains one durable provider attempt and reconciles the current refund object under the payment lock. Stable-key POST retries are time-bounded; old unknown attempts remain blocked for provider reconciliation. See [refund provider status and acceptance](REFUND-PROVIDER-STATUS.md). Checkout expiry, creation idempotency, attempt history and late-payment refunds are described in [Stripe Checkout lifecycle](CHECKOUT-LIFECYCLE.md).

## Waiting lists

Waiting-list entries are scoped to booking type/resource/slot and requested party size. A join is accepted only for an active public booking type, an active assigned resource, an ordered future interval matching the configured availability rule, and a party size that can fit the effective resource/type capacity.

When capacity is released, promotion uses a bounded hold rather than immediately creating an over-capacity booking. Active `offered` and `claiming` holds consume shared resource capacity across booking types, durations and effective before/after buffers using the same half-open overlap policy as bookings. Expired holds do not count. During acceptance the resource lock is held from offer claim through booking commit; only the claimed entry's own hold is excluded from its canonical capacity checks, while every other caller continues to see it. The waiting-list row is finalized inside the same database transaction as the new reservation so a finalization failure rolls both back and restores the offer.

Waiting-list identity is private and participates in export/erase/retention handling.

## Video meetings

Video meeting providers implement a shared capability contract. Current adapters cover Zoom, Google Meet and Microsoft Teams with provider-specific create/update/delete support.

Lifecycle effects enqueue meeting creation/update/deletion idempotently. Credentials use the shared encrypted-secret infrastructure. Join URLs are treated as access credentials: they are included only in appropriate customer/admin communication, excluded from public availability, and removed locally during privacy erasure.

Mapped meetings are asynchronous external effects: a provider outage does not roll back booking confirmation, whether or not the mapping is marked "Pflicht" (required). The required flag has one distinct, non-blocking effect: failed meetings of required mappings are highlighted on the video-meeting page, and any failed or pending meeting can be re-queued manually ("Erneut versuchen"). Persisted provider errors are visible on that page; jobs waiting for retry remain in the shared retry queue.

### Renewable credentials

`VideoTokenManager` supplies access tokens to the adapters. Credentials are stored encrypted (`credentials_enc`); the non-secret connection state (`auth_status`, `auth_error`, `auth_checked_at`) lives in `config_json`. Renewal never changes the connection `updated_at`, which versions queued jobs.

| Provider | Renewable grant | Required fields | Permissions / account prerequisites |
|---|---|---|---|
| Zoom | Server-to-Server OAuth (`account_credentials`) | Account ID, client ID, client secret | A Server-to-Server OAuth app with scope `meeting:write:meeting:admin` (or classic `meeting:write:admin`) activated in the Zoom account. |
| Google Meet | OAuth refresh token | Refresh token, client ID, client secret | Consent granted for `https://www.googleapis.com/auth/meetings.space.created`; Google Meet REST API enabled in the Cloud project. |
| Microsoft Teams | Client credentials, or refresh token if one is stored | Tenant ID, client ID, client secret (plus refresh token for the delegated mode) | Application: `OnlineMeetings.ReadWrite.All` with admin consent and an application access policy for the configured user ID. Delegated: `OnlineMeetings.ReadWrite` and `offline_access`. |

Expired tokens are renewed under a per-connection MySQL lock; concurrent workers re-read the stored credentials after acquiring it and reuse a fresh token, so rotating refresh tokens are not burned twice. A provider 401 triggers one forced renewal and one retry. Revoked or rejected grants set the connection to "reconnect required" (visible in the admin page) until credentials are saved again; HTTP 403 results show a permission/account-policy hint without discarding the grant. Token-endpoint outages are retryable and do not mark the grant revoked. A pasted `access_token` remains possible for tests but expires and is never renewed.

There is no browser-based consent flow for video providers: administrators supply the app credentials (and, for Google/delegated Teams, an authorized refresh token). Opt-in real-account sandbox acceptance for each provider has not been run, so these adapters are not advertised as production-ready.

### Google Meet

The adapter calls `POST https://meet.googleapis.com/v2/spaces` with a JSON `Space` object (`{}`) and requires `name` and `meetingUri` in the response; rejections, malformed bodies and missing URIs fail without storing a remote reference. The access token (obtained from the stored refresh token or pasted for tests) must carry the OAuth scope `https://www.googleapis.com/auth/meetings.space.created`. Update and delete are no-ops because a Space has no scheduled event state. Contract tests use an HTTP double (`tests/provider-create-idempotency-smoke.php`); an opt-in real-account create/join smoke test has not been run, so the adapter is not advertised as production-ready.

## Recurring booking series

Recurring customer bookings are represented as a series plus normal per-occurrence booking rows. Series creation validates every bounded occurrence against resource availability/capacity before commitment.

Series operations distinguish:

- a single occurrence;
- remaining occurrences from a chosen point.

Per-occurrence lifecycle/audit semantics remain intact. Calendar write-back runs for every affected occurrence. A single-occurrence change sends an individual notification; a multi-occurrence transition or reschedule carries one durable operation scope so the earliest changed occurrence sends one aggregate customer/admin notification listing the affected local dates and timezone. Email retries retain only the bounded occurrence IDs needed to reconstruct that message and its calendar attachment. Confirmation/reschedule ICS files contain one stable-UID VEVENT per affected occurrence; cancellation files use `METHOD:CANCEL` and preserve those UIDs. Paid series additionally share one series-level payment state while retaining per-occurrence privacy-safe payment audit events; cancellation scopes map to deterministic refund allocations without copying customer data into payment audit context.

## Frontend architecture

One semantic component/render layer serves:

- YOOtheme Pro native Builder elements using the site's existing UIkit runtime;
- shortcodes;
- dynamic Gutenberg Booking Form and Availability Calendar blocks;
- a pinned local UIkit fallback when no compatible theme runtime is present.

Editor previews are read-only. Live booking mutations happen only on the frontend/domain endpoints. Themes integrate through filters/hooks and CSS variables rather than copied theme-specific markup.

## Privacy and secret handling

Public output is availability/busy-only by default. Customer identity, external event details, payment internals, provider credentials, webhook secrets and meeting access URLs are excluded unless a specific authenticated workflow requires them.

WordPress privacy export/erase and configured retention cover booking/customer-owned data. Diagnostics and audit logs prefer identifiers, timestamps, state and redacted error summaries over payload copies.

Authenticated encryption is required for stored provider credentials/secrets. There is no plaintext/base64 fallback.

## Operations and release architecture

Operational surfaces include scheduler health, delivery logs, provider diagnostics, mail-transport diagnostics, lifecycle audit history and first-run readiness.

Stable release ZIPs are reproducibly packaged and gated by:

- PHP syntax across supported versions;
- WordPress integration matrices;
- fresh-install and legacy-migration checks;
- browser acceptance against the packaged plugin;
- uninstall-policy checks;
- dependency security audits;
- translation catalog generation.

See [OPERATIONS.md](OPERATIONS.md), [SECURITY-PRIVACY.md](SECURITY-PRIVACY.md), [FIRST-RUN.md](FIRST-RUN.md) and [ROADMAP.md](ROADMAP.md).
