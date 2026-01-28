<?php

namespace Tests\Feature;

use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;

class TicketApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_ticket_and_it_gets_enriched_by_ai(): void
    {
        $payload = [
            'title' => 'Payment problem',
            'description' => 'I have an issue with my last invoice and I am quite angry, please fix this asap.',
        ];

        $response = $this->postJson('/api/tickets', $payload);

        $response
            ->assertCreated()
            ->assertJsonFragment([
                'title' => $payload['title'],
                'description' => $payload['description'],
                'status' => 'open',
            ]);

        $ticketId = $response->json('data.id');

        // Run the queue worker synchronously for the test so the job is processed.
        $this->artisan('queue:work --once');

        $ticket = Ticket::findOrFail($ticketId);

        $this->assertNotNull($ticket->category);
        $this->assertNotNull($ticket->sentiment);
        $this->assertNotNull($ticket->suggested_reply);
        $this->assertNotNull($ticket->urgency);

        $showResponse = $this->getJson("/api/tickets/{$ticket->id}");

        $showResponse
            ->assertOk()
            ->assertJsonPath('data.id', $ticket->id);
    }
}
