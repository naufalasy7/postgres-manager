<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB, Crypt};
use App\Services\Audit;

class DeploymentService
{
    protected string $root;

    public function __construct()
    {
        $this->root = rtrim(config('pgmanager.root') ?: base_path('../../'), '/');
    }

    /**
     * Get system IP addresses (LAN, Tailscale, Localhost).
     */
    public function getSystemIps(): array
    {
        $lan = trim((string)@shell_exec("hostname -I 2>/dev/null | awk '{print $1}'")) ?: '127.0.0.1';
        $tailscale = trim((string)@shell_exec("tailscale ip -4 2>/dev/null | head -1")) ?: null;

        return [
            'lan' => $lan,
            'tailscale' => $tailscale,
            'local' => '127.0.0.1',
        ];
    }

    /**
     * Find an available port, default starting from 8200 up to 8300.
     */
    public function allocatePort(?int $preferredPort = null, ?int $excludeProjectId = null): int
    {
        if ($preferredPort && $preferredPort >= 1024 && $preferredPort <= 65535) {
            if ($this->isPortAvailable($preferredPort, $excludeProjectId)) {
                return $preferredPort;
            }
        }

        for ($p = 8200; $p <= 8300; $p++) {
            if ($this->isPortAvailable($p, $excludeProjectId)) {
                return $p;
            }
        }

        // Fallback
        return rand(8301, 8999);
    }

    /**
     * Check if a port is not in use by DB projects or system processes.
     */
    public function isPortAvailable(int $port, ?int $excludeProjectId = null): bool
    {
        $q = DB::table('projects')->where('deploy_port', $port)->where('deploy_status', 'running');
        if ($excludeProjectId) {
            $q->where('id', '!=', $excludeProjectId);
        }
        if ($q->exists()) {
            return false;
        }

        // Test TCP connection
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            return false; // Port is occupied
        }

