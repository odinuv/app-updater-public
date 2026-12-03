# drachenfunke-service: the Symfony 6.4 dependency deadlock

Target: `drachenfunke-service`, branch `upgrade-2026-11-19` (completed green, but `symfony` and `doctrine` returned `nothing to do`).

## Starting state

| Package | Locked | Root constraint |
|---|---|---|
| symfony/framework-bundle, http-kernel, console, messenger, security-bundle, config, dependency-injection, options-resolver | **6.4.x** | `^6.4…\|^7.4` (already allows 7.4) |
| symfony/cache, routing, security-core, uid, runtime, dotenv, … | 7.4.x | `^6.4\|^7.4` |
| symfony/property-access, property-info, validator, type-info, stopwatch, dom-crawler | **8.1.x** | transitive, unconstrained |
| petitpress/gps-messenger-bundle | 1.6.0 | `^1.6` |
| firebase/php-jwt | 6.11.1 | `^6.10` |
| google/cloud-pubsub | 1.51.0 | transitive (via GPS bundle) |
| doctrine/doctrine-bundle | 2.19.4 | `^2.11.1` |
| facile-it/doctrine-mysql-come-back | 2.1.0 | `^2.0@beta` |

The Symfony "core" was a major behind the components around it, which were themselves split
across 7.4 and 8.1. Nothing forced a single line because `extra.symfony.require` was not set.

## The loop

### 1. What actually holds Symfony core at 6.4

`composer why-not symfony/http-kernel 7.4.23`:

```
petitpress/gps-messenger-bundle 1.6.0   requires symfony/http-kernel (^4.4|^5.1|^6.0)
symfony/framework-bundle        v6.4.49 requires symfony/http-kernel (^6.4)
symfony/security-bundle         v6.4.50 requires symfony/http-kernel (^6.2)
```

The only *real* cap is `petitpress/gps-messenger-bundle ^1.6`: every 1.x release requires
`http-kernel`, `messenger`, `config`, `dependency-injection`, `options-resolver` at `^6.0` max.
framework-bundle / security-bundle only follow http-kernel. GPS bundle 2.0 added Symfony 7,
4.0 requires `^7.4|^8.0`.

### 2. `SymfonyStep` cannot break it

It runs `composer update "symfony/*" --with-all-dependencies --dry-run`. `-W` lets composer move
*dependencies* of `symfony/*`, but never rewrites a **root constraint** of a package that isn't
being updated — `petitpress/gps-messenger-bundle: ^1.6` stays, so the core stays on 6.4. The
dry-run only moves leaf components (dotenv, uid, runtime, …) to 8.1, leaving framework-bundle a
major behind its own components; the step detects that, declines the `^8.0` candidate, and
returns `NothingToDo`. Pinning `extra.symfony.require: ^6.4` was also refused because it would
downgrade the 7.4/8.1 components (`SymfonyVersionLine` guard).

### 3. `UpdateRemainingStep` cannot break it either

It did try a major bump of the GPS bundle, but:

```
composer update facile-it/doctrine-mysql-come-back firebase/php-jwt google/cloud-iam-credentials
                petitpress/gps-messenger-bundle --with-dependencies
```

* **Batched with an unrelated blocked bump.** `facile-it/doctrine-mysql-come-back ^3.0` needs
  `doctrine/dbal ^4`, root has `^3.7.2` → whole batch fails, even though the GPS problem is
  independent.
* **`--with-dependencies`, not `-W`.** Even alone, GPS 4.0 needs http-kernel `^7.4`, but
  http-kernel is a *root requirement* and is "fixed to v6.4.50 (lock file version) by a partial
  update". Composer explicitly says root deps need `-W` or to be listed.

The step falls back to a plain in-constraint update, which changes nothing.

### 4. Result: a deterministic deadlock

`symfony` waits for the GPS bundle to move; the GPS bundle (in `update-remaining`) waits for
Symfony to move. Nothing changes between runs, so **re-running never converges** — this is not
the usual "settles on the next run" case.

## The second layer: composer security-advisory blocking

Composer 2.9 refuses to *load* versions affected by security advisories. That doesn't bite while
a package stays locked, but as soon as `-W` unlocks it, the advisory filter applies.

First manual attempt — `composer require "petitpress/gps-messenger-bundle:^4.0" -W` — failed with:

