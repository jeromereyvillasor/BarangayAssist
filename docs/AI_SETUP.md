# AI-Assisted Classification: Setup and Safeguards

BarangayAssist uses AI only to **suggest a category** for a citizen concern. A person always confirms it. The provider is Anthropic's Claude through the official PHP SDK (`App\Services\Ai\ClaudeClassifier`). **External calls are off by default and stay off for the defense demo.**

## What the AI may and may not do (verified in code and tests)

| The AI... | Evidence |
|---|---|
| suggests **one** of the active categories (5 today), or none | JSON schema `enum` of the active category IDs; `ClassifierResponseValidator` refuses anything else (`category_not_allowed`) |
| never confirms a category | `ConcernClassificationService` writes only `ai_classifications`; `concerns.category_id` stays empty until a reviewer confirms (`ClaudeClassifierTest`, `AutomaticRoutingTest`) |
| never chooses the municipal office | The office comes from the routing rules (`RoutingConfigurationService`), after human confirmation |
| never assigns personnel, resolves, or closes a concern | Only reviewers assign (`ConcernReviewService`); only the assignee updates status |
| never decides event suggestions | Event suggestions do not use AI at all |
| never blocks a submission | Failures are recorded; the concern still goes to For Review and staff classify manually |

## Switches

Claude is used only when **all three** are set:

```
AI_PROVIDER=anthropic
AI_API_KEY=<secret key>
AI_EXTERNAL_CALLS_ENABLED=true
```

Anything else keeps `UnconfiguredClassifier`: every analysis is recorded as "not configured" and nothing leaves the server. Other settings: `AI_MODEL` (default `claude-opus-5-5`), `AI_BASE_URL` (default `https://api.anthropic.com`; the SDK's own `ANTHROPIC_BASE_URL` variable is ignored), `AI_TIMEOUT_SECONDS` (20), `AI_CONNECT_TIMEOUT_SECONDS` (5), `AI_MAX_ATTEMPTS` (2), `AI_MAX_INPUT_CHARS` (5000), `AI_LOW_CERTAINTY_THRESHOLD` (0.6).

## Safeguards

- **Data minimisation:** only the description (email addresses and phone numbers removed, at most 5,000 characters) and the category list are sent. Never the name, contact details, reference number, location, barangay, or photo.
- **Prompt injection:** the description is wrapped as data, and the system prompt tells the model to ignore instructions inside it; the answer must still pass the schema and validator.
- **Timeouts:** the SDK's own timeout option is advisory only, so the SDK is given a Guzzle client that enforces `AI_TIMEOUT_SECONDS` and `AI_CONNECT_TIMEOUT_SECONDS` (minimum 1 second each).
- **Retries:** the SDK does not retry; the queued job retries timeouts, connection errors, HTTP 429 and 5xx once. Bad key, bad request, refusals, and unusable answers are recorded at once.
- **Credentials:** the key is never logged, sent to the browser, or put into exception messages; unexpected errors are rethrown without the original exception or trace. OpenTelemetry tracing in the SDK is disabled. For production workers, `zend.exception_ignore_args=On` in `php.ini` is recommended as well.
- **Tests never call Anthropic:** `phpunit.xml` forces `AI_PROVIDER` empty; Claude tests use fake transports; building the real network client in the testing environment throws; the isolated scripts force `AI_PROVIDER=`, `AI_API_KEY=`, `AI_EXTERNAL_CALLS_ENABLED=false`.

## Privacy limitations and approval (D15)

- The sanitizer removes email addresses and phone numbers only. **Names, purok or street names, landmarks, social media handles, spelled-out numbers, and health details written inside a description are sent as written.** Someone could be identified from them.
- Sending real resident descriptions to Anthropic needs **the LGU Data Protection Officer's approval (D15)**, an approved privacy notice, and a review of Anthropic's data-retention and model-training terms. The project owner chose Claude (D14); D15 is **pending**.
- Until D15 is approved, the only acceptable use is **synthetic testing**: invented descriptions typed by the team, ideally on a scratch database.

## Activation checklist (only after separate approval)

1. D15 approval recorded; privacy notice updated.
2. Check the waiting jobs (read-only): `php artisan tinker --execute="echo DB::table('jobs')->count();"` and confirm each refers to a concern that should be analysed. Jobs read the description **when they run**, so every unclassified concern submitted after activation is sent.
3. Set the three switches in `.env` (never in the repository), then `php artisan config:cache` (production) or `config:clear` (development), and `php artisan queue:restart`.
4. Make one synthetic test submission and confirm the suggestion appears and still needs confirmation.
5. **To switch off:** `AI_EXTERNAL_CALLS_ENABLED=false`, `config:cache`, `queue:restart`. Concerns keep going to human review.

## Fallback behaviour

| Situation | Result |
|---|---|
| External calls off (default) | Recorded as failed / `not_configured`; staff classify manually |
| Timeout, connection error, 429, 5xx | Retried once by the queue (after 15 s); then recorded as unavailable |
| Bad key or request (4xx), refusal | Recorded as failed at once |
| Empty, malformed, or out-of-list answer | Recorded as invalid |
| Worker not running | Concern stays Submitted; manual review still works |
