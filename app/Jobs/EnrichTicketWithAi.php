<?php

namespace App\Jobs;

use App\Models\Ticket;
use App\Services\AiTicketAnalyzer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Exceptions\TransporterException;

class EnrichTicketWithAi implements ShouldQueue
{
    use Queueable;

    /** Number of times the job may be attempted. */
    public int $tries = 5;

    /** Seconds to wait before retrying: 15s, 30s, 60s, 120s. */
    public array $backoff = [15, 30, 60, 120];

    /** Max seconds the job may run (OpenAI call + DB update). */
    public int $timeout = 90;

    public function __construct(
        protected Ticket $ticket,
    ) {
    }

    /**
     * Execute the job. On retryable errors (429, 5xx, timeout), re-queues with backoff.
     */
    public function handle(AiTicketAnalyzer $analyzer): void
    {
        try {
            $result = $analyzer->analyze($this->ticket->title, $this->ticket->description);
        } catch (RateLimitException $e) {
            $this->release(120);

            return;
        } catch (ErrorException $e) {
            if ($e->getStatusCode() >= 500) {
                $this->release($this->nextBackoffSeconds());

                return;
            }
            throw $e;
        } catch (TransporterException $e) {
            $this->release($this->nextBackoffSeconds());

            return;
        } catch (\Throwable $e) {
            throw $e;
        }

        $this->ticket->fill([
            'category' => $result['category'],
            'sentiment' => $result['sentiment'],
            'suggested_reply' => $result['reply'],
            'urgency' => $result['urgency'],
        ])->save();
    }

    /** Seconds to wait before the next attempt (from backoff array). */
    private function nextBackoffSeconds(): int
    {
        $backoff = $this->backoff;
        $attempt = $this->attempts();

        return is_array($backoff)
            ? ($backoff[min($attempt - 1, count($backoff) - 1)] ?? 120)
            : (int) $backoff;
    }
}