```
Root composer.json requires firebase/php-jwt ^6.10, found firebase/php-jwt[v6.10.0, ..., v6.11.1]
but these were not loaded, because they are affected by security advisories ("PKSA-y2cr-5h3j-g3ys")
```

* `PKSA-y2cr-5h3j-g3ys` = CVE-2025-45769 "php-jwt contains weak encryption", affects **all `<7.0.0`**.
  The GPS bundle pulls `google/cloud-pubsub` → `google/auth`, which depends on php-jwt; unlocking
  that chain un-locks php-jwt, and the root `^6.10` then has zero loadable versions.
* The same error also lists `symfony/http-kernel` as "not loaded because of advisories"
  (`PKSA-3gxv-7xhq-mgmz`, `PKSA-dw7n-x7f5-zf63`). That is **misleading**: 7.4.23 and 8.1.11 are
  outside the affected ranges. Composer collapses "rejected by a conflict" and "rejected by an
  advisory" into one message; the real http-kernel blocker was still the lock (step below).

So php-jwt had to go to `^7.0` in the same operation.

## The third layer: `composer require -W` is narrower than it looks

Second attempt — `composer require gps:^4.0 php-jwt:^7.0 -W` — still failed. With an explicit
`symfony/http-kernel:^7.4.23` added the real cause showed up:

```
symfony/framework-bundle is locked to version v6.4.49 and an update of this package was not requested.
symfony/security-bundle  is locked to version v6.4.50 and an update of this package was not requested.
doctrine/doctrine-bundle 2.19.4 requires symfony/framework-bundle ^6.4 || ^7.0 -> framework-bundle v6.4.49 ...
```

`require -W` only unlocks the *required packages and their dependencies*. framework-bundle and
security-bundle **depend on** http-kernel, they aren't dependencies **of** the GPS bundle, so
they stay locked at 6.4 and pin http-kernel to `^6.4`. They must be named in the update.

Working command (after editing both constraints in `composer.json` by hand):

```
composer update "symfony/*" petitpress/gps-messenger-bundle firebase/php-jwt -W
```

Resolved: framework-bundle/http-kernel/console/messenger/security-bundle/config/DI → 7.4.23,
gps-messenger-bundle 1.6.0 → 4.0.0, google/cloud-pubsub 1.51 → **2.24**, php-jwt → 7.2.2.

## The fourth layer: `-W` drags transitive Symfony components to 8.1

The update succeeded, but the post-update `cache:clear` failed:

```
Lazy ghost objects cannot be enabled because the "symfony/var-exporter" library version 6.2 or 7
is not installed. Please run "composer require symfony/var-exporter:^6.4".
```

`-W` moved every *transitive* `symfony/*` it could to the newest major — var-exporter,
error-handler, routing, security-core, string, … went to 8.1. `doctrine/doctrine-bundle` 2.x
uses var-exporter's lazy ghosts, which are gone in 8, but doesn't declare a conflict, so composer
happily resolved an uninstallable-at-runtime set. (Before this change var-exporter was only
held on 7.4 by symfony/dependency-injection 6.4 — the next plain `composer update` after core
moved to 7.4 would have broken the app the same way.)

Fix: Flex's single-line pin, which is how Symfony apps are meant to be set up:

```json
"extra": { "symfony": { "allow-contrib": false, "require": "^7.4" } }
```

(`^7.4` is the form `SymfonyVersionLine::pinFor()` writes, so the pipeline's `symfony` step can
read and move it later.) Re-running `composer update "symfony/*" -W` put every `symfony/*` on
7.4 and `cache:clear` passed.

Side effect: six transitive packages that had drifted to 8.1 while unpinned went **down** a major:
property-access, property-info, stopwatch, type-info, validator, dom-crawler (8.1 → 7.4). That is
the price of a coherent line; they're 7.4 LTS, framework-bundle 7.4 is the anchor, and none is a
root requirement.

## The fifth layer: runtime/behaviour changes the bump brings

### google/cloud-pubsub 1 → 2 silently drops the consumer timeout

drachenfunke-service configured the GPS transport with
`client_config.restOptions = {timeout: 120, connect_timeout: 10}` — the guard against a
half-open TCP connection blocking the Pub/Sub long-poll forever (the same guard
`keboola/messenger-bundle`'s `GpsTransportFactoryDecorator` injects for flugkräuter-service, which
is still on GPS 2.x / pubsub 1.x).

