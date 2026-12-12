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

        // Kumpulkan entitas per tiket agar tidak terjadi penggandaan
        // baris akibat JOIN beberapa jenis entitas.
        $entities = DB::table('ticket_entities')
            ->select('no_ticket')
            ->selectRaw("
            GROUP_CONCAT(DISTINCT CASE
                WHEN entity_type = 'username'
                THEN entity_value
            END SEPARATOR ', ') AS username
        ")
            ->selectRaw("
            GROUP_CONCAT(DISTINCT CASE
                WHEN entity_type = 'ip' AND entity_role = 'source'
                THEN entity_value
            END SEPARATOR ', ') AS source_ip
        ")
            ->selectRaw("
            GROUP_CONCAT(DISTINCT CASE
                WHEN entity_type = 'ip' AND entity_role = 'destination'
                THEN entity_value
            END SEPARATOR ', ') AS destination_ip
        ")
            ->selectRaw("
            GROUP_CONCAT(DISTINCT CASE
                WHEN entity_type = 'port' AND entity_role = 'destination'
                THEN entity_value
            END SEPARATOR ', ') AS destination_port
        ")
            ->selectRaw("
            GROUP_CONCAT(DISTINCT CASE
                WHEN entity_type = 'hostname'
                THEN entity_value
            END SEPARATOR ', ') AS hostname
        ")
            ->groupBy('no_ticket');

        $query = DB::table('tickets as t')
            ->leftJoinSub($entities, 'e', function ($join) {
                $join->on('e.no_ticket', '=', 't.no_ticket');
            })
            ->where('t.detection', $validated['detection'])
            ->whereNotNull('e.no_ticket');

        if ($validated['period'] === 'month') {
            [$year, $month] = explode('-', $validated['month']);

            $query->whereYear('t.event_time', $year)
                ->whereMonth('t.event_time', $month);
        } elseif ($validated['period'] === 'day') {
            $query->whereDate('t.event_time', $validated['date']);
        }

        $patterns = $query
            ->selectRaw("COALESCE(e.username, '—') AS username")
            ->selectRaw("COALESCE(e.source_ip, '—') AS source_ip")
            ->selectRaw("COALESCE(e.destination_ip, '—') AS destination_ip")
            ->selectRaw("COALESCE(e.destination_port, '—') AS destination_port")
            ->selectRaw("COALESCE(e.hostname, '—') AS hostname")
            ->selectRaw('COUNT(DISTINCT t.no_ticket) AS total_tickets')
            ->groupBy(
                'e.username',
                'e.source_ip',
                'e.destination_ip',
                'e.destination_port',
                'e.hostname'
            )
            ->orderByDesc('total_tickets')
            ->get();

        return response()->json([
            'detection' => $validated['detection'],
            'patterns'  => $patterns,
        ]);
    }
}
