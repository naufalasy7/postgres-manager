<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\{Crypt, DB};
use PDO;

class OllamaService
{
    private const DEFAULT_URL = 'http://127.0.0.1:11434';
    private const DEFAULT_MODEL = 'qwen2.5:1.5b';

    public function getBaseUrl(): string
    {
        $val = DB::table('system_settings')->where('key', 'ollama_base_url')->value('value');
        $url = trim((string)($val ?: env('OLLAMA_HOST', self::DEFAULT_URL)));
        if ($url === '') {
            $url = self::DEFAULT_URL;
        }
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }
        return rtrim($url, '/');
    }

    public function setBaseUrl(string $url): string
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }
        $parsed = parse_url($url);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host']) || !in_array(strtolower($parsed['scheme']), ['http', 'https'], true)) {
            throw new \InvalidArgumentException('URL Ollama tidak valid. Gunakan format http://host:11434 atau https://domain.');
        }
        $clean = rtrim($url, '/');
        $now = now();
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'ollama_base_url'],
            ['value' => $clean, 'updated_at' => $now, 'created_at' => $now]
        );
        return $clean;
    }

    public function getDefaultModel(): string
    {
        $val = DB::table('system_settings')->where('key', 'ollama_default_model')->value('value');
        return trim((string)($val ?: env('OLLAMA_DEFAULT_MODEL', self::DEFAULT_MODEL))) ?: self::DEFAULT_MODEL;
    }

    public function setDefaultModel(string $model): string
    {
        $model = trim($model);
        if (!preg_match('/^[a-zA-Z0-9._:\/-]+$/', $model)) {
            throw new \InvalidArgumentException('Nama model tidak valid.');
        }
        $now = now();
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'ollama_default_model'],
            ['value' => $model, 'updated_at' => $now, 'created_at' => $now]
        );
        return $model;
    }

    public function isLocalUrl(?string $url = null): bool
    {
        $u = parse_url($url ?? $this->getBaseUrl());
        $host = strtolower($u['host'] ?? '');
        return in_array($host, ['127.0.0.1', 'localhost', '::1', '0.0.0.0'], true);
    }

    /**
     * Scan local Ollama manifests directory as a fallback when daemon is stopped.
     */
    public function scanLocalInstalledModels(): array
    {
        $found = [];
        $candidateDirs = array_filter([
            env('OLLAMA_MODELS') ? rtrim((string)env('OLLAMA_MODELS'), '/') . '/manifests/registry.ollama.ai/library' : null,
            '/usr/share/ollama/.ollama/models/manifests/registry.ollama.ai/library',
            (getenv('HOME') ?: '/root') . '/.ollama/models/manifests/registry.ollama.ai/library',
        ]);

        foreach ($candidateDirs as $dir) {
            if (!is_dir($dir) || !is_readable($dir)) {
                continue;
            }
            $models = @scandir($dir) ?: [];
            foreach ($models as $m) {
                if ($m === '.' || $m === '..') {
                    continue;
                }
                $mPath = $dir . '/' . $m;
                if (!is_dir($mPath)) {
                    continue;
                }
                $tags = @scandir($mPath) ?: [];
                foreach ($tags as $t) {
                    if ($t === '.' || $t === '..') {
                        continue;
                    }
                    $tFile = $mPath . '/' . $t;
                    if (!is_file($tFile)) {
                        continue;
                    }
                    $name = "{$m}:{$t}";
                    $size = 0;
                    $manifest = @json_decode((string)@file_get_contents($tFile), true);
                    if (is_array($manifest)) {
                        if (!empty($manifest['config']['size'])) {
                            $size += (int)$manifest['config']['size'];
                        }
                        foreach (($manifest['layers'] ?? []) as $layer) {
                            $size += (int)($layer['size'] ?? 0);
                        }
                    }
                    $found[$name] = [
                        'name' => $name,
                        'model' => $name,
                        'size' => $size,
                        'modified_at' => date('c', @filemtime($tFile) ?: time()),
                        'details' => [
                            'family' => $m,
                            'parameter_size' => strtoupper($t),
                        ],
                        'source' => 'local_manifest',
                    ];
                }
            }
        }
        return array_values($found);
    }

    public function getStatus(): array
    {
        $baseUrl = $this->getBaseUrl();
        $defaultModel = $this->getDefaultModel();
        $binaryPath = trim((string)@shell_exec('command -v ollama 2>/dev/null')) ?: null;

        $online = false;
        $version = null;
        $models = [];
        $runningModels = [];
        $error = null;

        try {
            $verRes = $this->httpJson('GET', "{$baseUrl}/api/version", null, 3);
            if ($verRes['ok']) {
                $online = true;
                $version = $verRes['data']['version'] ?? null;
            } else {
                $error = $verRes['error'] ?? 'Ollama server tidak merespon.';
            }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        if ($online) {
            $tagsRes = $this->httpJson('GET', "{$baseUrl}/api/tags", null, 5);
            if ($tagsRes['ok'] && isset($tagsRes['data']['models']) && is_array($tagsRes['data']['models'])) {
                $models = $tagsRes['data']['models'];
            }
            $psRes = $this->httpJson('GET', "{$baseUrl}/api/ps", null, 3);
            if ($psRes['ok'] && isset($psRes['data']['models']) && is_array($psRes['data']['models'])) {
                $runningModels = $psRes['data']['models'];
            }
        }

        $localDiskModels = $this->isLocalUrl($baseUrl) ? $this->scanLocalInstalledModels() : [];
        if (empty($models) && !empty($localDiskModels)) {
            $models = $localDiskModels;
        }

        // Choose effective default model if configured one isn't in list
        $modelNames = array_map(fn($m) => $m['name'] ?? $m['model'] ?? '', $models);
        if (!empty($modelNames) && !in_array($defaultModel, $modelNames, true)) {
            $qwen = array_values(array_filter($modelNames, fn($n) => stripos($n, 'qwen2.5:1.5b') !== false));
            $defaultModel = $qwen[0] ?? $modelNames[0];
        }

        return [
            'online' => $online,
            'version' => $version,
            'base_url' => $baseUrl,
            'is_local' => $this->isLocalUrl($baseUrl),
            'binary_installed' => $binaryPath !== null,
            'binary_path' => $binaryPath,
            'default_model' => $defaultModel,
            'models' => $models,
            'running_models' => $runningModels,
            'local_disk_models' => $localDiskModels,
            'error' => $online ? null : $error,
        ];
    }

    public function startLocalDaemon(): array
    {
        $baseUrl = $this->getBaseUrl();
        if (!$this->isLocalUrl($baseUrl)) {
            throw new \RuntimeException('Start daemon hanya berlaku untuk Ollama lokal (127.0.0.1 / localhost).');
        }

        $status = $this->getStatus();
        if ($status['online']) {
            return ['started' => true, 'message' => 'Ollama sudah aktif.', 'status' => $status];
        }

        $bin = trim((string)@shell_exec('command -v ollama 2>/dev/null'));
        if ($bin === '') {
            throw new \RuntimeException('Binary ollama tidak ditemukan di server.');
        }

        // Try systemd service first if available
        @shell_exec('sudo -n systemctl start ollama >/dev/null 2>&1 || true');
        usleep(1200000);
        $check = $this->httpJson('GET', "{$baseUrl}/api/version", null, 2);
        if ($check['ok']) {
            return ['started' => true, 'message' => 'Layanan systemd Ollama berhasil dijalankan.', 'status' => $this->getStatus()];
        }

        // Fallback: spawn ollama serve directly with shared models dir if present
        $logFile = storage_path('logs/ollama-serve.log');
        $modelsEnv = '';
        if (is_dir('/usr/share/ollama/.ollama/models')) {
            $modelsEnv = 'OLLAMA_MODELS=/usr/share/ollama/.ollama/models ';
        }
        $parsed = parse_url($baseUrl);
        $port = $parsed['port'] ?? 11434;
        $hostEnv = "OLLAMA_HOST=127.0.0.1:{$port} ";
        $cmd = sprintf(
            'nohup env %s%s%s serve >> %s 2>&1 </dev/null &',
            $hostEnv,
            $modelsEnv,
            escapeshellarg($bin),
            escapeshellarg($logFile)
        );
        @shell_exec($cmd);

        for ($i = 0; $i < 10; $i++) {
            usleep(500000);
            $check = $this->httpJson('GET', "{$baseUrl}/api/version", null, 2);
            if ($check['ok']) {
                return ['started' => true, 'message' => 'Ollama daemon berhasil dijalankan.', 'status' => $this->getStatus()];
            }
        }

        throw new \RuntimeException('Gagal menjalankan Ollama daemon secara otomatis. Periksa log di storage/logs/ollama-serve.log atau jalankan `sudo systemctl start ollama` / `ollama serve`.');
    }

    public function showModel(string $model): array
    {
        $baseUrl = $this->getBaseUrl();
        $res = $this->httpJson('POST', "{$baseUrl}/api/show", ['model' => $model], 10);
        if (!$res['ok']) {
            throw new \RuntimeException($res['error'] ?? 'Gagal mengambil detail model.');
        }
        return $res['data'];
    }

    public function deleteModel(string $model): void
    {
        if (!preg_match('/^[a-zA-Z0-9._:\/-]+$/', $model)) {
            throw new \InvalidArgumentException('Nama model tidak valid.');
        }
        $baseUrl = $this->getBaseUrl();
        $res = $this->httpJson('DELETE', "{$baseUrl}/api/delete", ['model' => $model], 15);
        if (!$res['ok']) {
            throw new \RuntimeException($res['error'] ?? 'Gagal menghapus model.');
        }
    }

    public function startPullModel(string $model): array
    {
        $model = trim($model);
        if (!preg_match('/^[a-zA-Z0-9._:\/-]+$/', $model)) {
            throw new \InvalidArgumentException('Nama model tidak valid. Contoh: qwen2.5:1.5b, llama3.2:1b, phi3:mini');
        }

        $pullId = 'pull_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));
        $dir = storage_path('app/ollama_pulls');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $statusFile = "{$dir}/{$pullId}.json";
        $baseUrl = $this->getBaseUrl();

        file_put_contents($statusFile, json_encode([
            'id' => $pullId,
            'model' => $model,
            'status' => 'starting',
            'percent' => 0,
            'message' => "Memulai unduhan model {$model}...",
            'completed' => false,
            'error' => null,
            'updated_at' => now()->toIso8601String(),
        ]));

        // Run background PHP one-liner that streams /api/pull and updates $statusFile
        $phpBin = PHP_BINARY ?: 'php';
        $script = <<<'PHP'
$base = $argv[1];
$model = $argv[2];
$file = $argv[3];
$id = $argv[4];
$state = ['id'=>$id,'model'=>$model,'status'=>'pulling','percent'=>0,'message'=>'Menghubungi Ollama...','completed'=>false,'error'=>null,'updated_at'=>date('c')];
$write = function() use (&$state, $file) {
    $state['updated_at'] = date('c');
    @file_put_contents($file, json_encode($state));
};
$ch = curl_init($base . '/api/pull');
$buf = '';
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode(['model' => $model, 'stream' => true]),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_RETURNTRANSFER => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 3600,
    CURLOPT_WRITEFUNCTION => function($ch, $chunk) use (&$buf, &$state, $write) {
        $buf .= $chunk;
        while (($pos = strpos($buf, "\n")) !== false) {
            $line = trim(substr($buf, 0, $pos));
            $buf = substr($buf, $pos + 1);
            if ($line === '') continue;
            $ev = json_decode($line, true);
            if (!is_array($ev)) continue;
            if (!empty($ev['error'])) {
                $state['status'] = 'error';
                $state['error'] = $ev['error'];
                $state['message'] = $ev['error'];
                $state['completed'] = true;
                $write();
                continue;
            }
            if (!empty($ev['status'])) {
                $state['message'] = $ev['status'];
                $state['status'] = $ev['status'] === 'success' ? 'completed' : 'pulling';
            }
            if (!empty($ev['total']) && isset($ev['completed'])) {
                $state['percent'] = min(100, (int)round(($ev['completed'] / $ev['total']) * 100));
            } elseif (($ev['status'] ?? '') === 'success') {
                $state['percent'] = 100;
                $state['completed'] = true;
            }
            $write();
        }
        return strlen($chunk);
    }
]);
$ok = curl_exec($ch);
$err = curl_error($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
if (!$ok || $code >= 400) {
    $state['status'] = 'error';
    $state['error'] = $err ?: ("HTTP " . $code);
    $state['message'] = $state['error'];
    $state['completed'] = true;
    $write();
} elseif (!$state['completed'] && $state['status'] !== 'error') {
    $state['status'] = 'completed';
    $state['percent'] = 100;
    $state['message'] = 'Model siap digunakan.';
    $state['completed'] = true;
    $write();
}
PHP;

        $runnerFile = "{$dir}/{$pullId}.php";
        file_put_contents($runnerFile, "<?php\n" . $script . "\n");
        $cmd = sprintf(
            'nohup %s %s %s %s %s %s >/dev/null 2>&1 </dev/null &',
            escapeshellarg($phpBin),
            escapeshellarg($runnerFile),
            escapeshellarg($baseUrl),
            escapeshellarg($model),
            escapeshellarg($statusFile),
            escapeshellarg($pullId)
        );
        @shell_exec($cmd);

        return json_decode((string)file_get_contents($statusFile), true);
    }

    public function getPullStatus(string $pullId): array
    {
        if (!preg_match('/^pull_[a-zA-Z0-9_]+$/', $pullId)) {
            throw new \InvalidArgumentException('ID unduhan tidak valid.');
        }
        $file = storage_path("app/ollama_pulls/{$pullId}.json");
        if (!is_file($file)) {
            throw new \RuntimeException('Status unduhan tidak ditemukan.');
        }
        $data = json_decode((string)file_get_contents($file), true) ?: [];
        if (!empty($data['completed'])) {
            @unlink(storage_path("app/ollama_pulls/{$pullId}.php"));
        }
        return $data;
    }

    /**
     * Build concise PostgreSQL schema context for a project so local LLMs (e.g. 1.5B)
     * can write accurate SQL queries without overflowing small context windows.
     */
    public function getProjectSchemaContext(int $projectId, User $user): array
    {
        $project = DB::table('projects')
            ->join('database_connections as c', 'c.project_id', '=', 'projects.id')
            ->join('project_databases as d', 'd.project_id', '=', 'projects.id')
            ->where('projects.id', $projectId)
            ->select('projects.*', 'c.host', 'c.port', 'c.username', 'c.password_encrypted', 'd.db_name', 'd.db_user')
            ->first();

        if (!$project) {
            abort(404, 'Proyek database tidak ditemukan.');
        }
        if (!$user->isSuperAdmin() && $project->created_by != $user->id) {
            abort(403, 'Akses ditolak: Proyek bukan milik Anda.');
        }

        $password = Crypt::decryptString($project->password_encrypted);
        $pdo = new PDO(
            "pgsql:host={$project->host};port={$project->port};dbname={$project->db_name}",
            $project->username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5,
            ]
        );

        $tables = $pdo->query("
            SELECT c.relname AS table_name,
                   GREATEST(0, COALESCE(c.reltuples::bigint, 0)) AS approx_rows
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind = 'r'
            ORDER BY c.relname ASC
        ")->fetchAll();

        $colsStmt = $pdo->prepare("
            SELECT table_name, column_name, data_type, udt_name, is_nullable
            FROM information_schema.columns
            WHERE table_schema = 'public'
            ORDER BY table_name, ordinal_position
        ");
        $colsStmt->execute();
        $colsByTable = [];
        foreach ($colsStmt->fetchAll() as $col) {
            $colsByTable[$col['table_name']][] = $col;
        }

        $lines = [
            "PostgreSQL Database: {$project->db_name} (Project: {$project->name})",
            "Tables (schema public):",
        ];

        $structured = [];
        foreach (array_slice($tables, 0, 30) as $t) {
            $tName = $t['table_name'];
            $cols = $colsByTable[$tName] ?? [];
            $colDesc = array_map(function ($c) {
                $type = $c['data_type'] === 'USER-DEFINED' ? $c['udt_name'] : $c['data_type'];
                $null = $c['is_nullable'] === 'NO' ? ' NOT NULL' : '';
                return "{$c['column_name']} {$type}{$null}";
            }, array_slice($cols, 0, 25));

            $lines[] = "- {$tName} (~{$t['approx_rows']} rows): " . implode(', ', $colDesc);
            $structured[] = [
                'name' => $tName,
                'approx_rows' => (int)$t['approx_rows'],
                'columns' => $cols,
            ];
        }

        if (empty($tables)) {
            $lines[] = "(Belum ada tabel di skema public)";
        }

        return [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'db_name' => $project->db_name,
                'repository' => $project->repository ?? null,
            ],
            'tables' => $structured,
            'schema_text' => implode("\n", $lines),
        ];
    }

    /**
     * Build concise repository context (files, detected SQL/inline schemas, linked project).
     */
    public function getRepositoryContext(string $repo, User $user): array
    {
        $repo = trim($repo);
        if (!preg_match('/^[A-Za-z0-9_.\-]+$/', $repo)) {
            throw new \InvalidArgumentException('Nama repository tidak valid.');
        }

        $root = config('pgmanager.root') ?: base_path('../../');
        $reposBase = rtrim($root, '/') . '/repositories';
        $repoDir = $reposBase . '/' . $repo;
        if (!is_dir($repoDir)) {
            abort(404, "Repository '{$repo}' tidak ditemukan.");
        }

        $ownerFile = $repoDir . '/.pgm_owner';
        $repoOwner = is_file($ownerFile) ? trim((string)@file_get_contents($ownerFile)) : 'nnaufalasyam7@gmail.com';
        $isAdmin = $user->isSuperAdmin() || $user->role === 'admin';
        if (!$isAdmin && $repoOwner !== $user->email) {
            abort(403, 'Akses ditolak: Repository bukan milik Anda.');
        }

        $skip = ['.git', 'node_modules', 'vendor', '.venv', 'venv', '__pycache__', 'dist', 'build'];
        $files = [];
        try {
            $dirIt = new \RecursiveDirectoryIterator($repoDir, \FilesystemIterator::SKIP_DOTS);
            $filterIt = new \RecursiveCallbackFilterIterator($dirIt, function ($cur) use ($skip) {
                return !($cur->isDir() && in_array($cur->getFilename(), $skip, true));
            });
            $it = new \RecursiveIteratorIterator($filterIt);
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $rel = ltrim(substr($f->getPathname(), strlen($repoDir)), '/');
                    if (!str_starts_with($rel, '.pgm_')) {
                        $files[] = $rel;
                    }
                    if (count($files) >= 60) {
                        break;
                    }
                }
            }
            sort($files);
        } catch (\Throwable) {
        }

        $inspector = app(RepoSchemaInspector::class);
        $schemaInfo = $inspector->discover($repo);

        $linkedProject = DB::table('projects as p')
            ->join('project_databases as d', 'd.project_id', '=', 'p.id')
            ->where('p.repository', $repo)
            ->where('p.status', '!=', 'archived')
            ->select('p.id', 'p.name', 'p.slug', 'd.db_name', 'p.created_by')
            ->first();

        $readmeSnippet = '';
        foreach (['README.md', 'readme.md'] as $rf) {
            if (is_file($repoDir . '/' . $rf)) {
                $readmeSnippet = mb_substr(trim((string)@file_get_contents($repoDir . '/' . $rf)), 0, 700);
                break;
            }
        }

        $lines = ["Repository: {$repo}"];
        if ($linkedProject) {
            $lines[] = "Linked DB Project: {$linkedProject->name} (db: {$linkedProject->db_name}, slug: {$linkedProject->slug})";
        } else {
            $lines[] = "Linked DB Project: (belum terhubung ke database proyek)";
        }
        if (!empty($files)) {
            $lines[] = "Files (" . count($files) . (count($files) >= 60 ? '+' : '') . "): " . implode(', ', array_slice($files, 0, 35));
        }
        if ($schemaInfo['has_schema']) {
            $srcList = array_map(fn($s) => "{$s['path']} [" . implode(',', $s['tables']) . "]", $schemaInfo['sources']);
            $lines[] = "Detected Schema Sources: " . implode('; ', $srcList);
            $lines[] = "Detected Tables: " . implode(', ', $schemaInfo['tables']);
        }
        if ($readmeSnippet !== '') {
            $lines[] = "README summary:\n" . $readmeSnippet;
        }

        return [
            'repo' => $repo,
            'files' => $files,
            'tables' => $schemaInfo['tables'] ?? [],
            'has_schema' => (bool)($schemaInfo['has_schema'] ?? false),
            'sources' => array_map(fn($s) => ['path' => $s['path'], 'kind' => $s['kind'], 'tables' => $s['tables']], $schemaInfo['sources'] ?? []),
            'linked_project' => $linkedProject,
            'repo_text' => implode("\n", $lines),
        ];
    }

    /**
     * Build global overview context of all accessible PostgreSQL project databases & repositories.
     */
    public function getGlobalSystemContext(User $user): array
    {
        $isSuper = $user->isSuperAdmin();
        $isAdmin = $isSuper || $user->role === 'admin';

        $projQ = DB::table('projects as p')
            ->join('project_databases as d', 'd.project_id', '=', 'p.id')
            ->join('database_connections as c', 'c.project_id', '=', 'p.id')
            ->select('p.id', 'p.name', 'p.slug', 'p.repository', 'p.status', 'p.deploy_status', 'p.deploy_port', 'p.created_by', 'd.db_name', 'd.db_user', 'c.host', 'c.port', 'c.username', 'c.password_encrypted')
            ->orderBy('p.name');

        if (!$isSuper) {
            $projQ->where('p.created_by', $user->id);
        }
        $projects = $projQ->get();

        $projectSummaries = [];
        $projLines = [];
        foreach ($projects as $p) {
            $tableList = [];
            try {
                $pw = Crypt::decryptString($p->password_encrypted);
                $pdo = new PDO("pgsql:host={$p->host};port={$p->port};dbname={$p->db_name}", $p->username, $pw, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT => 2,
                ]);
                $tbls = $pdo->query("
                    SELECT table_name, string_agg(column_name || ' ' || data_type, ', ' ORDER BY ordinal_position) AS cols
                    FROM information_schema.columns
                    WHERE table_schema = 'public'
                    GROUP BY table_name
                    ORDER BY table_name
                    LIMIT 12
                ")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($tbls as $t) {
                    $tableList[] = "{$t['table_name']}(" . mb_substr((string)$t['cols'], 0, 140) . ")";
                }
            } catch (\Throwable) {
            }

            $repoTag = $p->repository ? " | repo={$p->repository}" : " | repo=(none)";
            $tblTag = !empty($tableList) ? " | tables: " . implode('; ', $tableList) : " | tables: (kosong)";
            $projLines[] = "- [Project #{$p->id}] {$p->name} (slug={$p->slug}, db={$p->db_name}, status={$p->status}{$repoTag}){$tblTag}";
            $projectSummaries[] = [
                'id' => $p->id,
                'name' => $p->name,
                'slug' => $p->slug,
                'db_name' => $p->db_name,
                'repository' => $p->repository,
                'tables_count' => count($tableList),
            ];
        }

        // Accessible repositories
        $root = config('pgmanager.root') ?: base_path('../../');
        $reposBase = rtrim($root, '/') . '/repositories';
        $repoSummaries = [];
        $repoLines = [];
        if (is_dir($reposBase)) {
            $inspector = app(RepoSchemaInspector::class);
            $dirs = glob($reposBase . '/*', GLOB_ONLYDIR) ?: [];
            sort($dirs);
            foreach ($dirs as $dir) {
                $name = basename($dir);
                $ownerFile = $dir . '/.pgm_owner';
                $owner = is_file($ownerFile) ? trim((string)@file_get_contents($ownerFile)) : 'nnaufalasyam7@gmail.com';
                if (!$isAdmin && $owner !== $user->email) {
                    continue;
                }
                $linked = $projects->firstWhere('repository', $name);
                $disc = $inspector->discover($name);
                $tablesStr = !empty($disc['tables']) ? implode(', ', array_slice($disc['tables'], 0, 12)) : 'none';
                $repoLines[] = "- [Repo] {$name}" . ($linked ? " -> linked_db={$linked->db_name}" : " -> (belum linked ke DB)") . " | detected_tables: {$tablesStr}";
                $repoSummaries[] = [
                    'name' => $name,
                    'linked_db' => $linked->db_name ?? null,
                    'linked_project_id' => $linked->id ?? null,
                    'detected_tables' => $disc['tables'] ?? [],
                ];
            }
        }

        // PostgreSQL server databases (Super Admin only)
        $pgDatabases = [];
        if ($isSuper) {
            try {
                $adminPdo = app(ProvisioningService::class)->admin();
                $pgDatabases = $adminPdo->query("
                    SELECT datname AS name, pg_size_pretty(pg_database_size(datname)) AS size
                    FROM pg_database
                    WHERE NOT datistemplate
                    ORDER BY datname
                ")->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable) {
            }
        }

        $lines = ["INVENTARIS GLOBAL POSTGRES MANAGER:"];
        $lines[] = "Proyek Database (" . count($projLines) . "):";
        $lines[] = !empty($projLines) ? implode("\n", $projLines) : "- (Belum ada proyek database)";
        $lines[] = "Repositories (" . count($repoLines) . "):";
        $lines[] = !empty($repoLines) ? implode("\n", $repoLines) : "- (Belum ada repository)";
        if (!empty($pgDatabases)) {
            $dbList = array_map(fn($d) => "{$d['name']} ({$d['size']})", $pgDatabases);
            $lines[] = "Semua Database PostgreSQL di Server: " . implode(', ', $dbList);
        }

        return [
            'projects' => $projectSummaries,
            'repositories' => $repoSummaries,
            'pg_databases' => $pgDatabases,
            'summary_text' => implode("\n", $lines),
        ];
    }

    /**
     * Combine project DB schema, repository context, or global DB inventory for chat prompt.
     */
    public function buildCombinedContext(?int $projectId, ?string $repo, string $contextMode, User $user): string
    {
        if ($contextMode === 'none') {
            return '';
        }

        if ($contextMode === 'global' || (!$projectId && !$repo && $contextMode === 'auto')) {
            return "KONTEKS DATABASE & REPOSITORY KESELURUHAN:\n" . $this->getGlobalSystemContext($user)['summary_text'];
        }

        $blocks = [];
        $resolvedRepo = $repo ? trim($repo) : null;
        $resolvedProjectId = $projectId;

        if ($resolvedProjectId) {
            $schemaCtx = $this->getProjectSchemaContext($resolvedProjectId, $user);
            $blocks[] = "KONTEKS DATABASE PROYEK TERHUBUNG:\n" . $schemaCtx['schema_text'];
            if (!$resolvedRepo && !empty($schemaCtx['project']['repository'])) {
                $resolvedRepo = $schemaCtx['project']['repository'];
            }
        }

        if ($resolvedRepo) {
            $repoCtx = $this->getRepositoryContext($resolvedRepo, $user);
            $blocks[] = "KONTEKS REPOSITORY TERHUBUNG:\n" . $repoCtx['repo_text'];
            if (!$resolvedProjectId && !empty($repoCtx['linked_project'])) {
                $lp = $repoCtx['linked_project'];
                if ($user->isSuperAdmin() || $lp->created_by == $user->id) {
                    $schemaCtx = $this->getProjectSchemaContext((int)$lp->id, $user);
                    $blocks[] = "KONTEKS DATABASE PROYEK DARI REPO:\n" . $schemaCtx['schema_text'];
                }
            }
        }

        return implode("\n\n", $blocks);
    }

    /**
     * Execute a strictly read-only SQL query (SELECT / WITH / EXPLAIN) on a project DB.
     */
    public function executeReadOnlySql(int $projectId, string $sql, User $user): array
    {
        $sql = trim($sql);
        // Remove trailing semicolon(s)
        $sql = rtrim($sql, " \t\n\r\0\x0B;");
        if ($sql === '') {
            throw new \InvalidArgumentException('Query SQL kosong.');
        }

        // Strip SQL comments for validation check
        $stripped = preg_replace('/--[^\n]*\n?/', ' ', $sql);
        $stripped = preg_replace('/\/\*.*?\*\//s', ' ', (string)$stripped);
        $stripped = trim((string)$stripped);

        // Disallow multiple statements (semicolon outside single-quoted string literals)
        $noQuotes = preg_replace("/'(?:''|[^'])*'/", "''", $stripped);
        if (str_contains((string)$noQuotes, ';')) {
            throw new \InvalidArgumentException('Hanya satu statement SQL yang diizinkan.');
        }

        if (!preg_match('/^(SELECT|WITH|EXPLAIN)\b/i', $stripped)) {
            throw new \InvalidArgumentException('Hanya query baca-saja (SELECT / WITH / EXPLAIN) yang diizinkan di asisten AI.');
        }

        $forbidden = '/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|GRANT|REVOKE|COPY|CALL|DO|VACUUM|REINDEX|CLUSTER|LOCK|SET|RESET|LISTEN|NOTIFY|EXECUTE|PREPARE|DEALLOCATE)\b/i';
        if (preg_match($forbidden, (string)$noQuotes, $m)) {
            throw new \InvalidArgumentException("Kata kunci '{$m[1]}' tidak diizinkan dalam mode read-only.");
        }

        $project = DB::table('projects')
            ->join('database_connections as c', 'c.project_id', '=', 'projects.id')
            ->join('project_databases as d', 'd.project_id', '=', 'projects.id')
            ->where('projects.id', $projectId)
            ->select('projects.*', 'c.host', 'c.port', 'c.username', 'c.password_encrypted', 'd.db_name')
            ->first();

        if (!$project) {
            abort(404, 'Proyek database tidak ditemukan.');
        }
        if (!$user->isSuperAdmin() && $project->created_by != $user->id) {
            abort(403, 'Akses ditolak.');
        }

        $password = Crypt::decryptString($project->password_encrypted);
        $pdo = new PDO(
            "pgsql:host={$project->host};port={$project->port};dbname={$project->db_name}",
            $project->username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5,
            ]
        );

        $started = microtime(true);
        $pdo->exec('BEGIN READ ONLY');
        try {
            $pdo->exec("SET LOCAL statement_timeout = '5000'");
            $stmt = $pdo->query($sql);
            $allRows = $stmt->fetchAll();
            $totalFetched = count($allRows);
            $truncated = $totalFetched > 100;
            $rows = $truncated ? array_slice($allRows, 0, 100) : $allRows;
            $columns = !empty($rows) ? array_keys($rows[0]) : [];
            $pdo->exec('ROLLBACK');
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable $_) {
            }
            throw $e;
        }

        $elapsedMs = round((microtime(true) - $started) * 1000, 1);

        return [
            'columns' => $columns,
            'rows' => $rows,
            'row_count' => count($rows),
            'total_fetched' => $totalFetched,
            'truncated' => $truncated,
            'elapsed_ms' => $elapsedMs,
        ];
    }

    /**
     * Stream /api/chat from Ollama server and invoke callback per NDJSON event.
     */
    public function streamChat(array $messages, string $model, array $options, callable $onEvent): array
    {
        $baseUrl = $this->getBaseUrl();
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => true,
            'options' => array_filter([
                'temperature' => isset($options['temperature']) ? (float)$options['temperature'] : 0.4,
                'num_ctx' => isset($options['num_ctx']) ? (int)$options['num_ctx'] : 4096,
                'top_p' => isset($options['top_p']) ? (float)$options['top_p'] : 0.9,
            ], fn($v) => $v !== null),
        ];

        $fullContent = '';
        $finalMeta = [];
        $buf = '';
        $streamError = null;

        $ch = curl_init("{$baseUrl}/api/chat");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/x-ndjson'],
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, &$fullContent, &$finalMeta, &$streamError, $onEvent) {
                $buf .= $chunk;
                while (($pos = strpos($buf, "\n")) !== false) {
                    $line = trim(substr($buf, 0, $pos));
                    $buf = substr($buf, $pos + 1);
                    if ($line === '') {
                        continue;
                    }
                    $ev = json_decode($line, true);
                    if (!is_array($ev)) {
                        continue;
                    }
                    if (!empty($ev['error'])) {
                        $streamError = (string)$ev['error'];
                        $onEvent(['type' => 'error', 'error' => $streamError]);
                        continue;
                    }
                    $token = (string)($ev['message']['content'] ?? '');
                    if ($token !== '') {
                        $fullContent .= $token;
                        $onEvent(['type' => 'token', 'content' => $token]);
                    }
                    if (!empty($ev['done'])) {
                        $evalCount = (int)($ev['eval_count'] ?? 0);
                        $evalDurationNs = (int)($ev['eval_duration'] ?? 0);
                        $totalDurationNs = (int)($ev['total_duration'] ?? 0);
                        $tokensPerSec = ($evalDurationNs > 0 && $evalCount > 0)
                            ? round($evalCount / ($evalDurationNs / 1e9), 2)
                            : null;
                        $finalMeta = [
                            'model' => $ev['model'] ?? null,
                            'eval_count' => $evalCount,
                            'prompt_eval_count' => (int)($ev['prompt_eval_count'] ?? 0),
                            'eval_duration_ms' => round($evalDurationNs / 1e6, 1),
                            'total_duration_ms' => round($totalDurationNs / 1e6, 1),
                            'tokens_per_sec' => $tokensPerSec,
                        ];
                    }
                }
                return strlen($chunk);
            },
        ]);

        $ok = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!$ok || $httpCode >= 400) {
            $msg = $streamError ?: ($curlErr ?: "Ollama mengembalikan HTTP {$httpCode}");
            throw new \RuntimeException($msg);
        }
        if ($streamError !== null) {
            throw new \RuntimeException($streamError);
        }

        return [
            'content' => $fullContent,
            'meta' => $finalMeta,
        ];
    }

    private function httpJson(string $method, string $url, ?array $body = null, int $timeout = 5): array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $err !== '') {
            return ['ok' => false, 'code' => $code, 'error' => $err ?: 'Koneksi gagal', 'data' => null];
        }
        $decoded = json_decode($raw, true);
        if ($code >= 400) {
            return [
                'ok' => false,
                'code' => $code,
                'error' => is_array($decoded) && !empty($decoded['error']) ? $decoded['error'] : "HTTP {$code}",
                'data' => $decoded,
            ];
        }
        return ['ok' => true, 'code' => $code, 'error' => null, 'data' => $decoded ?? []];
    }
}