pubsub v2's `PubSubClient` is GAPIC-based (`google/gax`) and **ignores `restOptions`** — no error,
the option just disappears. In v2 the client-side deadline is a per-call `timeoutMillis` (gax's
`RestTransport` turns it into the Guzzle `timeout`; default for `Pull` is 60 s). GPS bundle ≥3.2
exposes it as `subscription.pull.timeoutMillis`. `config/packages/messenger.php` now sets:

```php
'options' => [
    'subscription' => ['pull' => ['timeoutMillis' => 120000]],
],
```

Verified with `GpsConfigurationResolver::resolve('gps://default/test-subscription', …)`: topic and
subscription name unchanged (path segment, as in 1.x), pull options
`{maxMessages: 10, timeoutMillis: 120000}`, empty `client_config`.

Other GPS 1.x → 4.0 changes checked and not affecting drachenfunke-service:

* Envelope decoding unchanged (`json_decode($message->data())` → `serializer->decode()`), so
  `EventSerializer` works as-is.
* `reject()` gained `use_messenger_retry`; default `false` keeps the 1.x behaviour
  (`modifyAckDeadline(0)` → Pub/Sub redelivers).
* Removed options `queue` / `max_messages_pull` and pubsub-v2 credential renames (`keyFile` →
  `credentials`) — drachenfunke-service uses none of them (auth from the environment).
* New `keepalive()` (Symfony 7.2 keepalive) — additive.

### firebase/php-jwt 6 → 7

* HS256 keys shorter than 256 bits now throw `Provided key is too short` (the CVE fix).
* `nbf`/`iat` error messages now format the offset as `+00:00` instead of `+0000` — two test
  expectations updated.

### Symfony Config 6.4 → 7.4

"Permissible values: …" validation messages gained a trailing `.` — three test expectations in
`ActionTest` and `ActionFunctionalTest` updated.

## Final result (uncommitted in the working tree)

```
 M composer.json        gps-messenger-bundle ^1.6 → ^4.0, php-jwt ^6.10 → ^7.0,
                        extra.symfony.require ^7.4
 M composer.lock
 M config/packages/messenger.php                                restOptions → pull.timeoutMillis
 M tests/Controller/ActionTest.php    message trailing "."
 M tests/Controller/ActionFunctionalTest.php
 M tests/Utils/AuthorizationCheckerTest.php  key length, +00:00
```

`composer build` (phpcs, phpstan, phpunit): green — 238 tests, 3 warnings / 10 PHPUnit notices,
identical to the pipeline's `final-tests` before the change.

Still open: Symfony 8 (needs doctrine-bundle 3 / the `doctrine` step, which is itself blocked by
`facile-it/doctrine-mysql-come-back` 2.x ↔ dbal 4) — the next pipeline run's `symfony` step can
take that from the `^7.4` pin.

## Steps the pipeline would need to do this unattended

1. **`SymfonyStep`: identify and co-bump the third-party cap.** When the dry-run leaves
   framework-bundle behind, run `composer why-not symfony/http-kernel <next-major>`; for each
   non-`symfony/*` blocker, raise its root constraint to its newest major and include it in the
   same `composer update "symfony/*" <blocker> -W` trial.
2. **Unlock advisory-blocked root requirements in the same trial.** If the trial output says a
   root requirement has no loadable versions "because they are affected by security advisories",
   raise that requirement to the lowest non-affected major (here php-jwt `^7.0`) and retry.
   Don't trust the advisory wording for packages that also have a lock conflict — re-check with
   an explicit constraint before believing it.
3. **Use `composer update` with `symfony/*` listed, never `composer require -W`**, so dependents
   of http-kernel (framework-bundle, security-bundle) are unlocked too.
4. **Set `extra.symfony.require` to framework-bundle's new line in the same step**, otherwise
   `-W` scatters transitive components to the next major and breaks doctrine-bundle 2.x at
   container build. Accept downgrades of *transitive* components that are only ahead because
   nothing pinned them (the current `SymfonyVersionLine` guard refuses those).
5. **`UpdateRemainingStep`: try major bumps one package at a time, with `-W`.** A single blocked
   package (facile-it ↔ dbal 4) currently sinks the whole batch.
6. **Known config migrations for the LLM/check block:** GPS `client_config.restOptions` →
   `subscription.pull.timeoutMillis` (pubsub v2 ignores the old key silently, so no test or
   PHPStan error will flag it); php-jwt 7 HMAC key length in tests; message-format test churn.
