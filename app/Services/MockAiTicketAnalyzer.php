<?php

namespace App\Services;

use Illuminate\Support\Str;

class MockAiTicketAnalyzer implements AiTicketAnalyzer
{
    public function analyze(string $title, string $description): array
    {
        // Simulate latency as if calling a real AI provider.
        usleep(500_000);

        $text = Str::of(strtolower($title . ' ' . $description));

        $category = 'General';
        if ($text->contains(['payment', 'invoice', 'refund', 'billing'])) {
            $category = 'Billing';
        } elseif ($text->contains(['bug', 'error', 'issue', 'crash', 'login'])) {
            $category = 'Technical';
        }

        $sentiment = 'neutral';
        if ($text->contains(['angry', 'terrible', 'bad', 'horrible', 'unacceptable'])) {
            $sentiment = 'negative';
        } elseif ($text->contains(['love', 'great', 'awesome', 'thank you'])) {
            $sentiment = 'positive';
        }

        $urgency = 2;
        if ($text->contains(['immediately', 'asap', 'urgent', 'critical']) || $sentiment === 'negative') {
            $urgency = 3;
        } elseif ($sentiment === 'positive') {
            $urgency = 1;
        }

        $reply = sprintf(
            'Hello, thanks for reaching out about your %s issue. We are reviewing your request and will get back to you as soon as possible.',
            strtolower($category)
        );

        return [
            'category' => $category,
            'sentiment' => $sentiment,
            'reply' => $reply,
            'urgency' => $urgency,
        ];
    }
}

