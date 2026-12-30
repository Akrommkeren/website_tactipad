<?php

namespace App\Http\Controllers;

use App\Models\TactipadEvent;
use App\Services\BrailleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TactipadController extends Controller
{
    protected const CACHE_KEY = 'tactipad_current_state_v2';

    /**
     * Get or initialize current device state from cache.
     * Manages 5 cells (each 6 dots, total 30 dots).
     */
    protected function getCurrentState(): array
    {
        $defaultCells = [
            1 => [],
            2 => [],
            3 => [],
            4 => [],
            5 => [],
        ];

        $state = Cache::get(self::CACHE_KEY, [
            'device_id' => 'TACTIPAD-01',
            'cells' => $defaultCells,
            'global_dots' => [],
            'is_reset' => true,
            'source' => 'system',
            'updated_at' => now()->toISOString(),
            'version' => 1,
        ]);

        if (!isset($state['cells']) || count($state['cells']) !== 5) {
            $state['cells'] = $defaultCells;
        }

        // Compute global active dots and resolved characters
        $globalDots = [];
        for ($c = 1; $c <= 5; $c++) {
            $dots = $state['cells'][$c] ?? [];
            foreach ($dots as $d) {
                $globalDots[] = BrailleService::cellAndDotToGlobalDot($c, $d);
            }
        }
        sort($globalDots);
        $state['global_dots'] = $globalDots;

        // Also keep active_dots (cell 1) for backward compatibility
        $state['active_dots'] = $state['cells'][1] ?? [];

        $resolved = BrailleService::resolveAllCells($state['cells']);
        $state['resolved_cells'] = $resolved['cells'];
        $state['word'] = $resolved['word'];
        $state['braille_word'] = $resolved['braille_word'];
        $state['recognized'] = $resolved['cells'][1] ?? null;

        return $state;
    }

    /**
     * Save current device state to cache.
     */
    protected function saveCurrentState(array $state): array
    {
        $state['version'] = ($state['version'] ?? 0) + 1;
        $state['updated_at'] = now()->toISOString();
        Cache::put(self::CACHE_KEY, $state, now()->addHours(24));
        return $state;
    }

    /**
     * Display the main Tactipad web interface.
     */
    public function index()
    {
        $state = $this->getCurrentState();

        return view('pages.tactipad', compact('state'));
    }

    /**
     * Halaman Kamus Baca Braille
     */
    public function kamus()
    {
        $dictionary = BrailleService::getDictionary();
        $manualBookDriveUrl = env('MANUAL_BOOK_DRIVE_URL', 'https://drive.google.com/file/d/1ZkO3Y0pwead-vSw-gKUJjwnXuMM_Y6Ff/view?usp=drive_link');
        return view('pages.kamus', compact('dictionary', 'manualBookDriveUrl'));
    }

    /**
     * Halaman Latihan Soal Braille
     */
    public function latihan()
    {
        $dictionary = BrailleService::getDictionary();
        return view('pages.latihan', compact('dictionary'));
    }

    /**
     * Halaman Pengaturan Tactipad
     */
    public function pengaturan()
    {
        $state = $this->getCurrentState();
        return view('pages.pengaturan', compact('state'));
    }

    /**
     * API: Get current device status.
     */
    public function getStatus(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->getCurrentState(),
        ]);
    }

    /**
     * API: Push hardware or simulated event.
     */
    public function pushEvent(Request $request): JsonResponse
    {
        $action = $request->input('action', 'toggle_dot'); // toggle_dot, dot_press, dot_release, set_dots, set_cell, reset
        $cell = $request->input('cell'); // 1 - 5
        $dot = $request->input('dot'); // 1 - 6
        $globalDot = $request->input('global_dot'); // 1 - 30
        $dotsInput = $request->input('dots'); // array
        $cellsInput = $request->input('cells'); // map of 5 cells
        $source = $request->input('source', 'hardware');
        $deviceId = $request->input('device_id', 'TACTIPAD-01');

        $state = $this->getCurrentState();
        $state['device_id'] = $deviceId;
        $state['source'] = $source;

        // 1. MASS RESET
        if ($action === 'reset' || $action === 'mass_reset') {
            $state['cells'] = [1 => [], 2 => [], 3 => [], 4 => [], 5 => []];
            $state['global_dots'] = [];
            $state['active_dots'] = [];
            $state['is_reset'] = true;
            $state['word'] = '';
            $state['braille_word'] = '';

            $resolved = BrailleService::resolveAllCells($state['cells']);
            $state['resolved_cells'] = $resolved['cells'];
            $state['recognized'] = null;

            $event = null;
            try {
                $event = TactipadEvent::create([
                    'device_id' => $deviceId,
                    'action' => 'reset',
                    'dot_index' => null,
                    'active_dots' => [],
                    'recognized_char' => null,
                    'source' => $source,
                    'raw_payload' => $request->all(),
                ]);
            } catch (\Throwable $e) {}

            try {
                \App\Models\Device::updateOrCreate(
                    ['device_code' => $deviceId],
                    [
                        'status' => 'connected',
                        'last_connected_at' => now(),
                        'connection_type' => in_array($source, ['bluetooth', 'usb_serial', 'wifi', 'simulator']) ? $source : 'simulator',
                    ]
                );
            } catch (\Throwable $e) {}

            $savedState = $this->saveCurrentState($state);

            return response()->json([
                'success' => true,
                'message' => 'Reset masal 30 titik berhasil. Seluruh 5 huruf kembali ke lingkaran kosong.',
                'event' => $event,
                'state' => $savedState,
            ]);
        }

        // 2. Set all 5 cells or all dots at once
        if ($action === 'set_all_cells' && is_array($cellsInput)) {
            for ($c = 1; $c <= 5; $c++) {
                $rawDots = $cellsInput[$c] ?? [];
                $state['cells'][$c] = array_values(array_unique(array_filter(array_map('intval', (array)$rawDots), fn($d) => $d >= 1 && $d <= 6)));
                sort($state['cells'][$c]);
            }
        } elseif ($action === 'set_cell' && $cell && is_array($dotsInput)) {
            $c = max(1, min(5, intval($cell)));
            $state['cells'][$c] = array_values(array_unique(array_filter(array_map('intval', $dotsInput), fn($d) => $d >= 1 && $d <= 6)));
            sort($state['cells'][$c]);
        } elseif ($action === 'set_dots' && is_array($dotsInput)) {
            // If cell specified, set that cell; otherwise default to cell 1
            $c = $cell ? max(1, min(5, intval($cell))) : 1;
            $state['cells'][$c] = array_values(array_unique(array_filter(array_map('intval', $dotsInput), fn($d) => $d >= 1 && $d <= 6)));
            sort($state['cells'][$c]);
        } else {
            // Resolve cell and dot from global_dot (1..30) or cell & dot
            $targetCell = 1;
            $targetDot = 1;

            if ($globalDot !== null) {
                $coord = BrailleService::globalDotToCellAndDot(intval($globalDot));
                $targetCell = $coord['cell'];
                $targetDot = $coord['dot'];
            } elseif ($dot !== null) {
                $targetDot = max(1, min(6, intval($dot)));
                $targetCell = $cell ? max(1, min(5, intval($cell))) : 1;
            }

            $currentCellDots = $state['cells'][$targetCell] ?? [];

            if ($action === 'dot_release') {
                $currentCellDots = array_values(array_diff($currentCellDots, [$targetDot]));
            } elseif ($action === 'dot_press') {
                if (!in_array($targetDot, $currentCellDots)) {
                    $currentCellDots[] = $targetDot;
                }
            } else {
                // toggle_dot
                if (in_array($targetDot, $currentCellDots)) {
                    $currentCellDots = array_values(array_diff($currentCellDots, [$targetDot]));
                } else {
                    $currentCellDots[] = $targetDot;
                }
            }

            sort($currentCellDots);
            $state['cells'][$targetCell] = $currentCellDots;
        }

        // Recalculate global dots
        $globalDots = [];
        $hasAnyDot = false;
        for ($c = 1; $c <= 5; $c++) {
            $dots = $state['cells'][$c] ?? [];
            if (!empty($dots)) $hasAnyDot = true;
            foreach ($dots as $d) {
                $globalDots[] = BrailleService::cellAndDotToGlobalDot($c, $d);
            }
        }
        sort($globalDots);

        $state['global_dots'] = $globalDots;
        $state['active_dots'] = $state['cells'][1] ?? [];
        $state['is_reset'] = !$hasAnyDot;

        $resolved = BrailleService::resolveAllCells($state['cells']);
        $state['resolved_cells'] = $resolved['cells'];
        $state['word'] = $resolved['word'];
        $state['braille_word'] = $resolved['braille_word'];
        $state['recognized'] = $resolved['cells'][$cell ?? 1] ?? $resolved['cells'][1];

        $event = null;
        try {
            $event = TactipadEvent::create([
                'device_id' => $deviceId,
                'action' => $action,
                'dot_index' => $dot ? intval($dot) : ($globalDot ? intval($globalDot) : null),
                'active_dots' => $state['active_dots'],
                'recognized_char' => $state['word'] ?: null,
                'source' => $source,
                'raw_payload' => $request->all(),
            ]);
        } catch (\Throwable $e) {}

        try {
            \App\Models\Device::updateOrCreate(
                ['device_code' => $deviceId],
                [
                    'status' => 'connected',
                    'last_connected_at' => now(),
                    'connection_type' => in_array($source, ['bluetooth', 'usb_serial', 'wifi', 'simulator']) ? $source : 'simulator',
                ]
            );
        } catch (\Throwable $e) {}

        $savedState = $this->saveCurrentState($state);

        return response()->json([
            'success' => true,
            'action' => $action,
            'cell' => $cell ?? 1,
            'dot' => $dot,
            'global_dot' => $globalDot,
            'state' => $savedState,
            'word' => $savedState['word'],
            'resolved_cells' => $savedState['resolved_cells'],
            'recognized' => $savedState['recognized'],
            'active_dots' => $savedState['active_dots'],
            'event' => $event,
        ]);
    }

    /**
     * API: Trigger mass reset.
     */
    public function resetDevice(Request $request): JsonResponse
    {
        $request->merge(['action' => 'reset']);
        return $this->pushEvent($request);
    }

    /**
     * API: Directly set active dots array.
     */
    public function setDots(Request $request): JsonResponse
    {
        $request->validate([
            'dots' => 'required|array',
            'dots.*' => 'integer|between:1,6',
        ]);

        $request->merge(['action' => 'set_dots']);
        return $this->pushEvent($request);
    }

    /**
     * API: Server-Sent Events (SSE) stream for live updates.
     */
    public function streamEvents(Request $request): StreamedResponse
    {
        $response = new StreamedResponse(function () use ($request) {
            $lastVersion = intval($request->query('last_version', 0));
            $startTime = time();

            // Run stream loop for up to 25 seconds
            while (time() - $startTime < 25) {
                if (connection_aborted()) {
                    break;
                }

                $state = $this->getCurrentState();
                $currentVersion = $state['version'] ?? 0;

                if ($currentVersion > $lastVersion) {
                    echo "data: " . json_encode($state) . "\n\n";
                    ob_flush();
                    flush();
                    $lastVersion = $currentVersion;
                }

                echo ": heartbeat\n\n";
                ob_flush();
                flush();

                usleep(400000);
            }
        });

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-store, must-revalidate');
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('Connection', 'keep-alive');

        return $response;
    }

    /**
     * API: Get recent event logs.
     */
    public function getHistory(): JsonResponse
    {
        $history = TactipadEvent::latest()->take(30)->get();
        return response()->json([
            'success' => true,
            'data' => $history,
        ]);
    }

    /**
     * API: Clear logs.
     */
    public function clearHistory(): JsonResponse
    {
        TactipadEvent::truncate();
        return response()->json([
            'success' => true,
            'message' => 'Riwayat event berhasil dibersihkan.',
        ]);
    }

    /**
     * Download or view ESP32 / Arduino sample code for Tactipad device (30 dots / 5 cells).
     */
    public function downloadArduinoSketch()
    {
        $path = resource_path('firmware/tactipad_firmware.ino');
        abort_unless(is_file($path), 404);

        return response(file_get_contents($path), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="tactipad_30dots_firmware.ino"',
        ]);
    }
    /**
     * Google TTS Proxy Stream: Ensures authentic Google Bahasa Indonesia voice across desktop and mobile.
     */
    public function getGoogleTTS(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $text = trim((string) $request->query('text', ''));
        $lang = trim((string) $request->query('lang', 'id'));

        if ($text === '') {
            return response('', 204);
        }

        $url = 'https://translate.google.com/translate_tts?ie=UTF-8&tl=' . urlencode($lang) . '&client=tw-ob&q=' . urlencode(mb_substr($text, 0, 200));

        try {
            $context = stream_context_create([
                'http' => [
                    'header' => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64)\r\n",
                    'timeout' => 4,
                ],
            ]);
            $audio = @file_get_contents($url, false, $context);
            if ($audio !== false && strlen($audio) > 0) {
                return response($audio, 200, [
                    'Content-Type' => 'audio/mpeg',
                    'Content-Length' => strlen($audio),
                    'Accept-Ranges' => 'bytes',
                    'Cache-Control' => 'public, max-age=86400',
                ]);
            }
        } catch (\Throwable $e) {}

        return response('', 502);
    }
}
