<?php

namespace App\Http\Controllers;

use App\Exports\AllTicketsExport;
use App\Models\ActionChecklist;
use App\Models\AIAnalysis;
use App\Models\Ticket;
use App\Services\AlertAnalyzer;
use App\Services\KnowledgeBaseRetriever;
use App\Services\TicketParser;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class TicketController extends Controller
{
    public function reset(Request $request): RedirectResponse
    {
        $request->session()->forget('active_analysis_ticket_no');

        return redirect()
            ->route('tickets.create')
            ->with('success');
    }

    public function create(Request $request): View
    {
        $ticketNo = $request->query('ticket')
            ?? $request->session()->get('active_analysis_ticket_no');

        $analysis = null;
        $ticket = null;

        if ($ticketNo) {
            $analysis = AIAnalysis::with('actionChecklists')
                ->where('no_ticket', $ticketNo)
                ->first();

            if ($analysis) {
                $analysis->setRelation(
                    'actionChecklists',
                    $analysis->actionChecklists->sortBy('action_order')->values()
                );

                $ticket = Ticket::where('no_ticket', $ticketNo)->first();
            }
        }

        return view('tickets.create', compact('analysis', 'ticket'));
    }

    public function store(
        Request $request,
        TicketParser $ticketParser,
        AlertAnalyzer $analyzer,
        KnowledgeBaseRetriever $knowledgeBaseRetriever
    ): RedirectResponse {
        // Maksimal tiga panggilan Ollama (ringkasan bisa diulang sekali).
        set_time_limit(780);

        $request->validate([
            'raw_message' => ['required', 'string'],
        ], [
            'raw_message.required' => 'Silakan tempelkan alert Magnus terlebih dahulu.',
        ]);

        $rawMessage = $request->input('raw_message');
        $data = $ticketParser->parse($rawMessage);

        $validation = Validator::make($data, [
            'no_ticket' => ['required', 'string', 'max:255'],
            'detection' => ['required', 'string', 'max:255'],
        ], [
            'no_ticket.required' => 'Nomor tiket tidak ditemukan dalam alert.',
            'detection.required' => 'Detection tidak ditemukan dalam alert.',
        ]);

        if ($validation->fails()) {
            return back()->withErrors($validation)->withInput();
        }

        if (Ticket::where('no_ticket', $data['no_ticket'])->exists()) {
            return back()
                ->withErrors(['raw_message' => 'Ticket ' . $data['no_ticket'] . ' sudah terdaftar.'])
                ->withInput();
        }

        $eventTime = null;

        if (!empty($data['event_time'])) {
            try {
                $eventTime = Carbon::parse($data['event_time']);
            } catch (Throwable $e) {
                return back()
                    ->withErrors(['raw_message' => 'Format Waktu Kejadian tidak dapat dibaca.'])
                    ->withInput();
            }
        }

        // Instruksi dari alert diprioritaskan; Knowledge Base hanya jika alert tidak punya.
        $hasAlertHandling = $this->hasHandlingSection($rawMessage);
        $sourceInstructions = $hasAlertHandling ? $this->extractHandlingInstructions($rawMessage) : [];
        $knowledgeContext = '';

        if (!$hasAlertHandling) {
            $references = $knowledgeBaseRetriever->retrieve($rawMessage, $data['detection'] ?? null);

            foreach ($references as $index => $reference) {
                $knowledgeContext .= "\n\nReferensi " . ($index + 1) . ":\n";
                $knowledgeContext .= 'Judul: ' . $reference->title . "\n";
                $knowledgeContext .= 'Kategori: ' . ($reference->category ?? '-') . "\n";
                $knowledgeContext .= 'Isi: ' . $reference->content . "\n";
                $knowledgeContext .= 'Sumber: ' . ($reference->source ?? '-') . "\n";

                foreach ($this->extractHandlingInstructions((string) $reference->content) as $instruction) {
                    $sourceInstructions[] = [
                        'section' => 'KB: ' . $reference->title . ' / ' . $instruction['section'],
                        'text' => $instruction['text'],
                    ];
                }
            }
        }

        logger()->info('Sumber penanganan', [
            'source' => $hasAlertHandling ? 'alert_magnus' : 'knowledge_base',
            'instruction_count' => count($sourceInstructions),
        ]);

        try {
            $narrative = $analyzer->narrative($this->removePotentialImpactSection($rawMessage));

            if ($narrative['problems'] !== []) {
                return back()
                    ->withErrors([
                        'raw_message' => 'Analisis AI memuat nilai yang tidak ada di alert, sehingga tiket belum disimpan. Detail: '
                            . implode(' ', array_slice($narrative['problems'], 0, 3)),
                    ])
                    ->withInput();
            }

            $handling = $analyzer->handling(
                $rawMessage,
                $sourceInstructions,
                $knowledgeContext,
                $narrative['attention_points']
            );
        } catch (Throwable $e) {
            report($e);

            return back()
                ->withErrors(['raw_message' => 'Analisis AI gagal. Tiket belum disimpan. Silakan coba lagi.'])
                ->withInput();
        }

        $warnings = $handling['warnings'];

        if ($hasAlertHandling && $sourceInstructions === []) {
            $warnings[] = 'Bagian penanganan pada alert tidak berhasil diekstrak. Periksa instruksi asli pada alert.';
        }

        try {
            DB::transaction(function () use ($data, $rawMessage, $eventTime, $narrative, $handling) {
                // 1. Simpan tiket utama.
                $ticket = Ticket::create([
                    'no_ticket' => $data['no_ticket'],
                    'offense_id' => $data['offense_id'] ?? null,
                    'detection' => $data['detection'],
                    'risk_level' => $data['risk_level'] ?? null,
                    'event_time' => $eventTime,
                    'status' => $data['status'] ?? 'Open',
                    'raw_message' => $rawMessage,
                    'inserted_at' => now(),
                    'id_user' => Auth::user()->id_user,
                ]);

                // 2. Simpan entitas yang berhasil ditemukan parser.
                foreach ($data['entities'] ?? [] as $entity) {
                    $ticket->entities()->create([
                        'entity_type' => $entity['entity_type'],
                        'entity_role' => $entity['entity_role'],
                        'entity_value' => $entity['entity_value'],
                    ]);
                }

                // 3. Simpan hasil analisis AI.
                $analysis = AIAnalysis::create([
                    'no_ticket' => $data['no_ticket'],
                    'summary' => $narrative['summary'],
                    'attention_point' => implode("\n", $narrative['attention_points']),
                ]);

                // 4. Simpan checklist penanganan.
                foreach (array_values($handling['steps']) as $index => $step) {
                    ActionChecklist::create([
                        'id_analysis' => $analysis->id_analysis,
                        'action' => trim($step),
                        'status' => 'Pending',
                        'action_order' => $index + 1,
                    ]);
                }
            });
        } catch (Throwable $e) {
            report($e);

            return back()
                ->withErrors(['raw_message' => 'Tiket atau hasil analisis gagal disimpan. Periksa log Laravel.'])
                ->withInput();
        }

        $request->session()->put('active_analysis_ticket_no', $data['no_ticket']);

        $redirect = redirect()->route('tickets.create', ['ticket' => $data['no_ticket']]);

        return $warnings !== []
            ? $redirect->with('analysis_warnings', $warnings)
            : $redirect;
    }

    public function index(Request $request): View
    {
        $query = Ticket::with(['user', 'aiAnalysis.actionChecklists', 'handler']);

        if ($request->filled('search')) {
            $search = trim($request->input('search'));

            $query->where(function ($q) use ($search) {
                $q->where('no_ticket', 'like', "%{$search}%")
                    ->orWhere('detection', 'like', "%{$search}%");
            });
        }

        if ($request->filled('event_date')) {
            $request->validate(['event_date' => ['date_format:Y-m-d']]);
            $query->whereDate('event_time', $request->input('event_date'));
        }

        $tickets = $query->orderByDesc('inserted_at')->paginate(10)->withQueryString();

        $years = Ticket::query()
            ->whereNotNull('event_time')
            ->selectRaw('YEAR(event_time) as year')
            ->distinct()
            ->orderByDesc('year')
            ->pluck('year');

        return view('tickets.index', compact('tickets', 'years'));
    }

    public function export(Request $request)
    {
        $years = Ticket::query()
            ->whereNotNull('event_time')
            ->selectRaw('YEAR(event_time) as year')
            ->distinct()
            ->pluck('year')
            ->map(fn($year) => (int) $year)
            ->all();

        $request->validate([
            'year' => ['required', 'integer', \Illuminate\Validation\Rule::in($years)],
            'month' => ['nullable', 'integer', 'between:1,12'],
        ]);

        $year = (int) $request->input('year');
        $month = $request->filled('month') ? (int) $request->input('month') : null;

        $fileName = 'SOCIA2_Tickets_' . $year;

        if ($month !== null) {
            $fileName .= '_' . sprintf('%02d', $month);
        }

        return Excel::download(new AllTicketsExport($year, $month), $fileName . '.xlsx');
    }

    public function destroy(string $no_ticket): RedirectResponse
    {
        $ticket = Ticket::findOrFail($no_ticket);

        DB::transaction(function () use ($ticket) {
            $ticket->delete();
        });

        return redirect()
            ->route('tickets.index')
            ->with('success', 'Ticket berhasil dihapus.');
    }

    // ===== Ekstraksi instruksi penanganan (deterministik, tanpa AI) =====

    private const HEADING_KEYWORDS = 'containment|eradication|recovery|remediation|mitigation'
        . '|response(?:[ \t]+actions?)?|recommended[ \t]+actions?|action[ \t]+required'
        . '|action[ \t]+(?:yang[ \t]+)?perlu[ \t]+dilakukan|handling[ \t]+steps?'
        . '|langkah[ \t]+pemeriksaan|langkah[ \t]+penanganan|langkah[ \t]+pemulihan'
        . '|rekomendasi[ \t]+penanganan'
        . '|ticket[ \t]+closing[ \t]+requirements?|closing[ \t]+requirements?'
        . '|persyaratan[ \t]+penutupan[ \t]+tiket';

    private const BULLET = '(?:[-*•▪◦–]|\d+[.)]|[a-zA-Z][.)])';

    private const CONDITION_START = '/^(?:if|jika|apabila|bila|unless|when|kecuali)\b/iu';

    private function hasHandlingSection(string $raw): bool
    {
        foreach (preg_split('/\R/u', $raw) as $line) {
            if ($this->handlingHeading($line) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, array{section: string, text: string}> */
    private function extractHandlingInstructions(string $raw): array
    {
        $items = [];
        $inSection = false;
        $section = '';
        $sectionStart = 0;
        $stack = [];
        $lastIndent = 0;

        foreach (preg_split('/\R/u', $raw) as $line) {
            $trim = trim($line);
            if ($trim === '') {
                continue;
            }

            if (($heading = $this->handlingHeading($line)) !== null) {
                $inSection = true;
                $section = $heading['title'];
                $stack = [];
                $lastIndent = 0;
                $sectionStart = count($items);
                if ($heading['inline'] !== '') {
                    $items[] = ['section' => $section, 'text' => $heading['inline']];
                }
                continue;
            }

            if (!$inSection) {
                continue;
            }

            if ($this->isOtherHeading($trim)) {
                $inSection = false;
                $stack = [];
                continue;
            }

            $indent = $this->indentOf($line);

            if (preg_match('/^\s*' . self::BULLET . '\s+(.+)$/u', $line, $m)) {
                $text = $this->clean($m[1]);
                if ($text === '') {
                    continue;
                }
                $lastIndent = $indent;
                $this->pushText($items, $stack, $section, $text, $indent, $sectionStart, true);
                continue;
            }

            $text = $this->clean($trim);
            if ($text === '') {
                continue;
            }

            $canAppend = count($items) > $sectionStart && !str_ends_with($text, ':');
            if ($canAppend && ($indent > $lastIndent || preg_match(self::CONDITION_START, $text))) {
                $items[count($items) - 1]['text'] .= ' ' . $text;
                continue;
            }

            $this->pushText($items, $stack, $section, $text, $indent, $sectionStart, false);
            $lastIndent = $indent;
        }

        return $items;
    }

    private function pushText(
        array &$items,
        array &$stack,
        string $section,
        string $text,
        int $indent,
        int $sectionStart,
        bool $isBullet
    ): void {
        while ($stack !== []) {
            $top = end($stack);
            $isChild = $top['indent'] < $indent
                || ($top['indent'] === $indent && $top['context'] && !$top['bullet'] && $isBullet);
            if ($isChild) {
                break;
            }
            array_pop($stack);
        }

        $parent = $stack !== [] ? end($stack) : null;
        $isContext = str_ends_with($text, ':');

        if (
            $parent !== null && !$parent['context'] && $parent['index'] !== null
            && $parent['index'] >= $sectionStart && !$isContext
            && preg_match(self::CONDITION_START, $text)
        ) {
            $items[$parent['index']]['text'] .= ' ' . $text;

            return;
        }

        $prefix = ($parent !== null && $parent['context'])
            ? rtrim($parent['full'], ': ') . ': '
            : '';
        $full = $prefix . $text;
        $index = null;

        if (!$isContext) {
            $items[] = ['section' => $section, 'text' => $full];
            $index = count($items) - 1;
        }

        $stack[] = [
            'indent' => $indent,
            'full' => $full,
            'context' => $isContext,
            'bullet' => $isBullet,
            'index' => $index,
        ];
    }

    private function handlingHeading(string $line): ?array
    {
        $pattern = '/^[ \t]{0,6}(?:#{1,6}[ \t]*)?(?:\*{1,2}[ \t]*)?(?:(?:\d+|[A-Za-z])[.)][ \t]*)?'
            . '(?<title>' . self::HEADING_KEYWORDS . ')\b(?<tail>.*)$/iu';

        if (!preg_match($pattern, $line, $m)) {
            return null;
        }

        $tail = trim($m['tail']);
        $inline = '';

        if (preg_match('/^\**\s*[:\-–]\s*\**\s*(.+)$/u', $tail, $t)) {
            $inline = $this->clean($t[1]);
        } elseif (count(preg_split('/\s+/u', $tail, -1, PREG_SPLIT_NO_EMPTY)) > 4) {
            return null;
        }

        return ['title' => trim($m['title']), 'inline' => $inline];
    }

    private function isOtherHeading(string $trim): bool
    {
        if (preg_match('/^' . self::BULLET . '\s+/u', $trim)) {
            return false;
        }
        if (preg_match('/^#{1,6}\s*\S/u', $trim)) {
            return true;
        }
        if (preg_match('/^\*\*[^*]+\*\*:?$/u', $trim)) {
            return true;
        }

        $words = count(preg_split('/\s+/u', $trim, -1, PREG_SPLIT_NO_EMPTY));

        if (
            str_ends_with($trim, ':') && $words <= 4
            && !preg_match('/^(jika|apabila|bila|if|when|pastikan|lakukan|ensure)\b/iu', $trim)
        ) {
            return true;
        }

        return mb_strlen($trim) >= 4
            && $words <= 6
            && preg_match('/\p{L}/u', $trim)
            && $trim === mb_strtoupper($trim);
    }

    private function indentOf(string $line): int
    {
        preg_match('/^[ \t]*/', $line, $m);

        return strlen(str_replace("\t", '    ', $m[0]));
    }

    private function clean(string $text): string
    {
        $text = str_replace('**', '', $text);
        $text = preg_replace('/^\[[ xX]?\]\s*/u', '', trim($text));
        $text = preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }

    private function removePotentialImpactSection(string $raw): string
    {
        $result = [];
        $skip = false;

        foreach (preg_split('/\R/u', $raw) as $line) {
            $trim = trim($line);

            if (preg_match(
                '/^(?:#{1,6}\s*)?(?:\*\*)?\s*(?:Dampak Potensial|Potential Impact)\b\s*:?\s*(?:\*\*)?\s*:?.*$/iu',
                $trim
            )) {
                $skip = true;
                continue;
            }

            if ($skip && preg_match('/^(?:#{1,6}\s*\S|\*\*[^*]+\*\*:?)$/u', $trim)) {
                $skip = false;
            }

            if (!$skip) {
                $result[] = $line;
            }
        }

        return implode("\n", $result);
    }
}