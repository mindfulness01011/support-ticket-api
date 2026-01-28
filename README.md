## Smart Support Ticket System (Backend Test)

This is a small Laravel-based backend API where users can submit support tickets and an AI Agent enriches them with:

- category (e.g. Technical / Billing / General)
- sentiment (Positive / Neutral / Negative)
- suggested reply
- urgency (1–3)

When `OPENAI_API_KEY` is set in `.env`, the app uses the real OpenAI API (GPT-4o-mini by default). If it is empty, a rule-based mock analyzer is used instead.

### 1. Stack

- **Language**: PHP 8.2+
- **Framework**: Laravel 12 (fresh skeleton)
- **Database**: SQLite (default), easy to switch to MySQL/Postgres via `.env`
- **Queue**: database queue (jobs table)

### 1.1 Architecture & design

- **Layers**: `API → Controller → Job (queue) → AiTicketAnalyzer`. The controller persists the ticket and dispatches a job; the job calls the analyzer and writes back to the same row. No business logic in the controller beyond validation and orchestration.
- **Design patterns**:
  - **Strategy**: `AiTicketAnalyzer` is an interface; `OpenAiTicketAnalyzer` and `MockAiTicketAnalyzer` are interchangeable. This keeps AI provider behind a contract and makes tests and provider swap straightforward.
  - **Dependency injection**: The analyzer is bound in `AppServiceProvider` and injected into the job. No `new` or static calls for the AI client.
  - **Queue / asynchronous processing**: AI runs in a background job so the HTTP response is fast and failures/retries stay out of the request lifecycle.
- **Why async (queue)?**  
  AI calls are slow and can be flaky. Doing them in the request would hurt latency and user experience. Returning “Ticket created” immediately and filling AI fields a few seconds later keeps the API responsive, allows retries without blocking the client, and scales better (workers can be scaled independently). Sync would only be justified if the client had to see the enrichment in the same response.

### 1.2 Data model & indexing

- **`tickets`**: `id`, `title`, `description`, `status`, `category`, `sentiment`, `suggested_reply`, `urgency`, `created_at`, `updated_at`.  
- **Indexes** (see migration `*_add_indexes_to_tickets_table`):
  - `status` — filtering open/resolved (dashboards, workload).
  - `category` — filtering by category (routing, reporting).
  - `created_at` — sorting “newest first” and time-range queries.
  - `(status, created_at)` — composite for the common “open tickets, newest first” list without full scan.

### 1.3 Resilience (retry, timeout, rate limit)

- **HTTP timeout**: The OpenAI client uses a Guzzle client with `timeout` and `connect_timeout` (`OPENAI_TIMEOUT`, `OPENAI_CONNECT_TIMEOUT` in `.env`, default 30s / 10s). Requests that hang are cut instead of blocking the worker.
- **Job retries**: `EnrichTicketWithAi` has `$tries = 5`, `$backoff = [15, 30, 60, 120]`, `$timeout = 90`. If the job fails (exception), Laravel retries up to 5 times with increasing delay.
- **Rate limit (429)**: On OpenAI’s `RateLimitException`, the job calls `$this->release(120)` and returns without failing, so it is retried once after 2 minutes instead of consuming an attempt.
- **Server errors (5xx)**: On `ErrorException` with status ≥ 500, the job releases with the next backoff delay (15s, 30s, 60s, 120s) and returns, so the job is retried later.
- **Connection / transport errors**: On `TransporterException` (timeout, connection refused, etc.), the job releases with backoff and retries.
- **Non‑retryable errors** (e.g. 4xx other than 429, invalid JSON): the exception is rethrown, the job fails and is moved to `failed_jobs` after exhausting retries.

### 2. How to set up the project (Docker or Local)

**Local**

