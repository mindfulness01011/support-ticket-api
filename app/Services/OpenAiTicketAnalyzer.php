<?php

namespace App\Services;

use OpenAI\Client as OpenAIClient;

class OpenAiTicketAnalyzer implements AiTicketAnalyzer
{
    private const SYSTEM_PROMPT = <<<PROMPT
You are a Helpful Customer Support Agent. Your task is to analyze support tickets and respond with a single valid JSON object only. Do not add markdown, code fences, or any text outside the JSON.

Given a ticket title and description, you must return exactly this structure (use only these keys and no extra keys):
{"category":"...","sentiment":"...","urgency":N,"reply":"..."}

Rules:
- category: one of "Technical", "Billing", "General", "Other".
- sentiment: one of "Positive", "Neutral", "Negative".
- urgency: integer 1 (low), 2 (medium), or 3 (high). Use sentiment and wording (e.g. "asap", "urgent") to decide.
- reply: a short, empathetic draft reply to the customer (plain text, one or two sentences).

Output nothing but the JSON object. No explanations, no markdown.
PROMPT;

    public function __construct(
        private readonly OpenAIClient $client,
        private readonly string $model,
    ) {}

    public function analyze(string $title, string $description): array
    {
        $userContent = "Title: {$title}\n\nDescription: {$description}";

        $response = $this->client->chat()->create([
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                ['role' => 'user', 'content' => $userContent],
            ],
            'temperature' => 0.3,
        ]);

        $content = $response->choices[0]->message->content ?? '';

        // Strip markdown code block if present
        $content = preg_replace('/^[\s]*```(?:json)?\s*|\s*```[\s]*$/s', '', trim($content));
        $data = json_decode($content, true);

        if (! is_array($data)) {
            throw new \RuntimeException('OpenAI did not return valid JSON: ' . substr($content, 0, 200));
        }

        $category = $this->normalizeCategory($data['category'] ?? 'General');
        $sentiment = $this->normalizeSentiment($data['sentiment'] ?? 'Neutral');
        $urgency = (int) ($data['urgency'] ?? 2);
        $urgency = max(1, min(3, $urgency));
        $reply = (string) ($data['reply'] ?? 'Thank you for contacting us. We will look into this and get back to you soon.');

        return [
            'category' => $category,
            'sentiment' => strtolower($sentiment),
            'reply' => $reply,
            'urgency' => $urgency,
        ];
    }

    private function normalizeCategory(string $value): string
    {
        $v = ucfirst(strtolower(trim($value)));
        return in_array($v, ['Technical', 'Billing', 'General', 'Other'], true) ? $v : 'General';
    }

    private function normalizeSentiment(string $value): string
    {
        $v = ucfirst(strtolower(trim($value)));
        return in_array($v, ['Positive', 'Neutral', 'Negative'], true) ? $v : 'Neutral';
    }
}