        return true;
    }

    /**
     * Check if a process is still alive.
     */
    public function isProcessAlive(?int $pid): bool
    {
        if (!$pid || $pid <= 0) return false;
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }
        $out = trim((string)@shell_exec("kill -0 {$pid} 2>&1"));
        return empty($out);
    }

    /**
     * Check if a port is currently listening.
     */
    public function isPortListening(int $port): bool
    {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
        if ($fp) {
            fclose($fp);
            return true;
        }
        return false;
    }

    /**
     * Detect possible launch configurations for a project.
     */
    public function detectLaunchConfig(object $project): array
    {
        $options = [];
        $repoName = $project->repository ?? null;
        $repoDir = $repoName ? "{$this->root}/repositories/{$repoName}" : null;

        $appConfigs = [];

        // Inspect Repository if linked (supports root and nested ZIP-extracted folders)
        if ($repoDir && is_dir($repoDir)) {
            $found = $this->scanRepoLaunchables($repoDir, 6);

            // 1. Python Web / API Apps
            foreach ($found['python'] as $idx => $py) {
                $relPath = $py['rel'];
                $workDir = $py['dir'];
                $file = basename($relPath);
                $stem = pathinfo($file, PATHINFO_FILENAME);
                $content = @file_get_contents($py['full'], false, null, 0, 65536) ?: '';
                $reqText = (@file_get_contents($workDir . '/requirements.txt') ?: '')
                    . "\n" . (@file_get_contents(dirname($workDir) . '/requirements.txt') ?: '');
                $isAsgi = (bool)preg_match('/\b(FastAPI|Starlette|Litestar|uvicorn)\b/i', $content)
                    || (bool)preg_match('/\b(fastapi|uvicorn|starlette)\b/i', $reqText);
                $isDjango = ($file === 'manage.py');

                $pyEnv = $this->resolvePythonEnv($workDir, $repoDir);
                $prefix = $pyEnv['prefix'];
                $pyBin = $pyEnv['python'];

                if ($isAsgi) {
                    $cmd = "{$prefix}{$pyBin} -m uvicorn {$stem}:app --host 0.0.0.0 --port {PORT}";
                } elseif ($isDjango) {
                    $cmd = "{$prefix}{$pyBin} manage.py runserver 0.0.0.0:{PORT}";
                } else {
                    $cmd = "{$prefix}{$pyBin} {$file}";
                }

                $appConfigs[] = [
                    'id' => $idx === 0 ? 'python_app' : 'python_app_' . ($idx + 1),
                    'name' => "Python Web / API App ({$relPath})",
                    'command' => trim($cmd),
                    'dir' => $workDir,
                    'description' => "Aplikasi Python / Web yang terdeteksi di {$relPath}.",
                    'recommended' => ($idx === 0),
                ];
            }

            // 2. Node.js Web Apps (package.json)
            foreach ($found['node'] as $idx => $pkg) {
                $relPath = $pkg['rel'];
                $workDir = $pkg['dir'];
                $json = @json_decode((string)@file_get_contents($pkg['full']), true);
                $scripts = is_array($json['scripts'] ?? null) ? $json['scripts'] : [];

                if (!empty($scripts['start'])) {
                    $cmd = 'npm start';
                } elseif (!empty($scripts['preview'])) {
                    $cmd = 'npm run preview -- --host 0.0.0.0 --port {PORT}';
                } elseif (!empty($scripts['dev'])) {
                    $cmd = 'npm run dev -- --host 0.0.0.0 --port {PORT}';
                } else {
                    continue;
                }

                $hasRec = !empty(array_filter($appConfigs, fn($c) => !empty($c['recommended'])));
                $appConfigs[] = [
                    'id' => $idx === 0 ? 'node_app' : 'node_app_' . ($idx + 1),
                    'name' => "Node.js Web App ({$relPath})",
                    'command' => $cmd,
                    'dir' => $workDir,
                    'description' => "Aplikasi Node.js yang terdeteksi di {$relPath}.",
                    'recommended' => !$hasRec && ($idx === 0),
                ];
            }

            // 3. PHP Web Apps (public/index.php or index.php)
            foreach ($found['php'] as $idx => $phpEntry) {
                $relPath = $phpEntry['rel'];
                $workDir = $phpEntry['dir'];
                $hasRec = !empty(array_filter($appConfigs, fn($c) => !empty($c['recommended'])));
                $appConfigs[] = [
                    'id' => $idx === 0 ? 'php_app' : 'php_app_' . ($idx + 1),
                    'name' => "PHP Web App ({$relPath})",
                    'command' => 'php -S 0.0.0.0:{PORT}',
                    'dir' => $workDir,
                    'description' => "Aplikasi web PHP yang terdeteksi di {$relPath}.",
                    'recommended' => !$hasRec && ($idx === 0),
                ];
            }

            // 4. Static Web Frontend (index.html)
            foreach ($found['static'] as $idx => $html) {
                $relPath = $html['rel'];
                $workDir = $html['dir'];
                $hasRec = !empty(array_filter($appConfigs, fn($c) => !empty($c['recommended'])));
                $appConfigs[] = [
                    'id' => $idx === 0 ? 'static_web' : 'static_web_' . ($idx + 1),
                    'name' => "Static Web Frontend ({$relPath})",
                    'command' => 'python3 -m http.server {PORT} --bind 0.0.0.0',
                    'dir' => $workDir,
                    'description' => "Website statis HTML/JS yang terdeteksi di {$relPath}.",
                    'recommended' => !$hasRec && ($idx === 0),
                ];
            }

            // 5. Shell Script Runners (run.sh / deploy.sh / start.sh)
            foreach ($found['scripts'] as $idx => $sh) {
                $relPath = $sh['rel'];
                $workDir = $sh['dir'];
                $file = basename($relPath);
                $appConfigs[] = [
                    'id' => $idx === 0 ? 'script_runner' : 'script_runner_' . ($idx + 1),
                    'name' => "Shell Script Runner ({$relPath})",
                    'command' => "bash {$file} start 2>/dev/null || bash {$file}",
                    'dir' => $workDir,
                    'description' => "Skrip peluncur yang terdeteksi di repository: {$relPath}.",
                    'recommended' => false,
                ];
            }
        }

        // Built-in PostgreSQL REST API & Web Explorer (recommended only when no repo app was detected)
        $builtinScript = "{$this->root}/app/backend/deploy-runners/db_api_server.php";
        if (!file_exists($builtinScript)) {
            $builtinScript = "{$this->root}/app/backend-overlay/deploy-runners/db_api_server.php";
        }
        $hasAppRec = !empty(array_filter($appConfigs, fn($c) => !empty($c['recommended'])));
        $options[] = [
            'id' => 'builtin_api',
            'name' => 'Built-in PostgreSQL REST API & Database Explorer',
            'command' => "php -S 0.0.0.0:{PORT} {$builtinScript}",
            'dir' => !empty($project->directory) ? $project->directory : "{$this->root}/projects/{$project->slug}",
            'description' => 'Layanan RESTful API otomatis (GET/POST/PUT/DELETE) dan web browser penjelajah data langsung untuk database ini tanpa konfigurasi tambahan.',
            'recommended' => !$hasAppRec,
        ];

        return array_merge($options, $appConfigs);
    }

    /**
     * Recursively scan repository for web/API entrypoints (handles nested ZIP extractions).
     */
    protected function scanRepoLaunchables(string $repoDir, int $maxDepth = 6): array
    {
        $python = [];
        $node = [];
        $php = [];
        $static = [];
        $scripts = [];

        $skipDirs = ['.git', 'node_modules', '.venv', 'venv', '__pycache__', 'vendor', 'logs', 'database', 'firmware', 'run', 'backups', 'exports'];
        $pyPriority = ['main.py' => 1, 'app.py' => 2, 'server.py' => 3, 'asgi.py' => 4, 'wsgi.py' => 5, 'manage.py' => 6];
        $shPriority = ['run.sh' => 1, 'start.sh' => 2, 'deploy.sh' => 3];

        $walk = function (string $dir, int $depth) use (&$walk, $repoDir, $maxDepth, $skipDirs, $pyPriority, $shPriority, &$python, &$node, &$php, &$static, &$scripts) {
            if ($depth > $maxDepth) {
                return;
            }
            $items = @scandir($dir);
            if (!$items) {
                return;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $full = $dir . '/' . $item;
                $rel = ltrim(substr($full, strlen($repoDir)), '/');
                if (is_dir($full) && !is_link($full)) {
                    if (!in_array($item, $skipDirs, true)) {
                        $walk($full, $depth + 1);
                    }
                    continue;
                }
                if (!is_file($full)) {
                    continue;
                }
                if (isset($pyPriority[$item])) {
                    $python[] = ['full' => $full, 'rel' => $rel, 'dir' => $dir, 'depth' => $depth, 'prio' => $pyPriority[$item]];
                } elseif ($item === 'package.json') {
                    $node[] = ['full' => $full, 'rel' => $rel, 'dir' => $dir, 'depth' => $depth, 'prio' => 1];
                } elseif ($item === 'index.php') {
                    $prio = (basename($dir) === 'public') ? 1 : 2;
                    $php[] = ['full' => $full, 'rel' => $rel, 'dir' => $dir, 'depth' => $depth, 'prio' => $prio];
                } elseif ($item === 'index.html') {
                    $prio = (basename($dir) === 'dist' || basename($dir) === 'public' || basename($dir) === 'frontend') ? 1 : 2;
                    $static[] = ['full' => $full, 'rel' => $rel, 'dir' => $dir, 'depth' => $depth, 'prio' => $prio];
                } elseif (isset($shPriority[$item])) {
                    $scripts[] = ['full' => $full, 'rel' => $rel, 'dir' => $dir, 'depth' => $depth, 'prio' => $shPriority[$item]];
                }
            }
        };

        $walk($repoDir, 0);

        $sorter = fn($a, $b) => ($a['prio'] <=> $b['prio']) ?: ($a['depth'] <=> $b['depth']) ?: strcmp($a['rel'], $b['rel']);
        usort($python, $sorter);
        usort($node, $sorter);
        usort($php, $sorter);
        usort($static, $sorter);
        usort($scripts, $sorter);

        return [
            'python' => array_slice($python, 0, 3),
            'node' => array_slice($node, 0, 2),
            'php' => array_slice($php, 0, 2),
            'static' => array_slice($static, 0, 2),
            'scripts' => array_slice($scripts, 0, 2),
        ];
    }

    /**
     * Resolve Python interpreter and PYTHONPATH (supports ZIP-extracted .venv where symlinks/exec bits were stripped).
     */
    protected function resolvePythonEnv(string $workDir, string $repoDir): array
    {
        $candidates = [];
        $cur = $workDir;
        $realRepo = realpath($repoDir) ?: $repoDir;
        for ($i = 0; $i < 8; $i++) {
            $candidates[] = "{$cur}/.venv";
            $candidates[] = "{$cur}/venv";
            if ($cur === $realRepo || $cur === $repoDir || $cur === '/' || $cur === '.') {
                break;
            }
            $parent = dirname($cur);
            if ($parent === $cur) {
                break;
            }
            $cur = $parent;
        }
        $candidates[] = dirname($this->root) . '/Database/tubes_semester5/smartroom-pi/smartroom-pi/.venv';
        $candidates[] = dirname($this->root) . '/.venv';

        foreach (array_unique($candidates) as $venv) {
            if (!is_dir($venv)) {
                continue;
            }
            $pyBin = "{$venv}/bin/python3";
            if (is_file($pyBin) && is_executable($pyBin)) {
                $ok = trim((string)@shell_exec(escapeshellarg($pyBin) . " -c 'import uvicorn' 2>/dev/null && echo OK"));
                if ($ok === 'OK') {
                    return ['python' => $pyBin, 'prefix' => ''];
                }
            }
            // ZIP-extracted .venv: bin/python3 symlink may have lost exec bit, use system python3 + site-packages
            $sitePkgs = glob("{$venv}/lib/python*/site-packages", GLOB_ONLYDIR) ?: [];
            if (!empty($sitePkgs)) {
                $sp = $sitePkgs[0];
                $sysPy = trim((string)@shell_exec('command -v python3 2>/dev/null')) ?: 'python3';
                $ok = trim((string)@shell_exec('env PYTHONPATH=' . escapeshellarg($sp) . ' ' . escapeshellarg($sysPy) . " -c 'import uvicorn' 2>/dev/null && echo OK"));
                if ($ok === 'OK') {
                    return ['python' => $sysPy, 'prefix' => 'env PYTHONPATH=' . escapeshellarg($sp) . ' '];
                }
            }
        }

        $sysPy = trim((string)@shell_exec('command -v python3 2>/dev/null')) ?: 'python3';
        return ['python' => $sysPy, 'prefix' => ''];
    }

    /**
     * Get live deployment status and URLs for a project.
     */
    public function getStatus(int $projectId): array
    {
        $project = DB::table('projects')
            ->join('project_databases as d', 'd.project_id', '=', 'projects.id')
            ->where('projects.id', $projectId)
            ->select('projects.*', 'd.db_name', 'd.db_user')
            ->first();

        if (!$project) {
            abort(404, 'Proyek tidak ditemukan.');
        }

        $port = (int)($project->deploy_port ?: 0);
        $pid = (int)($project->deploy_pid ?: 0);
        $isAlive = $this->isProcessAlive($pid);
        $isListening = $port > 0 ? $this->isPortListening($port) : false;

        $status = $project->deploy_status ?: 'stopped';

        // Reconcile status with real system state
        if ($status === 'running') {
            if (!$isAlive && !$isListening) {
                $status = 'stopped';
                DB::table('projects')->where('id', $projectId)->update([
                    'deploy_status' => 'stopped',
                    'deploy_pid' => null,
                    'updated_at' => now(),
                ]);
            }
        } elseif ($status === 'stopped' && $isListening && $isAlive) {
            $status = 'running';
            DB::table('projects')->where('id', $projectId)->update([
                'deploy_status' => 'running',
                'updated_at' => now(),
            ]);
        }

        $ips = $this->getSystemIps();
        $urls = [];
        if ($port > 0) {
            $urls = [
                'lan' => "http://{$ips['lan']}:{$port}",
                'tailscale' => $ips['tailscale'] ? "http://{$ips['tailscale']}:{$port}" : null,
                'local' => "http://127.0.0.1:{$port}",
            ];
        }

        // Process uptime and memory
        $uptime = null;
        $memory = null;
        if ($isAlive && $pid > 0) {
            $stat = @shell_exec("ps -o etime=,rss= -p {$pid} 2>/dev/null");
            if ($stat) {
                $parts = preg_split('/\s+/', trim($stat));
                $uptime = $parts[0] ?? null;
                if (isset($parts[1])) {
                    $memory = round(((int)$parts[1]) / 1024, 1) . ' MB';
                }
            }
        }

        return [
            'id' => $projectId,
            'project_id' => $projectId,
            'name' => $project->name,
            'slug' => $project->slug,
            'db_name' => $project->db_name,
            'repository' => $project->repository,
            'deploy_status' => $status,
            'deploy_port' => $port,
            'deploy_type' => $project->deploy_type ?: 'auto',
            'deploy_command' => $project->deploy_command,
            'deploy_dir' => $project->deploy_dir,
            'deploy_pid' => $isAlive ? $pid : null,
            'auto_deploy' => (bool)$project->auto_deploy,
            'deployed_at' => $project->deployed_at,
            'deploy_error' => $project->deploy_error,
            'is_alive' => $isAlive,
            'is_listening' => $isListening,
            'urls' => $urls,
            'system_ips' => $ips,
            'uptime' => $uptime,
            'memory' => $memory,
            'detected_configs' => $this->detectLaunchConfig($project),
        ];
    }

    /**
     * Deploy or Redeploy a database project.
     */
    public function deploy(int $projectId, array $options = []): array
    {
        $project = DB::table('projects')
            ->join('project_databases as d', 'd.project_id', '=', 'projects.id')
            ->join('database_connections as c', 'c.project_id', '=', 'projects.id')
            ->where('projects.id', $projectId)
            ->select('projects.*', 'd.db_name', 'd.db_user', 'c.host', 'c.port', 'c.password_encrypted')
            ->first();

        if (!$project) {
            abort(404, 'Proyek tidak ditemukan.');
        }

        $slug = $project->slug;
        $projectDir = !empty($project->directory) ? $project->directory : "{$this->root}/projects/{$slug}";
        if (!is_dir($projectDir)) {
            mkdir($projectDir, 0755, true);
        }
        $logDir = "{$projectDir}/logs";
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }
        $logFile = "{$logDir}/deploy.log";

        // Stop any old process
        $this->stop($projectId);

        // Determine Port
        $port = (int)($options['port'] ?? $project->deploy_port ?: 0);
        if ($port <= 0 || !$this->isPortAvailable($port, $projectId)) {
            $port = $this->allocatePort($port ?: null, $projectId);
        }

        // Determine Deploy Type and Command
        $deployType = $options['deploy_type'] ?? $project->deploy_type ?: 'auto';
        $command = trim((string)($options['deploy_command'] ?? $project->deploy_command ?? ''));
        $workDir = trim((string)($options['deploy_dir'] ?? $project->deploy_dir ?? ''));

        $shouldAutoDetect = empty($command) || $deployType === 'auto' || !empty($options['auto_detect']);
        // If previously defaulted to builtin_api and user triggers generic Deploy/Restart after uploading repo files, upgrade to detected web app
        if (!$shouldAutoDetect && empty($options['deploy_type']) && $deployType === 'builtin_api' && !empty($project->repository)) {
            $shouldAutoDetect = true;
        }

        if ($shouldAutoDetect) {
            $configs = $this->detectLaunchConfig($project);
            $chosen = null;
            foreach ($configs as $cfg) {
                if (!empty($cfg['recommended'])) {
                    $chosen = $cfg;
                    break;
                }
            }
            if (!$chosen) {
                $chosen = $configs[0] ?? null;
            }

            if ($chosen) {
                $command = $chosen['command'];
                $workDir = $chosen['dir'];
                $deployType = $chosen['id'];
            }
        }

        // Fallback command: Built-in DB REST API Runner
        if (empty($command)) {
            $builtinScript = "{$this->root}/app/backend/deploy-runners/db_api_server.php";
            if (!file_exists($builtinScript)) {
                $builtinScript = "{$this->root}/app/backend-overlay/deploy-runners/db_api_server.php";
            }
            $command = "php -S 0.0.0.0:{PORT} {$builtinScript}";
            $workDir = $projectDir;
            $deployType = 'builtin_api';
        }

        // Replace {PORT} in command
        $actualCommand = str_replace('{PORT}', (string)$port, $command);

        // Decrypt DB password
        $dbPassword = Crypt::decryptString($project->password_encrypted);

        // URL koneksi universal (Prisma, Sequelize, TypeORM, Alembic, FastAPI, dll.)
        $encodedUser = rawurlencode($project->db_user);
        $encodedPass = rawurlencode($dbPassword);
        $dbUrl = "postgresql://{$encodedUser}:{$encodedPass}@{$project->host}:{$project->port}/{$project->db_name}?schema=public&sslmode=disable";
        $postgresUrl = "postgresql://{$encodedUser}:{$encodedPass}@{$project->host}:{$project->port}/{$project->db_name}?sslmode=disable";
        $asyncUrl = "postgresql+asyncpg://{$encodedUser}:{$encodedPass}@{$project->host}:{$project->port}/{$project->db_name}";

        // Update project .env
        $envContent = "DB_CONNECTION=pgsql\n"
            . "DB_HOST={$project->host}\n"
            . "DB_PORT={$project->port}\n"
            . "DB_DATABASE={$project->db_name}\n"
            . "DB_NAME={$project->db_name}\n"
            . "DB_USERNAME={$project->db_user}\n"
            . "DB_USER={$project->db_user}\n"
            . "DB_PASSWORD={$dbPassword}\n"
            . "DATABASE_URL=" . escapeshellarg($dbUrl) . "\n"
            . "POSTGRES_URL=" . escapeshellarg($postgresUrl) . "\n"
            . "ASYNC_DATABASE_URL=" . escapeshellarg($asyncUrl) . "\n"
            . "PORT={$port}\n"
            . "HTTP_PORT={$port}\n"
            . "HOST=0.0.0.0\n"
            . "PROJECT_NAME=" . escapeshellarg($project->name) . "\n"
            . "PROJECT_SLUG={$slug}\n";

        if (!is_dir("{$projectDir}/config")) {
            mkdir("{$projectDir}/config", 0755, true);
        }
        file_put_contents("{$projectDir}/config/.env", $envContent);
        @chmod("{$projectDir}/config/.env", 0600);

        // Auto-Sync .env ke folder repository jika terhubung
        if ($project->repository) {
            try {
                app(\App\Services\RepoEnvSyncService::class)->sync($project->repository, [
                    'host' => $project->host,
                    'port' => $project->port,
                    'db_name' => $project->db_name,
                    'db_user' => $project->db_user,
                    'password' => $dbPassword,
                ]);
            } catch (\Throwable $e) {}
        }

        // Generate shell launcher script for isolated and safe execution
        $launcherScript = "{$projectDir}/run_deploy.sh";
        $header = "#!/usr/bin/env bash\n"
            . "set -a\n"
            . "source " . escapeshellarg("{$projectDir}/config/.env") . "\n"
            . "set +a\n"
            . "cd " . escapeshellarg($workDir ?: $projectDir) . " || exit 1\n"
            . "exec " . $actualCommand . "\n";

        @unlink($launcherScript);
        file_put_contents($launcherScript, $header);
        @chmod($launcherScript, 0755);

        // Clear or append to log
        $stamp = date('Y-m-d H:i:s');
        $initLog = "=======================================================\n"
            . "[{$stamp}] AUTO DEPLOY: {$project->name} ({$slug})\n"
            . "Port: {$port} | Type: {$deployType}\n"
            . "Directory: {$workDir}\n"
            . "Command: {$actualCommand}\n"
            . "=======================================================\n";
        file_put_contents($logFile, $initLog, FILE_APPEND);

        // Execute background process using setsid & nohup
        $cmd = "setsid nohup bash " . escapeshellarg($launcherScript) . " >> " . escapeshellarg($logFile) . " 2>&1 & echo $!";
        $pid = (int)trim((string)@shell_exec($cmd));

        file_put_contents("{$projectDir}/deploy.pid", (string)$pid);

        // Wait a moment to verify process starts
        usleep(1200000); // 1.2s

        $isAlive = $this->isProcessAlive($pid);
        $isListening = $this->isPortListening($port);

        $status = ($isAlive || $isListening) ? 'running' : 'failed';
        $error = null;
        if ($status === 'failed') {
            $error = 'Proses deploy keluar lebih awal. Silakan periksa tab Log Deployment.';
        }

        DB::table('projects')->where('id', $projectId)->update([
            'deploy_port' => $port,
            'deploy_status' => $status,
            'deploy_type' => $deployType,
            'deploy_command' => $command,
            'deploy_dir' => $workDir,
            'deploy_pid' => $isAlive ? $pid : null,
            'auto_deploy' => isset($options['auto_deploy']) ? (bool)$options['auto_deploy'] : (bool)$project->auto_deploy,
            'deployed_at' => now(),
            'deploy_error' => $error,
            'updated_at' => now(),
        ]);

        DB::table('database_operations')->insert([
            'project_id' => $projectId,
            'operation' => 'deploy',
            'status' => $status === 'running' ? 'ok' : 'failed',
            'details' => json_encode([
                'port' => $port,
                'pid' => $pid,
                'type' => $deployType,
                'command' => $actualCommand,
                'is_listening' => $isListening,
            ]),
            'user_id' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Audit::log('project.deploy', $slug, $status === 'running' ? 'ok' : 'failed', [
            'port' => $port,
            'type' => $deployType,
        ]);

        return $this->getStatus($projectId);
    }

    /**
     * Stop a running deployment.
     */
    public function stop(int $projectId): array
    {
        $project = DB::table('projects')->where('id', $projectId)->first();
        if (!$project) {
            abort(404, 'Proyek tidak ditemukan.');
        }

        $pid = (int)($project->deploy_pid ?: 0);
        $port = (int)($project->deploy_port ?: 0);

        // Kill process and process group
        if ($pid > 0) {
            @shell_exec("kill -TERM -{$pid} 2>/dev/null || kill -TERM {$pid} 2>/dev/null || kill -9 {$pid} 2>/dev/null");
        }

        // Also check if port is still bound by PID
        if ($port > 0) {
            @shell_exec("fuser -k -9 {$port}/tcp 2>/dev/null");
        }

        // Clean PID file
        $projectDir = !empty($project->directory) ? $project->directory : "{$this->root}/projects/{$project->slug}";
        $pidFile = "{$projectDir}/deploy.pid";
        if (file_exists($pidFile)) {
            @unlink($pidFile);
        }

        DB::table('projects')->where('id', $projectId)->update([
            'deploy_status' => 'stopped',
            'deploy_pid' => null,
            'updated_at' => now(),
        ]);

        DB::table('database_operations')->insert([
            'project_id' => $projectId,
            'operation' => 'deploy_stop',
            'status' => 'ok',
            'details' => json_encode(['port' => $port, 'pid' => $pid]),
            'user_id' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Audit::log('project.deploy_stop', $project->slug, 'ok', ['port' => $port]);

        return $this->getStatus($projectId);
    }

    /**
     * Restart a deployment.
     */
    public function restart(int $projectId): array
    {
        $this->stop($projectId);
        usleep(500000); // 0.5s
        return $this->deploy($projectId);
    }

    /**
     * Read the last lines from the deployment log.
     */
    public function getLogs(int $projectId, int $lines = 100): array
    {
        $project = DB::table('projects')->where('id', $projectId)->first();
        if (!$project) {
            abort(404, 'Proyek tidak ditemukan.');
        }

        $projectDir = !empty($project->directory) ? $project->directory : "{$this->root}/projects/{$project->slug}";
        $logFile = "{$projectDir}/logs/deploy.log";
        if (!file_exists($logFile)) {
            return [
                'project_id' => $projectId,
                'lines' => [],
                'content' => 'Belum ada log deployment untuk proyek ini.',
            ];
        }

        $lines = max(10, min(1000, $lines));
        $content = (string)@shell_exec("tail -n {$lines} " . escapeshellarg($logFile));

        return [
            'project_id' => $projectId,
            'lines' => explode("\n", trim($content)),
            'content' => $content,
        ];
    }

    /**
     * Update deployment configuration settings.
     */
    public function updateSettings(int $projectId, array $data): array
    {
        $project = DB::table('projects')->where('id', $projectId)->first();
        if (!$project) {
            abort(404, 'Proyek tidak ditemukan.');
        }

        $updates = ['updated_at' => now()];

        if (array_key_exists('deploy_port', $data) && $data['deploy_port']) {
            $p = (int)$data['deploy_port'];
            if ($p >= 1024 && $p <= 65535) {
                $updates['deploy_port'] = $p;
            }
        }

        if (array_key_exists('deploy_type', $data)) {
            $updates['deploy_type'] = $data['deploy_type'];
        }

        if (array_key_exists('deploy_command', $data)) {
            $updates['deploy_command'] = $data['deploy_command'] ? trim($data['deploy_command']) : null;
        }

        if (array_key_exists('deploy_dir', $data)) {
            $updates['deploy_dir'] = $data['deploy_dir'] ? trim($data['deploy_dir']) : null;
        }

        if (array_key_exists('auto_deploy', $data)) {
            $updates['auto_deploy'] = (bool)$data['auto_deploy'];
        }

        DB::table('projects')->where('id', $projectId)->update($updates);

        Audit::log('project.deploy_settings', $project->slug, 'ok', $updates);

        return $this->getStatus($projectId);
    }

    /**
     * Get deployment statuses for all projects across the system.
     */
    public function getAllDeployments(): array
    {
        $projects = DB::table('projects')
            ->join('project_databases as d', 'd.project_id', '=', 'projects.id')
            ->select('projects.id')
            ->orderBy('projects.name')
            ->get();

        $list = [];
        foreach ($projects as $p) {
            $list[] = $this->getStatus($p->id);
        }

        return $list;
    }
}
