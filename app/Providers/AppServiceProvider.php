<?php

namespace App\Providers;

use App\Services\AiTicketAnalyzer;
use App\Services\MockAiTicketAnalyzer;
use App\Services\OpenAiTicketAnalyzer;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\ServiceProvider;
use OpenAI\Client as OpenAIClient;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $apiKey = config('services.openai.key');

        if ($apiKey !== null && $apiKey !== '') {
            $this->app->bind(OpenAIClient::class, function () use ($apiKey) {
                $timeout = config('services.openai.timeout', 30);
                $connectTimeout = config('services.openai.connect_timeout', 10);
                $http = new GuzzleClient([
                    'timeout' => $timeout,
                    'connect_timeout' => $connectTimeout,
                ]);

                return \OpenAI::factory()
                    ->withApiKey($apiKey)
                    ->withHttpClient($http)
                    ->make();
            });
            $this->app->bind(AiTicketAnalyzer::class, function ($app) {
                return new OpenAiTicketAnalyzer(
                    $app->make(OpenAIClient::class),
                    config('services.openai.model', 'gpt-4o-mini'),
                );
            });
        } else {
            $this->app->bind(AiTicketAnalyzer::class, MockAiTicketAnalyzer::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
