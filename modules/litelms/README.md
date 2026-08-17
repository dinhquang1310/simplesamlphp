# LiteLMS ticket SSO module

This module receives an opaque, one-time ticket at `GET /module.php/litelms/start` and creates a 60-second,
single-use pending context in the SimpleSAMLphp session. It then redirects only to the configured `bookstack_url`.
When BookStack sends its SAML AuthnRequest, `litelms:Ticket` consumes the ticket exactly once using the configured
LMS instance registry and forwards the returned identity attributes in the SAML assertion.
If an IdP session already exists, a new pending LMS context still forces this source to consume the new ticket and
replace the IdP identity; it never silently reuses a previous LMS user's session.

## Configuration

`config/authsources.php` contains the `litelms-ticket` source and its server-side registry. Configure a new LMS by
adding one registry entry with an HTTPS `consume_url`, `client_id`, and an instance-specific shared secret:

```php
'new-lms' => [
    'consume_url' => 'https://api.new-lms.example/api/sso/consume-idp-ticket',
    'client_id' => 'new-lms',
    'shared_secret' => getenv('SSO_NEW_LMS_SHARED_SECRET'),
],
```

Set these process environment variables for PHP-FPM/Apache, then restart that service:

- `SSO_AE2_SHARED_SECRET`
- `SSO_COGNIFY_SHARED_SECRET`

The module does not accept a URL, secret, or redirect target from the browser. Ticket values must be opaque URL-safe
strings (`A-Z`, `a-z`, `0-9`, `.`, `_`, `~`, `-`), 8 to 2048 characters long.

## Switch the IdP after verification

Keep `test-userpass-users` as a fallback during rollout. Once verified, change only the `auth` value in
`metadata/saml20-idp-hosted.php`:

```php
'auth' => 'litelms-ticket',
```

Do not change IdP entity ID, certificates, NameID settings, or SP metadata for this switch.

## Manual HMAC verification

For a non-production ticket issued for this test, construct the exact compact JSON body:

```text
{"ticket":"TICKET","audience":"bookstack"}
```

With `TIMESTAMP` set to Unix seconds and a fresh random hex `NONCE`, sign this exact newline-delimited canonical value:

```text
POST
/api/sso/consume-idp-ticket
TIMESTAMP
NONCE
SHA256_OF_EXACT_BODY
```

The signature is lowercase `hash_hmac('sha256', canonical, shared_secret)`. Send that exact body once with the five
headers in `Ticket.php`; a consumed ticket cannot be retried. The application logs only a short SHA-256 ticket hash,
never the raw ticket or shared secret.

## Browser flow

1. LMS creates a one-time ticket and redirects to
   `https://auth.litelms.com/simplesaml/module.php/litelms/start?source=ae2&ticket=...`.
2. The start endpoint records the short-lived pending context and redirects to the configured BookStack URL.
3. BookStack creates the existing SAML AuthnRequest.
4. The `litelms-ticket` source consumes the ticket server-to-server and sends `uid`, `email`, `displayName`,
   `groups`, `deployment_id`, and optional `current_role` to the existing IdP flow.

Common failures to inspect in the SimpleSAMLphp log: invalid source, missing/expired pending context, consume request
failure/non-2xx, invalid JSON, and invalid identity payload. The source fails closed and does not fall back to the
test source.

## Verification checklist

- Use a configured source (`ae2`) and confirm it resolves; use an unknown `source` and expect HTTP 400.
- Use an unconsumed ticket within 60 seconds and confirm one consume request; wait over 60 seconds and expect an
  expired-context failure. Reloading/restarting after a consume attempt must not issue a second consume request.
- Check Laravel's recorded canonical input: method `POST`, path `/api/sso/consume-idp-ticket`, the emitted timestamp
  and nonce, and SHA-256 of the exact JSON body must produce the same HMAC signature.
- Test valid, invalid, expired, and already-consumed tickets. Every failure must stop the SAML login without fallback.
- Confirm `ae2:123` with `deployment_id: ae2` is accepted, while `cognify:123` for source `ae2` is rejected.
- Confirm `groups: ["ae2-editor"]` reaches the assertion unchanged and that `displayName` is present.
