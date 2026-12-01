<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\{Audit, DeploymentService, OllamaService, ProvisioningService};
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

    public function workspaces(Request $r)
    {
        $rows = DB::table('llm_workspaces as w')
            ->leftJoin('projects as p', 'p.id', '=', 'w.project_id')
            ->leftJoin('project_databases as d', 'd.project_id', '=', 'p.id')
            ->where('w.user_id', $r->user()->id)
            ->select(
                'w.*',
                'p.name as project_name',
                'p.slug as project_slug',
                'p.repository as project_repository',
                'd.db_name as project_db_name',
                DB::raw('(SELECT count(*) FROM llm_conversations c WHERE c.workspace_id = w.id) as conversations_count')
            )
            ->orderByDesc('w.updated_at')
            ->get();

        return response()->json($rows);
    }

    public function createWorkspace(Request $r, OllamaService $ollama)
    {
        $user = $r->user();
        $d = $r->validate([
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:1000',
            'context_mode' => 'nullable|string|in:global,linked,none',
            'project_id' => 'nullable|integer|exists:projects,id',
            'repository' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'model' => 'nullable|string|max:120',
            'system_prompt' => 'nullable|string|max:4000',
        ]);

        if (!empty($d['project_id']) && !$user->isSuperAdmin()) {
            $owns = DB::table('projects')->where('id', $d['project_id'])->where('created_by', $user->id)->exists();
            if (!$owns) {
                abort(403, 'Akses ditolak ke proyek database ini.');
            }
        }

        $mode = $d['context_mode'] ?? ((!empty($d['project_id']) || !empty($d['repository'])) ? 'linked' : 'global');
        $now = now();

        $id = DB::table('llm_workspaces')->insertGetId([
            'user_id' => $user->id,
            'name' => trim($d['name']),
            'description' => $d['description'] ?? null,
            'context_mode' => $mode,
            'project_id' => $d['project_id'] ?? null,
            'repository' => !empty($d['repository']) ? trim($d['repository']) : null,
            'model' => !empty($d['model']) ? trim($d['model']) : $ollama->getDefaultModel(),
            'system_prompt' => $d['system_prompt'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $ws = DB::table('llm_workspaces as w')
            ->leftJoin('projects as p', 'p.id', '=', 'w.project_id')
            ->leftJoin('project_databases as d', 'd.project_id', '=', 'p.id')
            ->where('w.id', $id)
            ->select('w.*', 'p.name as project_name', 'p.slug as project_slug', 'p.repository as project_repository', 'd.db_name as project_db_name')
            ->first();
        $ws->conversations_count = 0;

        Audit::log('llm.workspace.create', $ws->name);
        return response()->json($ws, 201);
    }

    public function updateWorkspace(Request $r, int $id)
    {
        $user = $r->user();
        $ws = DB::table('llm_workspaces')->where('id', $id)->where('user_id', $user->id)->first();
        if (!$ws) {
            abort(404, 'Project workspace tidak ditemukan.');
        }

        $d = $r->validate([
            'name' => 'sometimes|required|string|max:120',
            'description' => 'nullable|string|max:1000',
            'context_mode' => 'nullable|string|in:global,linked,none',
            'project_id' => 'nullable|integer|exists:projects,id',
            'clear_project' => 'nullable|boolean',
            'repository' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'clear_repository' => 'nullable|boolean',
            'model' => 'nullable|string|max:120',
            'system_prompt' => 'nullable|string|max:4000',
        ]);

        if (!empty($d['project_id']) && !$user->isSuperAdmin()) {
            $owns = DB::table('projects')->where('id', $d['project_id'])->where('created_by', $user->id)->exists();
            if (!$owns) {
                abort(403, 'Akses ditolak ke proyek database ini.');
            }
        }

        $update = ['updated_at' => now()];
        foreach (['name', 'description', 'context_mode', 'model', 'system_prompt'] as $k) {
            if (array_key_exists($k, $d)) {
                $update[$k] = is_string($d[$k]) ? trim($d[$k]) : $d[$k];
            }
        }
        if (!empty($d['clear_project'])) {
            $update['project_id'] = null;
        } elseif (array_key_exists('project_id', $d)) {
            $update['project_id'] = $d['project_id'];
        }
        if (!empty($d['clear_repository'])) {
            $update['repository'] = null;
        } elseif (array_key_exists('repository', $d)) {
            $update['repository'] = $d['repository'] ? trim($d['repository']) : null;
        }

        DB::table('llm_workspaces')->where('id', $id)->update($update);
        $updated = DB::table('llm_workspaces as w')
            ->leftJoin('projects as p', 'p.id', '=', 'w.project_id')
            ->leftJoin('project_databases as d', 'd.project_id', '=', 'p.id')
            ->where('w.id', $id)
            ->select('w.*', 'p.name as project_name', 'p.slug as project_slug', 'p.repository as project_repository', 'd.db_name as project_db_name')
            ->first();

        return response()->json($updated);
    }

    public function deleteWorkspace(Request $r, int $id, ProvisioningService $prov)
    {
        $user = $r->user();
        $ws = DB::table('llm_workspaces')->where('id', $id)->where('user_id', $user->id)->first();
        if (!$ws) {
            abort(404, 'Project workspace tidak ditemukan.');
        }

        $deleteDbProject = $r->boolean('delete_db_project', false);
        $deletedProjectMsg = null;

        if ($deleteDbProject && $ws->project_id) {
            $project = DB::table('projects')->where('id', $ws->project_id)->first();
            if ($project) {
                if (!$user->isSuperAdmin() && ($project->created_by != $user->id || $user->role === 'user')) {
                    abort(403, 'Anda tidak memiliki izin menghapus Project Database PostgreSQL ini.');
                }
                $dbRow = DB::table('project_databases')->where('project_id', $project->id)->first();
                try {
                    app(DeploymentService::class)->stop($project->id);
                } catch (\Throwable) {
                }
                $prov->delete($project, $dbRow, true);
                Audit::log('project.delete', $project->slug, 'ok', ['via' => 'llm_workspace']);
                $deletedProjectMsg = "Project database '{$project->name}' juga dihapus.";
            }
        }

        // Delete conversations belonging to this workspace as well (ChatGPT-like Delete Project)
        DB::table('llm_conversations')->where('workspace_id', $id)->where('user_id', $user->id)->delete();
        DB::table('llm_workspaces')->where('id', $id)->delete();

        Audit::log('llm.workspace.delete', $ws->name);
        return response()->json([
            'deleted' => true,
            'message' => "Project '{$ws->name}' berhasil dihapus." . ($deletedProjectMsg ? ' ' . $deletedProjectMsg : ''),
        ]);
    }

    public function globalContext(Request $r, OllamaService $ollama)
    {
        return response()->json($ollama->getGlobalSystemContext($r->user()));
    }

    public function repositoryContext(Request $r, string $repo, OllamaService $ollama)
    {
        try {
            return response()->json($ollama->getRepositoryContext($repo, $r->user()));
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Gagal membaca konteks repository: ' . $e->getMessage()], 422);
        }
    }

    public function conversations(Request $r)
    {
        $rows = DB::table('llm_conversations as c')
            ->leftJoin('projects as p', 'p.id', '=', 'c.project_id')
            ->leftJoin('llm_workspaces as w', 'w.id', '=', 'c.workspace_id')
            ->where('c.user_id', $r->user()->id)
            ->select(
                'c.*',
                'p.name as project_name',
                'w.name as workspace_name',
                DB::raw('(SELECT count(*) FROM llm_messages m WHERE m.conversation_id = c.id) as messages_count')
            )
            ->orderByDesc('c.updated_at')
            ->limit(80)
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
            'workspace_id' => 'nullable|integer|exists:llm_workspaces,id',
            'project_id' => 'nullable|integer|exists:projects,id',
            'repository' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'context_mode' => 'nullable|string|in:global,linked,auto,none',
            'system_prompt' => 'nullable|string|max:4000',
            'settings' => 'nullable|array',
        ]);

        $ws = null;
        if (!empty($d['workspace_id'])) {
            $ws = DB::table('llm_workspaces')->where('id', $d['workspace_id'])->where('user_id', $user->id)->first();
            if (!$ws) {
                abort(404, 'Project workspace tidak ditemukan.');
            }
        }

        $projectId = $d['project_id'] ?? ($ws->project_id ?? null);
        $repository = $d['repository'] ?? ($ws->repository ?? null);
        $contextMode = $d['context_mode'] ?? ($ws->context_mode ?? 'global');

        if ($projectId && !$user->isSuperAdmin()) {
            $owns = DB::table('projects')
                ->where('id', $projectId)
                ->where('created_by', $user->id)
                ->exists();
            if (!$owns) {
                abort(403, 'Akses ditolak ke proyek ini.');
            }
        }

        $now = now();
        $id = DB::table('llm_conversations')->insertGetId([
            'user_id' => $user->id,
            'workspace_id' => $ws->id ?? null,
            'project_id' => $projectId,
            'repository' => $repository,
            'context_mode' => $contextMode,
            'title' => trim((string)($d['title'] ?? '')) ?: 'Percakapan Baru',
            'model' => trim((string)($d['model'] ?? '')) ?: ($ws->model ?? $ollama->getDefaultModel()),
            'system_prompt' => $d['system_prompt'] ?? ($ws->system_prompt ?? null),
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
            'workspace_id' => 'nullable|integer|exists:llm_workspaces,id',
            'clear_workspace' => 'nullable|boolean',
            'project_id' => 'nullable|integer|exists:projects,id',
            'clear_project' => 'nullable|boolean',
            'repository' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'clear_repository' => 'nullable|boolean',
            'context_mode' => 'nullable|string|in:global,linked,auto,none',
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
        if (!empty($d['clear_workspace'])) {
            $update['workspace_id'] = null;
        } elseif (array_key_exists('workspace_id', $d)) {
            $update['workspace_id'] = $d['workspace_id'];
        }
        if (!empty($d['clear_project'])) {
            $update['project_id'] = null;
        } elseif (array_key_exists('project_id', $d)) {
            $update['project_id'] = $d['project_id'];
        }
        if (!empty($d['clear_repository'])) {
            $update['repository'] = null;
        } elseif (array_key_exists('repository', $d)) {
            $update['repository'] = $d['repository'] ? trim($d['repository']) : null;
        }
        if (array_key_exists('context_mode', $d) && $d['context_mode'] !== null) {
            $update['context_mode'] = $d['context_mode'];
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
            'workspace_id' => 'nullable|integer|exists:llm_workspaces,id',
            'message' => 'required|string|max:12000',
            'model' => 'nullable|string|max:120',
            'project_id' => 'nullable|integer|exists:projects,id',
            'repository' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'context_mode' => 'nullable|string|in:global,linked,auto,none',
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

        $workspaceId = $d['workspace_id'] ?? ($conv->workspace_id ?? null);
        $ws = null;
        if ($workspaceId) {
            $ws = DB::table('llm_workspaces')->where('id', $workspaceId)->where('user_id', $user->id)->first();
        }

        $contextMode = $d['context_mode'] ?? ($conv->context_mode ?? ($ws->context_mode ?? 'global'));
        $projectId = array_key_exists('project_id', $d) ? $d['project_id'] : ($conv->project_id ?? ($ws->project_id ?? null));
        $repository = array_key_exists('repository', $d) ? ($d['repository'] ? trim($d['repository']) : null) : ($conv->repository ?? ($ws->repository ?? null));

        if ($projectId && !$user->isSuperAdmin()) {
            $owns = DB::table('projects')->where('id', $projectId)->where('created_by', $user->id)->exists();
            if (!$owns) {
                abort(403, 'Akses ditolak ke proyek ini.');
            }
        }

        $model = trim((string)($d['model'] ?? ($conv->model ?? ($ws->model ?? '')))) ?: $ollama->getDefaultModel();
        $now = now();

        // Create conversation automatically if none given
        if (!$conv) {
            $autoTitle = mb_substr(preg_replace('/\s+/', ' ', trim($d['message'])), 0, 60);
            if (mb_strlen(trim($d['message'])) > 60) {
                $autoTitle .= '...';
            }
            $convId = DB::table('llm_conversations')->insertGetId([
                'user_id' => $user->id,
                'workspace_id' => $ws->id ?? null,
                'project_id' => $projectId,
                'repository' => $repository,
                'context_mode' => $contextMode,
                'title' => $autoTitle ?: 'Percakapan Baru',
                'model' => $model,
                'system_prompt' => $d['system_prompt'] ?? ($ws->system_prompt ?? null),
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
            // Update auto title & sync linked context
            $update = [
                'model' => $model,
                'project_id' => $projectId,
                'repository' => $repository,
                'context_mode' => $contextMode,
                'updated_at' => $now,
            ];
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

        if ($includeSchema && $contextMode !== 'none') {
            try {
                $ctxText = $ollama->buildCombinedContext(
                    $projectId ? (int)$projectId : null,
                    $repository,
                    $contextMode,
                    $user
                );
                if ($ctxText !== '') {
                    $systemParts[] = $ctxText;
                }
            } catch (\Throwable $e) {
                $systemParts[] = "(Catatan: gagal memuat konteks database/repo: " . $e->getMessage() . ")";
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
