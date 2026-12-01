<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\{Audit, OllamaService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LlmController extends Controller
{
    public function status(OllamaService $ollama)
    {
        return response()->json($ollama->getStatus());
    }

    public function updateSettings(Request $r, OllamaService $ollama)
    {
        $user = $r->user();
        if (!$user || !$user->isAdmin()) {
            abort(403, 'Hanya Admin atau Super Admin yang dapat mengubah konfigurasi Ollama.');
        }

        $d = $r->validate([
            'base_url' => 'nullable|string|max:255',
            'default_model' => 'nullable|string|max:120',
        ]);

        try {
            if (!empty($d['base_url'])) {
                $ollama->setBaseUrl($d['base_url']);
            }
            if (!empty($d['default_model'])) {
                $ollama->setDefaultModel($d['default_model']);
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        Audit::log('llm.settings.update', $d['base_url'] ?? $d['default_model'] ?? 'ollama');
        return response()->json($ollama->getStatus());
    }

    public function startService(Request $r, OllamaService $ollama)
    {
        $user = $r->user();
        if (!$user || !$user->isAdmin()) {
            abort(403, 'Hanya Admin atau Super Admin yang dapat menyalakan layanan Ollama.');
        }

        try {
            $res = $ollama->startLocalDaemon();
            Audit::log('llm.service.start', 'ollama');
            return response()->json($res);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    public function pullModel(Request $r, OllamaService $ollama)
    {
        $user = $r->user();
        if (!$user || !$user->isAdmin()) {
            abort(403, 'Hanya Admin atau Super Admin yang dapat mengunduh model Ollama.');
        }

        $d = $r->validate([
            'model' => 'required|string|max:120',
        ]);

        try {
            $job = $ollama->startPullModel($d['model']);
            Audit::log('llm.model.pull', $d['model']);
            return response()->json($job, 202);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function pullStatus(string $pullId, OllamaService $ollama)
    {
        try {
            return response()->json($ollama->getPullStatus($pullId));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function showModel(Request $r, OllamaService $ollama)
    {
        $d = $r->validate(['model' => 'required|string|max:120']);
        try {
            return response()->json($ollama->showModel($d['model']));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function deleteModel(Request $r, OllamaService $ollama)
    {
        $user = $r->user();
        if (!$user || !$user->isAdmin()) {
            abort(403, 'Hanya Admin atau Super Admin yang dapat menghapus model Ollama.');
        }

        $d = $r->validate(['model' => 'required|string|max:120']);
        try {
            $ollama->deleteModel($d['model']);
            Audit::log('llm.model.delete', $d['model']);
            return response()->json(['deleted' => true, 'model' => $d['model']]);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function conversations(Request $r)
    {
        $rows = DB::table('llm_conversations as c')
            ->leftJoin('projects as p', 'p.id', '=', 'c.project_id')
            ->where('c.user_id', $r->user()->id)
            ->select(
                'c.*',
                'p.name as project_name',
                DB::raw('(SELECT count(*) FROM llm_messages m WHERE m.conversation_id = c.id) as messages_count')
            )
            ->orderByDesc('c.updated_at')
            ->limit(50)
            ->get()
            ->map(function ($row) {
                $row->settings = $row->settings ? json_decode($row->settings, true) : [];
                return $row;
            });

        return response()->json($rows);
    }

    public function createConversation(Request $r, OllamaService $ollama)
    {
        $user = $r->user();
        $d = $r->validate([
            'title' => 'nullable|string|max:200',
            'model' => 'nullable|string|max:120',
            'project_id' => 'nullable|integer|exists:projects,id',
            'system_prompt' => 'nullable|string|max:4000',
            'settings' => 'nullable|array',
        ]);

        if (!empty($d['project_id']) && !$user->isSuperAdmin()) {
            $owns = DB::table('projects')
                ->where('id', $d['project_id'])
                ->where('created_by', $user->id)
                ->exists();
            if (!$owns) {
                abort(403, 'Akses ditolak ke proyek ini.');
            }
        }

        $now = now();
        $id = DB::table('llm_conversations')->insertGetId([
            'user_id' => $user->id,
            'project_id' => $d['project_id'] ?? null,
            'title' => trim((string)($d['title'] ?? '')) ?: 'Percakapan Baru',
            'model' => trim((string)($d['model'] ?? '')) ?: $ollama->getDefaultModel(),
            'system_prompt' => $d['system_prompt'] ?? null,
            'settings' => json_encode($d['settings'] ?? ['temperature' => 0.4, 'num_ctx' => 4096, 'include_schema' => true]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $conv = DB::table('llm_conversations')->where('id', $id)->first();
        $conv->settings = $conv->settings ? json_decode($conv->settings, true) : [];
        return response()->json(['conversation' => $conv, 'messages' => []], 201);
    }

    public function showConversation(Request $r, int $id)
    {
        $conv = DB::table('llm_conversations')
            ->where('id', $id)
            ->where('user_id', $r->user()->id)
            ->first();

        if (!$conv) {
            abort(404, 'Percakapan tidak ditemukan.');
        }

        $conv->settings = $conv->settings ? json_decode($conv->settings, true) : [];
        $messages = DB::table('llm_messages')
            ->where('conversation_id', $id)
            ->orderBy('id')
            ->get()
            ->map(function ($m) {
                $m->meta = $m->meta ? json_decode($m->meta, true) : null;
                return $m;
            });

        return response()->json(['conversation' => $conv, 'messages' => $messages]);
    }

    public function updateConversation(Request $r, int $id)
    {
        $user = $r->user();
        $conv = DB::table('llm_conversations')
            ->where('id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (!$conv) {
            abort(404, 'Percakapan tidak ditemukan.');
        }

        $d = $r->validate([
            'title' => 'nullable|string|max:200',
            'model' => 'nullable|string|max:120',
            'project_id' => 'nullable|integer|exists:projects,id',
            'clear_project' => 'nullable|boolean',
            'system_prompt' => 'nullable|string|max:4000',
            'settings' => 'nullable|array',
        ]);

        if (!empty($d['project_id']) && !$user->isSuperAdmin()) {
            $owns = DB::table('projects')
                ->where('id', $d['project_id'])
                ->where('created_by', $user->id)
                ->exists();
            if (!$owns) {
                abort(403, 'Akses ditolak ke proyek ini.');
            }
        }

        $update = ['updated_at' => now()];
        if (array_key_exists('title', $d) && $d['title'] !== null) {
            $update['title'] = trim($d['title']) ?: $conv->title;
        }
        if (array_key_exists('model', $d) && $d['model'] !== null) {
            $update['model'] = trim($d['model']);
        }
        if (!empty($d['clear_project'])) {
            $update['project_id'] = null;
        } elseif (array_key_exists('project_id', $d)) {
            $update['project_id'] = $d['project_id'];
        }
        if (array_key_exists('system_prompt', $d)) {
            $update['system_prompt'] = $d['system_prompt'];
        }
        if (array_key_exists('settings', $d) && is_array($d['settings'])) {
            $prev = $conv->settings ? json_decode($conv->settings, true) : [];
            $update['settings'] = json_encode(array_merge($prev, $d['settings']));
        }

        DB::table('llm_conversations')->where('id', $id)->update($update);
        $updated = DB::table('llm_conversations')->where('id', $id)->first();
        $updated->settings = $updated->settings ? json_decode($updated->settings, true) : [];

        return response()->json($updated);
    }

    public function deleteConversation(Request $r, int $id)
    {
        $deleted = DB::table('llm_conversations')
            ->where('id', $id)
            ->where('user_id', $r->user()->id)
            ->delete();

        if (!$deleted) {
            abort(404, 'Percakapan tidak ditemukan.');
        }
        return response()->noContent();
    }

    public function projectSchema(Request $r, int $id, OllamaService $ollama)
    {
        try {
            return response()->json($ollama->getProjectSchemaContext($id, $r->user()));
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Gagal membaca skema DB: ' . $e->getMessage()], 422);
        }
    }

    public function executeSql(Request $r, OllamaService $ollama)
    {
        $d = $r->validate([
            'project_id' => 'required|integer|exists:projects,id',
            'sql' => 'required|string|max:8000',
        ]);

        try {
            $res = $ollama->executeReadOnlySql((int)$d['project_id'], $d['sql'], $r->user());
            return response()->json($res);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'SQL Error: ' . $e->getMessage()], 422);
        }
    }

    public function chat(Request $r, OllamaService $ollama)
    {
        $user = $r->user();
        $d = $r->validate([
            'conversation_id' => 'nullable|integer|exists:llm_conversations,id',
            'message' => 'required|string|max:12000',
            'model' => 'nullable|string|max:120',
            'project_id' => 'nullable|integer|exists:projects,id',
            'system_prompt' => 'nullable|string|max:4000',
            'temperature' => 'nullable|numeric|min:0|max:2',
            'num_ctx' => 'nullable|integer|min:512|max:32768',
            'include_schema' => 'nullable|boolean',
        ]);

        $convId = $d['conversation_id'] ?? null;
        $conv = null;

        if ($convId) {
            $conv = DB::table('llm_conversations')
                ->where('id', $convId)
                ->where('user_id', $user->id)
                ->first();
            if (!$conv) {
                abort(404, 'Percakapan tidak ditemukan.');
            }
        }

        $projectId = $d['project_id'] ?? ($conv->project_id ?? null);
        if ($projectId && !$user->isSuperAdmin()) {
            $owns = DB::table('projects')->where('id', $projectId)->where('created_by', $user->id)->exists();
            if (!$owns) {
                abort(403, 'Akses ditolak ke proyek ini.');
            }
        }

        $model = trim((string)($d['model'] ?? ($conv->model ?? ''))) ?: $ollama->getDefaultModel();
        $now = now();

        // Create conversation automatically if none given
        if (!$conv) {
            $autoTitle = mb_substr(preg_replace('/\s+/', ' ', trim($d['message'])), 0, 60);
            if (mb_strlen(trim($d['message'])) > 60) {
                $autoTitle .= '...';
            }
            $convId = DB::table('llm_conversations')->insertGetId([
                'user_id' => $user->id,
                'project_id' => $projectId,
                'title' => $autoTitle ?: 'Percakapan Baru',
                'model' => $model,
                'system_prompt' => $d['system_prompt'] ?? null,
                'settings' => json_encode([
                    'temperature' => $d['temperature'] ?? 0.4,
                    'num_ctx' => $d['num_ctx'] ?? 4096,
                    'include_schema' => $d['include_schema'] ?? true,
                ]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $conv = DB::table('llm_conversations')->where('id', $convId)->first();
        } else {
            // Update auto title if still default
            $update = ['model' => $model, 'updated_at' => $now];
            if ($conv->title === 'Percakapan Baru') {
                $autoTitle = mb_substr(preg_replace('/\s+/', ' ', trim($d['message'])), 0, 60);
                if (mb_strlen(trim($d['message'])) > 60) {
                    $autoTitle .= '...';
                }
                if ($autoTitle !== '') {
                    $update['title'] = $autoTitle;
                }
            }
            DB::table('llm_conversations')->where('id', $convId)->update($update);
        }

        // Save user message first
        $userMsgId = DB::table('llm_messages')->insertGetId([
            'conversation_id' => $convId,
            'role' => 'user',
            'content' => $d['message'],
            'model' => $model,
            'meta' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Load recent conversation history (last 20 turns)
        $history = DB::table('llm_messages')
            ->where('conversation_id', $convId)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->reverse()
            ->values();

        $convSettings = $conv->settings ? json_decode($conv->settings, true) : [];
        $includeSchema = $d['include_schema'] ?? ($convSettings['include_schema'] ?? true);
        $temperature = $d['temperature'] ?? ($convSettings['temperature'] ?? 0.4);
        $numCtx = $d['num_ctx'] ?? ($convSettings['num_ctx'] ?? 4096);

        // Build system prompt with optional PostgreSQL project schema context
        $systemParts = [];
        $customSystem = trim((string)($d['system_prompt'] ?? $conv->system_prompt ?? ''));
        if ($customSystem !== '') {
            $systemParts[] = $customSystem;
        } else {
            $systemParts[] = "Kamu adalah Asisten AI Lokal (Ollama) di dalam dashboard Postgres Manager. Jawab dengan ringkas, akurat, dan berbahasa Indonesia (kecuali user meminta bahasa lain). Jika menulis query SQL PostgreSQL, bungkus dengan blok kode ```sql ... ``` dan gunakan nama tabel/kolom yang sesuai dengan skema yang tersedia.";
        }

        if ($projectId && $includeSchema) {
            try {
                $schemaCtx = $ollama->getProjectSchemaContext((int)$projectId, $user);
                $systemParts[] = "KONTEKS DATABASE PROYEK AKTIF:\n" . $schemaCtx['schema_text'];
            } catch (\Throwable $e) {
                $systemParts[] = "(Catatan: gagal memuat skema proyek: " . $e->getMessage() . ")";
            }
        }

        $ollamaMessages = [
            ['role' => 'system', 'content' => implode("\n\n", $systemParts)],
        ];
        foreach ($history as $m) {
            if (in_array($m->role, ['user', 'assistant'], true)) {
                $ollamaMessages[] = ['role' => $m->role, 'content' => $m->content];
            }
        }

        return new StreamedResponse(function () use ($ollama, $ollamaMessages, $model, $temperature, $numCtx, $convId, $userMsgId) {
            @set_time_limit(0);
            if (function_exists('apache_setenv')) {
                @apache_setenv('no-gzip', '1');
            }
            @ini_set('zlib.output_compression', '0');
            @ini_set('implicit_flush', '1');

            $emit = function (array $payload) {
                echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
            };

            $emit([
                'type' => 'start',
                'conversation_id' => $convId,
                'user_message_id' => $userMsgId,
                'model' => $model,
            ]);

            try {
                $result = $ollama->streamChat(
                    $ollamaMessages,
                    $model,
                    ['temperature' => $temperature, 'num_ctx' => $numCtx],
                    function ($ev) use ($emit) {
                        $emit($ev);
                    }
                );

                $nowDone = now();
                $assistantMsgId = DB::table('llm_messages')->insertGetId([
                    'conversation_id' => $convId,
                    'role' => 'assistant',
                    'content' => $result['content'],
                    'model' => $model,
                    'meta' => json_encode($result['meta']),
                    'created_at' => $nowDone,
                    'updated_at' => $nowDone,
                ]);
                DB::table('llm_conversations')->where('id', $convId)->update(['updated_at' => $nowDone]);

                $emit([
                    'type' => 'done',
                    'conversation_id' => $convId,
                    'assistant_message_id' => $assistantMsgId,
                    'meta' => $result['meta'],
                ]);
            } catch (\Throwable $e) {
                $emit([
                    'type' => 'error',
                    'error' => $e->getMessage(),
                ]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
