<?php

namespace App\Http\Controllers;

use App\Jobs\EnrichTicketWithAi;
use App\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
        ]);

        $ticket = Ticket::create([
            'title' => $validated['title'],
            'description' => $validated['description'],
            'status' => 'open',
        ]);

        EnrichTicketWithAi::dispatch($ticket);

        return response()->json([
            'message' => 'Ticket created',
            'data' => $ticket,
        ], 201);
    }

    public function show(Ticket $ticket): JsonResponse
    {
        return response()->json([
            'data' => $ticket,
        ]);
    }
}

