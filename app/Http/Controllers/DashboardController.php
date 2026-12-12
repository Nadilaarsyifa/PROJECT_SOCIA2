<?php

namespace App\Http\Controllers;

use App\Models\Ticket;
use Illuminate\Http\Request;
use App\Models\TicketEntity;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'period' => ['sometimes', 'required', 'in:all,month,day'],
            'month'  => ['required_if:period,month', 'nullable', 'date_format:Y-m'],
            'date'   => ['required_if:period,day', 'nullable', 'date_format:Y-m-d'],
        ]);

        // Default periode adalah bulan ini
        $period = $validated['period'] ?? 'month';

        // Default bulan dan tanggal jika belum dikirim request
        $selectedMonth = $validated['month'] ?? now()->format('Y-m');
        $selectedDate  = $validated['date'] ?? now()->format('Y-m-d');

        // Query dasar tiket
        $tickets = Ticket::query();

        // Filter berdasarkan event_time
        if ($period === 'month') {
            [$year, $month] = explode('-', $selectedMonth);

            $tickets->whereYear('event_time', $year)
                ->whereMonth('event_time', $month);
        } elseif ($period === 'day') {
            $tickets->whereDate('event_time', $selectedDate);
        }

        // Total tiket sesuai periode
        $totalTickets = (clone $tickets)->count();

        // Komposisi Detection (Agregasi langsung via SQL)
        $detectionStats = (clone $tickets)
            ->selectRaw("COALESCE(NULLIF(TRIM(detection), ''), 'Tidak tercatat') AS label, COUNT(*) AS total")
            ->groupBy('label')
            ->orderByDesc('total')
            ->get();

        // Distribusi Risk Level (Agregasi langsung via SQL)
        $riskStats = (clone $tickets)
            ->selectRaw("COALESCE(NULLIF(TRIM(risk_level), ''), 'Tidak tercatat') AS label, COUNT(*) AS total")
            ->groupBy('label')
            ->orderByDesc('total')
            ->get();

        // Data tiket untuk tabel pemantauan penanganan
        $handlingTickets = (clone $tickets)
            ->with([
                'aiAnalysis.actionChecklists',
                'handler',
            ])
            ->orderByDesc('event_time')
            ->get();

        // Menghitung status penanganan setiap tiket
        foreach ($handlingTickets as $ticket) {
            $checklists = $ticket->aiAnalysis?->actionChecklists ?? collect();

            $totalActions = $checklists->count();

            $completedActions = $checklists
                ->where('status', 'Completed')
                ->count();

            if ($totalActions === 0 || $completedActions === 0) {
                $handlingStatus = 'Belum Ditangani';
            } elseif ($completedActions < $totalActions) {
                $handlingStatus = 'Sedang Ditangani';
            } else {
                $handlingStatus = 'Selesai';
            }

            $ticket->setAttribute('handling_status', $handlingStatus);
        }

        return view('dashboard', compact(
            'period',
            'selectedMonth',
            'selectedDate',
            'totalTickets',
            'detectionStats',
            'riskStats',
            'handlingTickets'
        ));
    }

    public function detectionPattern(Request $request)
    {
        $validated = $request->validate([
            'detection' => ['required', 'string'],
            'period'    => ['required', 'in:all,month,day'],
            'month'     => ['required_if:period,month', 'nullable', 'date_format:Y-m'],
            'date'      => ['required_if:period,day', 'nullable', 'date_format:Y-m-d'],
        ]);

        $query = TicketEntity::query()
            ->join('tickets', 'ticket_entities.no_ticket', '=', 'tickets.no_ticket')
            ->where('tickets.detection', $validated['detection'])
            ->whereNotNull('ticket_entities.entity_value')
            ->where('ticket_entities.entity_value', '!=', '');

        if ($validated['period'] === 'month') {
            [$year, $month] = explode('-', $validated['month']);

            $query->whereYear('tickets.event_time', $year)
                ->whereMonth('tickets.event_time', $month);
        } elseif ($validated['period'] === 'day') {
            $query->whereDate('tickets.event_time', $validated['date']);
        }

        $entities = $query
            ->select([
                'ticket_entities.entity_type',
                'ticket_entities.entity_role',
                'ticket_entities.entity_value',
            ])
            ->selectRaw('COUNT(DISTINCT ticket_entities.no_ticket) AS total_tickets')
            ->groupBy(
                'ticket_entities.entity_type',
                'ticket_entities.entity_role',
                'ticket_entities.entity_value'
            )
            ->orderByDesc('total_tickets')
            ->get()
            ->groupBy(
                fn($item) =>
                $item->entity_type . '|' . ($item->entity_role ?? '')
            )
            ->map(fn($items) => $items->take(10)->values());

        return response()->json([
            'detection' => $validated['detection'],
            'groups' => $entities,
        ]);
    }
}
