<?php

namespace App\Services;

interface AiTicketAnalyzer
{
    /**
     * Analyze ticket text and return enrichment data.
     *
     * @return array{
     *     category: string,
     *     sentiment: string,
     *     reply: string,
     *     urgency: int
     * }
     */
    public function analyze(string $title, string $description): array;
}