From the project root (`support-ticket-api`):

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
```

By default the app uses SQLite, so you don't need to create any database manually.

**Docker**

No Docker setup is included in this repo. Use the local steps above. To run in Docker, use a PHP 8.2+ image, run `composer install`, set `.env`, and run `php artisan migrate` and `php artisan serve` (and `php artisan queue:work` in another container if you use the queue).

**How to run the migrations**

From the project root, run:

```bash
php artisan migrate
```

This applies all migrations (including `create_tickets_table` and `add_indexes_to_tickets_table`).

**OpenAI (optional):** To use the real OpenAI API for ticket enrichment, set in `.env`:

```bash
OPENAI_API_KEY=sk-...
OPENAI_MODEL=gpt-4o-mini
OPENAI_TIMEOUT=30
OPENAI_CONNECT_TIMEOUT=10
```

Leave `OPENAI_API_KEY` empty to use the built-in mock. Do not commit `.env` or share your API key. Timeouts and retry/backoff are described in §1.3.

To run the HTTP server:

```bash
php artisan serve
```

To run the queue worker (for async AI processing):

```bash
php artisan queue:work
```

To run the test suite:

```bash
php artisan test
```

### 3. API Endpoints

- **POST** `/api/tickets`
  - Body: `{ "title": "string", "description": "string" }`
  - Behavior:
    - Creates a `Ticket` with status `open`.
    - Dispatches a queued job that calls the AI analyzer to fill `category`, `sentiment`, `suggested_reply`, and `urgency`.
    - Returns immediately:
      - `201 Created`
      - `{ "message": "Ticket created", "data": { ...ticket fields... } }`

- **GET** `/api/tickets/{id}`
  - Returns the stored ticket including the AI-enriched fields once the background job has completed.

### 3.1. Swagger / OpenAPI

- **Swagger UI**: `http://127.0.0.1:8000/docs`
- **OpenAPI spec**: `http://127.0.0.1:8000/openapi.yaml`

### 4. AI Integration & Prompt Strategy

**Prompt strategy (how the AI is kept on instruction):** The system prompt fixes the model’s role (“Helpful Customer Support Agent”), lists the exact JSON keys (`category`, `sentiment`, `urgency`, `reply`) and allowed values, and states that the response must be **only** that JSON object—no markdown, no code fences, no extra text. The user message repeats the required structure. In code, the reply is trimmed of common markdown wrappers (` ```json … ``` `) before `json_decode`, and we normalise/validate enums (e.g. unknown category → `General`) so parsing is robust even when the model drifts slightly.

The app uses the `AiTicketAnalyzer` interface. When `OPENAI_API_KEY` is set, `OpenAiTicketAnalyzer` calls the OpenAI Chat API; otherwise `MockAiTicketAnalyzer` runs a rule-based classification (keywords for category/sentiment, urgency from wording).

The **OpenAI system prompt** instructs the model as follows:

- Act as a **Helpful Customer Support Agent**.
- Read the ticket title and description and:
  - Choose a `category` (Technical/Billing/General/Other).
  - Choose a `sentiment` (Positive/Neutral/Negative).
  - Choose an `urgency` from 1–3 based on sentiment and wording.
  - Draft a short, empathetic `reply` to the user.
- **Crucially**, **respond only with a single JSON object**, no markdown, no explanations:

```json
{
  "category": "Billing",
  "sentiment": "Negative",
  "urgency": 3,
  "reply": "..."
}
```

The controller and job are coded as if this JSON is returned verbatim from the provider, keeping the AI logic isolated behind the `AiTicketAnalyzer` interface and making it easy to swap the mock for a real HTTP client later.

### 5. Code structure (relevant to this task)

- `app/Http/Controllers/TicketController.php` — validation, create ticket, dispatch job, show ticket.
- `app/Jobs/EnrichTicketWithAi.php` — queue job; resolves `AiTicketAnalyzer`, runs `analyze()`, updates the ticket.
- `app/Services/AiTicketAnalyzer.php` — interface.
- `app/Services/OpenAiTicketAnalyzer.php` — OpenAI Chat usage, prompt, JSON parse.
- `app/Services/MockAiTicketAnalyzer.php` — rule-based fallback when no API key.
- `app/Providers/AppServiceProvider.php` — binds `AiTicketAnalyzer` to OpenAI or mock depending on `OPENAI_API_KEY`.
- `routes/api.php` — `POST /api/tickets`, `GET /api/tickets/{id}`.
- `database/migrations/*_create_tickets_table.php` — schema; `*_add_indexes_to_tickets_table.php` — indexes.
- `tests/Feature/TicketApiTest.php` — create ticket, run one job, assert enrichment and GET response.

