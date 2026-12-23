# billdogeng-php

[![Docs](https://img.shields.io/badge/docs-server%20SDKs-black)](https://billdog.io/docs/server-sdk)

Official **BilldogEng** server SDK for PHP — the engagement suite for server-side use:
**Analytics**, **Feature Flags** (remote + local evaluation), **Surveys** (data API),
**Messaging** dispatch, and **LLM** observability.

Part of [BillDog](https://billdog.io). It has the same wire format and method
surface as the [Node SDK](https://www.npmjs.com/package/billdogeng-node) and every
other BillDog server SDK, so events and flags behave identically across languages.
Full guide: [billdog.io/docs/server-sdk](https://billdog.io/docs/server-sdk).

## Requirements

- PHP >= 8.1
- ext-curl, ext-zlib

## Install

```bash
composer require billdog/billdogeng:1.2.1-beta.2
```

## Quickstart

```php
use BillDogEng\BillDogEng;

$client = new BillDogEng('bd_secret_test_xxx', [
    'localEvaluation' => true, // evaluate feature flags in this process
    'requestTimeout' => 2000,  // ms: a slow BillDog must not hold up your page
    'maxRetries' => 0,
    // Attach every event to its user
    'beforeSend' => function (array $event) {
        if ($event['event_name'] !== '$groupidentify') {
            $event['properties'] += ['$user_id' => $event['user_id']];
        }
        return $event;
    },
]);

// PHP has no background sender: send what is queued when the request ends
register_shutdown_function(function () use ($client) {
    try {
        $client->shutdown();
    } catch (\Throwable $e) {
        error_log('BillDog events not sent: ' . $e->getMessage());
    }
});

try {
    // Analytics: queued, then sent in batches
    $properties = ['items_count' => 3];
    $client->capture('user-123', 'order_shipped', $properties);

    $groups = ['company' => 'acme']; // tied to a group
    $client->capture('user-123', 'project_created', [], $groups);

    $changes = ['set' => ['plan' => 'pro']];
    $client->setPersonProperties('user-123', $changes);
} catch (\Throwable $e) {
    error_log('BillDog events not sent: ' . $e->getMessage());
}

// Feature flags: pass what the flag's conditions use, the same on every read
$options = ['country' => 'US', 'personProperties' => ['plan' => 'pro']];
try {
    $on = $client->isFeatureEnabled('new_checkout', 'user-123', $options);
    $variant = $client->getFeatureFlag('new_checkout', 'user-123', $options); // true, the variant key, false or null
    $payload = $client->getFeatureFlagPayload('new_checkout', 'user-123', $options);
} catch (\Throwable $e) {
    $on = false; // BillDog could not be reached: treat the flag as off
}
```

Before you rely on it:

- **Keep the before-send hook.** On 1.2.1-beta.1 and earlier it is what attaches an
  event to its user. Without it, events are stored with no customer.
- **User ID:** pass the same ID your app passes to `logIn`. An ID BillDog has not
  seen creates a customer, unless it is a UUID: log that user in from the app
  first, or the event has no customer.
- **User properties:** save them with `setPersonProperties()`. It waits for
  its request but reports no error. When a value must be saved, call
  `POST /v1/user-properties` and check the answer.
- **`identify()` and `groupIdentify()` only record an event**; they save no
  properties. `alias()` moves no purchases or entitlements.
- **Consent:** if **Require consent (server-enforced)** is on in Project Settings →
  Privacy (the default for EU projects), BillDog drops the events, user properties
  and survey answers this SDK sends, and the call still succeeds. Only events with
  purchase, subscription or entitlement in the name are kept. See
  [the guide](https://billdog.io/docs/server-sdk), section 3.
- **Flags that BillDog evaluates** (local evaluation off, or a condition on a
  segment, cohort, survey answer, past event or group property): on 1.2.1-beta.1
  and earlier they read as `true` instead of the variant key and have no variant
  payload, and the country, platform and version options are not sent.

## Surveys (data API)

Survey, question and choice ids are UUIDs. `surveys->list()` returns the survey's;
`surveys->fetch()` returns the others, in `pages[].questions[]`. Name the customer on
every call, or the response stays anonymous. An idempotency key is optional; use a
new one for each response, because BillDog drops the answers of a second response
that reuses one.

```php
$surveys = $client->surveys->list('user-123'); // empty when none is due
$survey  = $client->surveys->fetch('survey-uuid', 'user-123');

$context = ['customerId' => 'user-123'];
$start = $client->surveys->start('survey-uuid', $context);

$answers = [['question_id' => 'question-uuid', 'answer_number' => 9]];
$context['respondentId'] = $start['respondent_id'];
$client->surveys->submit('survey-uuid', $answers, $context);

// Only if the user closes the survey instead of submitting it:
// $client->surveys->abandon('survey-uuid', $start['respondent_id']);
```

## Messaging dispatch

Send a push, email, SMS or in-app message from a script that a person runs. The call
does not use the API key: it takes the dashboard session JWT of a project owner,
admin or developer, and that token expires. For automatic messages, build a journey
in the dashboard.

- **There is no sandbox for this call.** It messages the project's real subscribers,
  also from a `bd_secret_test_` client. Try it on yourself first: in Messaging →
  Subscribers, click the send icon on your row and copy the value under
  **Subscriber IDs**.
- **Turn retries off.** By default, 1.2.1-beta.1 and earlier give up after 10 seconds
  and repeat the call up to three times. The message still goes out once, but you get
  an error while it may still be going out. Use a separate client with
  `'maxRetries' => 0` and a long timeout.
- **After a timeout, a network error or a 5xx, do not send it again.** Some people
  may already have the message. Check Messaging → Messages first.
- **Always set the targeting.** Without it the message goes to everyone.

```php
$sender = new BillDogEng('bd_secret_live_xxx', ['maxRetries' => 0, 'requestTimeout' => 160000]);
try {
    $sender->messaging->dispatch([
        'projectId'   => 'project-uuid',
        'channel'     => 'push', // push | email | sms | in-app | live-activity
        'content'     => ['title' => 'Hi', 'body' => 'There'],
        'targeting'   => ['type' => 'individual', 'subscriberIds' => ['your-own-subscriber-uuid']],
        'scheduling'  => ['deliveryType' => 'immediate'],
        'accessToken' => getenv('BILLDOG_ACCESS_TOKEN'), // dashboard session JWT
    ]);
} catch (\Throwable $e) {
    // It may have been delivered. Check Messaging → Messages; do not send it again.
    error_log('Dispatch result unknown: ' . $e->getMessage());
}
```

## LLM observability

Record a trace after you have answered your user: the call waits for an answer,
retries and can fail. BillDog stores the input and output text in full, so remove
personal data first. Neither may be empty, and the whole trace must stay under 64 KB.

```php
// Run this in a queue worker
try {
    $client->captureTrace([
        'traceId' => 't-1', 'spanId' => 's-1', 'model' => 'claude-opus-4-8',
        'inputText' => 'prompt', 'outputText' => 'completion',
        'promptTokens' => 10, 'completionTokens' => 5, 'durationMs' => 123, 'costUsd' => 0.002,
    ]);
} catch (\Throwable $e) {
    error_log('LLM trace not saved: ' . $e->getMessage());
}
```

## Verifying webhooks

Check each delivery before you act on it.
Pass the raw request body exactly as it arrived (parsing and re-encoding it changes
the bytes), the request headers and the endpoint's signing secret (`whsec_…`). It
returns false for a wrong signature and for a delivery more than 5 minutes from now,
so a captured request can't be replayed later. While a secret is being rotated, each
delivery is signed with both secrets and either one passes.

```php
use BillDogEng\Webhooks;

$body = file_get_contents('php://input');
if (!Webhooks::verify($body, getallheaders(), getenv('BILLDOG_WEBHOOK_SECRET'))) {
    http_response_code(400);
    exit;
}
```

## Configuration

```php
new BillDogEng('bd_secret_test_xxx', [
    'host'            => 'https://api.billdog.io/v1', // base URL
    'flushAt'         => 20,      // batch size that triggers a flush
    'flushInterval'   => 10000,   // ms; opportunistic time-based flush on enqueue
    'maxQueueSize'    => 1000,
    'gzip'            => true,     // gzip large request bodies
    'localEvaluation' => false,    // enable local (server-side) flag evaluation
    'requestTimeout'  => 10000,    // ms
    'maxRetries'      => 3,        // retries for 408 / 429 / 5xx / network errors (see below)
    'enableLogging'   => false,    // 1.2.1-beta.1 and earlier: under PHP-FPM or Apache it is a fatal error
]);
```

`maxRetries`: a retry waits the server's `Retry-After`
(60 s at most; a longer one ends the retries).

Auth: every request sends `X-BillDog-API-Key: <apiKey>` (`bd_secret_test_…` sandbox / `bd_secret_live_…` production),
except **messaging dispatch** (Bearer JWT).

> **Sending inside your request:** PHP has no background thread. `capture()` and
> `identify()` send the queue themselves once 20 events are waiting or 10 seconds have
> passed. On 1.2.1-beta.1 and earlier they can wait and throw `BillDogEngException`. With the default timeout
> and retries that wait is up to about 47 seconds while BillDog can't be reached. In a
> web request keep the short `requestTimeout`, `'maxRetries' => 0` and the `try`/`catch`
> from the quickstart. In a long-running worker, call `flush()` periodically and
> `shutdown()` before exit.

> **Exhausted allowance (`quota_limited`):** ingest answers a drained meter with HTTP
> **200** and a top-level `quota_limited` array — never an error status — so your app is
> never broken by your own BillDog meter filling up. The batch is *not* stored, so the
> SDK suspends the flush loop instead of reporting success: `capture()` and friends
> become no-ops (queueing data that cannot be stored would leak memory in a long-lived
> process), and the reason — the server's own message — is written to your error log
> **once**, at warn level. After 15 minutes one probe batch is sent; if it is stored the
> SDK resumes and logs recovery, otherwise the cooldown restarts silently. `flush()` and
> `shutdown()` never throw or block because of this.

## Local feature-flag evaluation

In `localEvaluation` mode the SDK fetches flag **definitions** from
`POST /feature-flag-definitions`, then evaluates each flag in-process
using the cross-platform `murmurhash3` algorithm shared with the web / iOS / Android
SDKs, so `murmurhash3("flag:{key}:{distinctId}") % 100` buckets a user identically everywhere.
Definitions are cached on the client object: for 5 minutes in a worker, for one request under PHP-FPM.

A flag's **release conditions** (`targeting_rule`) are resolved by `BillDogEng\Targeting`, a
byte-for-byte port of the backend audience engine: AND/OR, date windows, rule status, the full
operator set, and **group membership** all resolve locally, with no server round-trip.

```php
$client->getFeatureFlag('new_checkout', 'user-123', [
    'groups'             => ['organisation' => 'acme'],  // `group` conditions — evaluated locally
    'personProperties'   => ['plan' => 'pro'],           // `attribute` / `entitlement` / `subscription_status`
    'country'            => 'US',
    'platform'           => 'ios',
    'appVersion'         => '2.5',
    'sdkVersion'         => '1.4',
    'experimentVariants' => ['exp-1' => 'treatment'],    // `experiment_variant` conditions
]);
```

Conditions that can only be answered by the database (`segment`, `cohort`, `survey_answer`,
`event_fired_in_window`, `group_property`) are never guessed at: local evaluation returns
`FlagVerdict::Cold` and the SDK falls back to the server for that flag.

## Tests

```bash
composer install && ./vendor/bin/phpunit
```

Covers: (1) 10 captures → one batched POST of 10 events, (2) identify/group/alias shapes,
(3) the 12 canonical murmurhash3 vectors + rollout/targeting/multivariate evaluation,
(4) 503-then-200 retry with backoff against a local stub, (5) survey round-trip +
messaging dispatch + LLM trace payload shapes, (6) **conformance**: bucketing and targeting
asserted against `tests/fixtures/flag-*.json` — vectors generated FROM the backend evaluator,
never from a sibling SDK.

## BillDog Auth

Session-token verification is **not available in this SDK**. The Node, Python
and Go server SDKs verify a BillDog Auth token locally.

Either verify in a service that uses one of those, or call the `auth-introspect`
endpoint over HTTP with your secret key
([example](https://billdog.io/docs/server-sdk), section 8). It tells you whether the session is live
*right now* and returns the user's full entitlement list.

- BillDog accepts 600 calls a minute for each token, then answers 429. Keep each
  answer for 10 seconds, keyed by the token, and let parallel requests share one call.
- A 429, a 5xx or no connection means "could not check": answer 503, not 401.
- Require `claims.sts` to be `"active"` as well as `active: true`: a user who must
  still set up two-factor has a live session with `sts: "pending"`, and is not
  signed in.
- Use your `bd_secret_live_` key for production users. A key from the other
  environment answers `active: false`.

## Documentation and resources

- [Server SDK guide](https://billdog.io/docs/server-sdk) — all languages, configuration and quotas
- [Feature flags](https://billdog.io/docs/feature-flags) — remote and local evaluation
- [Product analytics](https://billdog.io/docs/product-analytics)
- [Surveys](https://billdog.io/docs/surveys)
- [Messaging](https://billdog.io/docs/messaging)
- [LLM observability](https://billdog.io/docs/llm-observability)
- [REST API reference](https://billdog.io/docs/api-reference)
- [Support](https://billdog.io/support) — questions, bugs and feature requests

## Other BillDog SDKs

| Platform | Package | Docs |
|---|---|---|
| iOS (Swift) | [billdog-ios-spm](https://github.com/billdogai/billdog-ios-spm) | [iOS guide](https://billdog.io/docs/ios) |
| Android (Kotlin) | [billdog-android-full](https://github.com/billdogai/billdog-android-full) · [billdog-android-eng](https://github.com/billdogai/billdog-android-eng) | [Android guide](https://billdog.io/docs/android) |
| React Native · Flutter · Web | npm · pub.dev | [React Native](https://billdog.io/docs/react-native) · [Flutter](https://billdog.io/docs/flutter) · [Web](https://billdog.io/docs/web) |
| Superwall bridge (iOS) | [billdog-ios-superwall](https://github.com/billdogai/billdog-ios-superwall) | [Superwall integration](https://billdog.io/docs/superwall-integration) |
| Server (Go, PHP, Node, Python…) | [billdogeng-go](https://github.com/billdogai/billdogeng-go) · [billdogeng-php](https://github.com/billdogai/billdogeng-php) | [Server SDKs](https://billdog.io/docs/server-sdk) |
| AI coding agents (MCP) | [billdog-mcp](https://github.com/billdogai/billdog-mcp) | [MCP server](https://billdog.io/docs/mcp-server) |

Not sure which one you need? See [choosing an SDK](https://billdog.io/docs/sdk-selection).

## License

MIT
