<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\ProvisioningService;
use App\Services\RepoEnvSyncService;
use App\Services\RepoSchemaInspector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class RepositoryController extends Controller
{
    protected function getReposDir(): string
    {
        $root = config('pgmanager.root');
        if (!$root || !is_dir($root)) {
            $root = realpath(base_path('../../')) ?: base_path();
        }
        $dir = rtrim($root, '/') . '/repositories';
        if (!is_dir($dir)) {
            File::makeDirectory($dir, 0775, true, true);
        }
        $defaultRepo = $dir . '/postgres-scripts';
        if (!is_dir($defaultRepo)) {
            @mkdir($defaultRepo, 0775, true);
            @mkdir($defaultRepo . '/queries', 0775, true);
            @mkdir($defaultRepo . '/migrations', 0775, true);
            file_put_contents($defaultRepo . '/README.md', "# PostgreSQL Scripts Repository\n\nCentralized repository for PostgreSQL scripts, migrations, and queries.\n\n## Features\n- Drag & Drop Upload\n- In-browser Code Editing\n- Download Files & Repositories\n");
            file_put_contents($defaultRepo . '/queries/monitoring.sql', "-- Active connections & state\nSELECT pid, usename, datname, client_addr, state, query_start\nFROM pg_stat_activity\nWHERE state != 'idle'\nORDER BY query_start DESC;\n");
            file_put_contents($defaultRepo . '/migrations/001_init.sql', "-- Sample initial schema\nCREATE TABLE IF NOT EXISTS system_metrics (\n    id SERIAL PRIMARY KEY,\n    recorded_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),\n    cpu_usage NUMERIC(5,2),\n    memory_usage NUMERIC(5,2)\n);\n");
            try {
                $this->runGit($defaultRepo, ['init', '-b', 'main']);
                $this->runGit($defaultRepo, ['add', '.']);
                $this->runGit($defaultRepo, ['commit', '-m', 'Initial commit: PostgreSQL scripts and monitoring queries']);
            } catch (\Throwable $e) {}
        }
        return $dir;
    }

    public function getRepoOwner(string $repoPath): string
    {
        $ownerFile = $repoPath . '/.pgm_owner';
        if (file_exists($ownerFile)) {
            $owner = trim((string)file_get_contents($ownerFile));
            if (!empty($owner)) {
                return $owner;
            }
        }
        return 'nnaufalasyam7@gmail.com';
    }

    public function setRepoOwner(string $repoPath, string $ownerEmail): void
    {
        @file_put_contents($repoPath . '/.pgm_owner', trim($ownerEmail));
    }

    protected function checkRepoAccess(string $repoPath, bool $writeAccess = false): void
    {
        $user = auth()->user();
        if (!$user) {
            abort(401, 'Unauthenticated');
        }

        // Super Admin and Admin have full unrestricted access to all repositories
        if ($user->isSuperAdmin() || $user->role === 'admin') {
            return;
        }

        $owner = $this->getRepoOwner($repoPath);

        // Strict Isolation: Operators/users cannot access other users' repositories
        if ($owner !== $user->email) {
            abort(403, 'Akses ditolak: Repositori ini milik pengguna lain dan dilindungi.');
        }

        // Operator role is strictly read-only on repositories (no editing/uploading/deleting)
        if ($writeAccess && $user->role === 'user') {
            abort(403, 'Akses ditolak: Role Operator hanya memiliki izin membaca repositori.');
        }
    }

    protected function resolveRepoPath(string $repo, bool $writeAccess = false): string
    {
        if (!preg_match('/^[a-zA-Z0-9_\-\.]+$/', $repo)) {
            abort(400, 'Invalid repository name format.');
        }
        $base = $this->getReposDir();
        $repoPath = $base . '/' . $repo;
        if (!is_dir($repoPath)) {
            abort(404, "Repository '{$repo}' not found.");
        }
        $this->checkRepoAccess($repoPath, $writeAccess);
        return $repoPath;
    }

    protected function safePath(string $repoPath, ?string $subpath): string
    {
        $subpath = trim((string)$subpath, '/');
        // Prevent directory traversal
        $parts = explode('/', str_replace('\\', '/', $subpath));
        $clean = [];
        foreach ($parts as $p) {
            if ($p === '' || $p === '.') continue;
            if ($p === '..') {
                abort(400, 'Directory traversal is forbidden.');
            }
            if ($p === '.git') {
                abort(403, 'Access to .git directory is forbidden.');
            }
            $clean[] = $p;
        }

        $rel = implode('/', $clean);
        $full = empty($rel) ? $repoPath : ($repoPath . '/' . $rel);

        // Double check realpath or prefix
        $realRepo = realpath($repoPath) ?: $repoPath;
        if (file_exists($full)) {
            $realFull = realpath($full);
            if ($realFull === false || !str_starts_with($realFull, $realRepo)) {
                abort(403, 'Path is outside repository.');
            }
        }
        return $full;
    }

    protected function runGit(string $repoPath, array $args, ?string $userEmail = null, int $timeout = 120): string
    {
        $gitArgs = ['git', '-C', $repoPath];
        if ($userEmail) {
            $name = explode('@', $userEmail)[0] ?: 'Admin';
            $gitArgs[] = '-c';
            $gitArgs[] = "user.name={$name}";
            $gitArgs[] = '-c';
            $gitArgs[] = "user.email={$userEmail}";
        }
        $cmd = array_merge($gitArgs, $args);
        $process = new Process($cmd);
        $process->setTimeout($timeout);
        $process->run();

        if (!$process->isSuccessful()) {
            $err = trim($process->getErrorOutput()) ?: trim($process->getOutput());
            throw new \RuntimeException($err ?: 'Git command failed.');
        }
        return $process->getOutput();
    }

    public function index()
    {
        $base = $this->getReposDir();
        $dirs = File::directories($base);
        $repos = [];

        $user = auth()->user();
        $isSuper = $user?->isSuperAdmin() ?? false;
        $isAdmin = ($user?->role === 'admin') || $isSuper;
        $userEmail = $user?->email;

        foreach ($dirs as $dir) {
            $name = basename($dir);
            $repoOwner = $this->getRepoOwner($dir);

            // Admins & Super Admins see all repositories. Operators only see their own.
            if (!$isAdmin && $repoOwner !== $userEmail) {
                continue;
            }

            $isGit = is_dir($dir . '/.git');
            $branch = 'main';
            $commitCount = 0;
            $lastCommit = null;

            if ($isGit) {
                try {
                    $branchOut = trim($this->runGit($dir, ['branch', '--show-current']));
                    if ($branchOut) $branch = $branchOut;
                } catch (\Throwable $e) {}

                try {
                    $cnt = trim($this->runGit($dir, ['rev-list', '--count', 'HEAD']));
                    $commitCount = (int)$cnt;
                } catch (\Throwable $e) {}

                try {
                    $log = trim($this->runGit($dir, ['log', '-1', '--format=%h|%an|%ar|%s|%aI']));
                    if ($log) {
                        $parts = explode('|', $log, 5);
                        $lastCommit = [
                            'hash' => $parts[0] ?? '',
                            'author' => $parts[1] ?? '',
                            'time_ago' => $parts[2] ?? '',
                            'message' => $parts[3] ?? '',
                            'date' => $parts[4] ?? '',
                        ];
                    }
                } catch (\Throwable $e) {}
            }

            // Description from README or .git/description
            $desc = '';
            if (file_exists($dir . '/README.md')) {
                $lines = file($dir . '/README.md', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line && !str_starts_with($line, '#')) {
                        $desc = $line;
                        break;
                    }
                }
            }
            if (!$desc && file_exists($dir . '/.git/description')) {
                $d = trim(file_get_contents($dir . '/.git/description'));
                if (!str_contains($d, 'Unnamed repository')) {
                    $desc = $d;
                }
            }

            $linkedProject = DB::table('projects as p')
                ->join('project_databases as d', 'd.project_id', '=', 'p.id')
                ->where('p.repository', $name)
                ->where('p.status', '!=', 'archived')
                ->select('p.id', 'p.name', 'p.slug', 'd.db_name')
                ->first();

            $repos[] = [
                'name' => $name,
                'description' => $desc ?: 'PostgreSQL scripts & configuration repository',
                'branch' => $branch,
                'commits_count' => $commitCount,
                'last_commit' => $lastCommit,
                'owner' => $repoOwner,
                'is_owner' => ($repoOwner === $userEmail),
                'can_edit' => ($isAdmin || ($repoOwner === $userEmail && $user?->role !== 'user')),
                'linked_project' => $linkedProject ? [
                    'id' => $linkedProject->id,
                    'name' => $linkedProject->name,
                    'slug' => $linkedProject->slug,
                    'db_name' => $linkedProject->db_name,
                ] : null,
                'updated_at' => date('Y-m-d H:i:s', filemtime($dir)),
            ];
        }

        return response()->json($repos);
    }

    public function store(Request $r)
    {
        $user = $r->user();
        if ($user && $user->role === 'user') {
            return response()->json(['message' => 'Role Operator tidak diizinkan membuat repositori baru. Fitur ini hanya untuk Admin Terbatas dan Super Admin.'], 403);
        }

        $d = $r->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/^[a-zA-Z0-9_\-\.]+$/'],
            'description' => 'nullable|string|max:500',
            'init_readme' => 'nullable|boolean',
        ]);

        $base = $this->getReposDir();
        $repoPath = $base . '/' . $d['name'];
        if (is_dir($repoPath)) {
            return response()->json(['message' => "Repository '{$d['name']}' already exists."], 422);
        }

        File::makeDirectory($repoPath, 0775, true, true);

        $userEmail = $user?->email ?? 'admin@localhost';
        try {
            $this->runGit($repoPath, ['init', '-b', 'main'], $userEmail);

            $desc = $d['description'] ?? 'Repository created via Postgres Manager';
            $readmeContent = "# {$d['name']}\n\n{$desc}\n";
            file_put_contents($repoPath . '/README.md', $readmeContent);

            $this->runGit($repoPath, ['add', 'README.md'], $userEmail);
            $this->runGit($repoPath, ['commit', '-m', 'Initial commit'], $userEmail);

            // Record repository owner
            $this->setRepoOwner($repoPath, $userEmail);
            try {
                $this->runGit($repoPath, ['config', 'core.fileMode', 'false']);
            } catch (\Throwable $e) {}
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Failed to initialize git repository: ' . $e->getMessage()], 500);
        }

        Audit::log('repository.create', $d['name'], 'ok', ['owner' => $userEmail]);
        return response()->json([
            'name' => $d['name'],
            'description' => $d['description'] ?? '',
            'branch' => 'main',
            'owner' => $userEmail,
            'is_owner' => true,
            'can_edit' => true,
            'message' => 'Repository created successfully.',
        ], 201);
    }

    public function destroy(Request $r, string $repo)
    {
        $repoPath = $this->resolveRepoPath($repo, true);
        $user = $r->user();
        if ($user && $user->role === 'user') {
            return response()->json(['message' => 'Role Operator tidak diizinkan menghapus repositori.'], 403);
        }

        try {
            DB::table('projects')->where('repository', $repo)->update([
                'repository' => null,
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {}

        File::deleteDirectory($repoPath);

        Audit::log('repository.destroy', $repo, 'ok');

        return response()->json([
            'message' => "Repository '{$repo}' berhasil dihapus secara permanen.",
            'repo' => $repo,
        ]);
    }

    public function tree(Request $r, string $repo)
    {
        $repoPath = $this->resolveRepoPath($repo);
        $subpath = trim((string)$r->query('path', ''), '/');
        $targetDir = $this->safePath($repoPath, $subpath);

        if (!is_dir($targetDir)) {
            abort(404, 'Directory not found.');
        }

        // Get branch and HEAD info
        $branch = 'main';
        try {
            $b = trim($this->runGit($repoPath, ['branch', '--show-current']));
            if ($b) $branch = $b;
        } catch (\Throwable $e) {}

        $lastRepoCommit = null;
        try {
            $log = trim($this->runGit($repoPath, ['log', '-1', '--format=%h|%an|%ar|%s|%aI']));
            if ($log) {
                $p = explode('|', $log, 5);
                $lastRepoCommit = [
                    'hash' => $p[0] ?? '',
                    'author' => $p[1] ?? '',
                    'time_ago' => $p[2] ?? '',
                    'message' => $p[3] ?? '',
                    'date' => $p[4] ?? '',
                ];
            }
        } catch (\Throwable $e) {}

        // Read entries
        $items = scandir($targetDir);
        $folders = [];
        $files = [];
        $readmeContent = null;

        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item === '.git' || $item === '.pgm_owner') continue;

            $full = $targetDir . '/' . $item;
            $rel = ltrim(($subpath ? ($subpath . '/' . $item) : $item), '/');
            $isDir = is_dir($full);

            // Last commit for this item
            $commitInfo = null;
            try {
                $itemLog = trim($this->runGit($repoPath, ['log', '-1', '--format=%h|%an|%ar|%s', '--', $rel]));
                if ($itemLog) {
                    $parts = explode('|', $itemLog, 4);
                    $commitInfo = [
                        'hash' => $parts[0] ?? '',
                        'author' => $parts[1] ?? '',
                        'time_ago' => $parts[2] ?? '',
                        'message' => $parts[3] ?? '',
                    ];
                }
            } catch (\Throwable $e) {}

            $entry = [
                'name' => $item,
                'path' => $rel,
                'type' => $isDir ? 'dir' : 'file',
                'size' => $isDir ? null : filesize($full),
                'commit' => $commitInfo,
                'modified_at' => date('Y-m-d H:i:s', filemtime($full)),
            ];

            if ($isDir) {
                $folders[] = $entry;
            } else {
                $files[] = $entry;
                if (strtolower($item) === 'readme.md') {
                    $readmeContent = @file_get_contents($full);
                }
            }
        }

        // Sort alphabetically
        usort($folders, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        usort($files, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        $parentPath = null;
        if ($subpath !== '') {
            $parts = explode('/', $subpath);
            array_pop($parts);
            $parentPath = implode('/', $parts);
        }

        return response()->json([
            'repo' => $repo,
            'branch' => $branch,
            'path' => $subpath,
            'parent_path' => $parentPath,
            'last_commit' => $lastRepoCommit,
            'entries' => array_merge($folders, $files),
            'readme' => $readmeContent,
        ]);
    }

    public function blob(Request $r, string $repo)
    {
        $repoPath = $this->resolveRepoPath($repo);
        $subpath = trim((string)$r->query('path', ''), '/');
        if (empty($subpath)) {
            abort(400, 'File path is required.');
        }

        $fullPath = $this->safePath($repoPath, $subpath);
        if (!is_file($fullPath)) {
            abort(404, 'File not found.');
        }

        $size = filesize($fullPath);
        $mime = mime_content_type($fullPath) ?: 'text/plain';
        $isBinary = false;

        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $textExtensions = [
            'txt', 'md', 'sql', 'pgsql', 'py', 'js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx',
            'json', 'json5', 'env', 'yml', 'yaml', 'ini', 'conf', 'cfg', 'sh', 'bash',
            'zsh', 'css', 'scss', 'html', 'htm', 'xml', 'svg', 'csv', 'tsv', 'php',
            'c', 'h', 'cpp', 'hpp', 'rs', 'go', 'java', 'properties', 'lock', 'toml',
            'dockerfile', 'gitignore', 'gitattributes', 'editorconfig'
        ];

        if (in_array($ext, $textExtensions) || in_array(strtolower(basename($fullPath)), ['.env', '.gitignore', 'dockerfile', 'makefile', 'procfile'])) {
            $isBinary = false;
        } elseif (str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/') || str_contains($mime, 'octet-stream') || str_contains($mime, 'pdf') || str_contains($mime, 'zip') || str_contains($mime, 'tar') || str_contains($mime, 'gz')) {
            $isBinary = true;
        } else {
            $head = @file_get_contents($fullPath, false, null, 0, 8192);
            if ($head !== false && str_contains($head, "\0")) {
                $isBinary = true;
            }
        }

        $content = null;
        $lines = 0;
        if (!$isBinary) {
            // Read up to 4MB for editor/viewer
            if ($size <= 4 * 1024 * 1024) {
                $content = @file_get_contents($fullPath) ?: '';
                $lines = substr_count($content, "\n") + (strlen($content) > 0 ? 1 : 0);
            }
        }

        $commitInfo = null;
        try {
            $itemLog = trim($this->runGit($repoPath, ['log', '-1', '--format=%h|%an|%ar|%s|%aI', '--', $subpath]));
            if ($itemLog) {
                $parts = explode('|', $itemLog, 5);
                $commitInfo = [
                    'hash' => $parts[0] ?? '',
                    'author' => $parts[1] ?? '',
                    'time_ago' => $parts[2] ?? '',
                    'message' => $parts[3] ?? '',
                    'date' => $parts[4] ?? '',
                ];
            }
        } catch (\Throwable $e) {}

        return response()->json([
            'repo' => $repo,
            'name' => basename($fullPath),
            'path' => $subpath,
            'size' => $size,
            'lines' => $lines,
            'mime' => $mime,
            'is_binary' => $isBinary,
            'content' => $content,
            'commit' => $commitInfo,
        ]);
    }

    public function raw(Request $r, string $repo)
    {
        $repoPath = $this->resolveRepoPath($repo);
        $subpath = trim((string)$r->query('path', ''), '/');
        $fullPath = $this->safePath($repoPath, $subpath);

        if (!is_file($fullPath)) {
            abort(404, 'File not found.');
        }

        $filename = basename($fullPath);
        $mime = mime_content_type($fullPath) ?: 'application/octet-stream';
        $download = $r->boolean('download', false);

        $headers = [
            'Content-Type' => $mime,
            'Content-Length' => filesize($fullPath),
        ];
        if ($download) {
            $headers['Content-Disposition'] = 'attachment; filename="' . $filename . '"';
        } else {
            $headers['Content-Disposition'] = 'inline; filename="' . $filename . '"';
        }

        return response()->file($fullPath, $headers);
    }

    public function zip(Request $r, string $repo)
    {
        $repoPath = $this->resolveRepoPath($repo);
        $branch = $r->query('branch', 'HEAD');

        $tmpZip = tempnam(sys_get_temp_dir(), 'repo_zip_');
        try {
            $this->runGit($repoPath, ['archive', '--format=zip', "--prefix={$repo}/", $branch, '-o', $tmpZip]);
        } catch (\Throwable $e) {
            @unlink($tmpZip);
            return response()->json(['message' => 'Failed to create zip: ' . $e->getMessage()], 500);
        }

        return response()->download($tmpZip, "{$repo}.zip")->deleteFileAfterSend(true);
    }

    protected function sanitizeUploadRelPath(string $relGiven): ?string
    {
        $relGiven = trim(str_replace('\\', '/', $relGiven), '/');
        $rawParts = explode('/', $relGiven);

        // Reject traversal or .git internals instead of stripping the segment
        if (in_array('..', $rawParts, true) || in_array('.git', $rawParts, true)) {
            return null;
        }

        $parts = array_values(array_filter($rawParts, function ($p) {
            return $p !== '' && $p !== '.';
        }));

        return empty($parts) ? null : implode('/', $parts);
    }

    /**
     * Ekstrak arsip ZIP dengan aman ke dalam repositori (mencegah Zip Slip, symlink escape, dan file sampah OS).
     */
    protected function extractZipArchive(
        string $repoPath,
        string $zipFullPath,
        string $targetSubpath = '',
        bool $stripRootFolder = false
    ): array {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Ekstensi PHP ZipArchive tidak aktif di server.');
        }

        $zip = new \ZipArchive();
        $openRes = $zip->open($zipFullPath);
        if ($openRes !== true) {
            throw new \RuntimeException("Gagal membuka file ZIP (kode error: {$openRes}). Pastikan file adalah arsip ZIP yang valid.");
        }

        @set_time_limit(0);
        $targetDir = $this->safePath($repoPath, $targetSubpath);
        $realRepo = realpath($repoPath) ?: $repoPath;

        $entries = [];
        $skipped = 0;
        $totalFiles = 0;
        $totalBytes = 0;
        $maxFiles = 200000;
        $freeDisk = @disk_free_space($repoPath);
        $reserveBytes = 256 * 1024 * 1024; // Keep at least 256 MB free on disk
        $maxTotalBytes = ($freeDisk !== false && $freeDisk > $reserveBytes)
            ? (int)($freeDisk - $reserveBytes)
            : (50 * 1024 * 1024 * 1024); // Fallback 50 GB if disk_free_space unavailable

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $rawName = (string)$zip->getNameIndex($i);
                $norm = str_replace('\\', '/', $rawName);

                // Directory entries are created automatically when writing files
                if ($norm === '' || str_ends_with($norm, '/')) {
                    continue;
                }

                // Reject absolute paths or Windows drive prefixes
                if (str_starts_with($norm, '/') || preg_match('/^[a-zA-Z]:\//', $norm)) {
                    $skipped++;
                    continue;
                }

                $rawParts = explode('/', trim($norm, '/'));

                // Silently ignore macOS archive metadata
                if (($rawParts[0] ?? '') === '__MACOSX' || end($rawParts) === '.DS_Store') {
                    continue;
                }

                // Reject traversal, .git internals, and owner metadata
                if (
                    in_array('..', $rawParts, true)
                    || in_array('.git', $rawParts, true)
                    || ($rawParts[0] ?? '') === '.pgm_owner'
                ) {
                    $skipped++;
                    continue;
                }

                // Skip symlinks stored inside the zip archive
                $stat = $zip->statIndex($i);
                if (is_array($stat) && isset($stat['external_attributes'])) {
                    $unixMode = ($stat['external_attributes'] >> 16) & 0xF000;
                    if ($unixMode === 0xA000) {
                        $skipped++;
                        continue;
                    }
                }

                $cleanParts = array_values(array_filter($rawParts, fn($p) => $p !== '' && $p !== '.'));
                if (empty($cleanParts)) {
                    continue;
                }

                $totalFiles++;
                $totalBytes += is_array($stat) ? (int)($stat['size'] ?? 0) : 0;
                if ($totalFiles > $maxFiles) {
                    throw new \RuntimeException("Isi arsip ZIP melebihi batas jumlah file ({$maxFiles} file).");
                }
                if ($totalBytes > $maxTotalBytes) {
                    $availGb = round($maxTotalBytes / (1024 * 1024 * 1024), 2);
                    throw new \RuntimeException("Total ukuran ekstrak ZIP melebihi sisa ruang disk yang aman ({$availGb} GB tersedia).");
                }

                $entries[] = [
                    'index' => $i,
                    'raw_name' => $rawName,
                    'parts' => $cleanParts,
                ];
            }

            if (empty($entries)) {
                throw new \RuntimeException('Arsip ZIP kosong atau tidak memiliki file valid untuk diekstrak.');
            }

            $strippedRoot = null;
            if ($stripRootFolder) {
                $firstRoot = $entries[0]['parts'][0];
                $allShareRoot = count($entries[0]['parts']) >= 2;
                if ($allShareRoot) {
                    foreach ($entries as $entry) {
                        if (count($entry['parts']) < 2 || $entry['parts'][0] !== $firstRoot) {
                            $allShareRoot = false;
                            break;
                        }
                    }
                }
                if ($allShareRoot) {
                    $strippedRoot = $firstRoot;
                    foreach ($entries as &$entry) {
                        array_shift($entry['parts']);
                    }
                    unset($entry);
                }
            }

            if (!is_dir($targetDir)) {
                File::makeDirectory($targetDir, 0775, true, true);
            }

            $extractedFiles = [];
            foreach ($entries as $entry) {
                $relInTarget = implode('/', $entry['parts']);
                $fullRel = ltrim(($targetSubpath !== '' ? ($targetSubpath . '/' . $relInTarget) : $relInTarget), '/');
                $destFile = $repoPath . '/' . $fullRel;
                $destDir = dirname($destFile);

                if (!is_dir($destDir)) {
                    File::makeDirectory($destDir, 0775, true, true);
                }

                $realDestDir = realpath($destDir);
                if ($realDestDir === false || !str_starts_with($realDestDir, $realRepo)) {
                    $skipped++;
                    continue;
                }

                $in = $zip->getStream($entry['raw_name']);
                if ($in === false) {
                    $skipped++;
                    continue;
                }

                $out = fopen($destFile, 'wb');
                if ($out === false) {
                    fclose($in);
                    throw new \RuntimeException("Gagal menulis file hasil ekstraksi: {$fullRel}");
                }

                while (!feof($in)) {
                    $chunk = fread($in, 65536);
                    if ($chunk === false) {
                        break;
                    }
                    if ($chunk !== '') {
                        fwrite($out, $chunk);
                    }
                }
                fclose($in);
                fclose($out);

                $extractedFiles[] = $fullRel;
            }

            if (empty($extractedFiles)) {
                throw new \RuntimeException('Tidak ada file valid yang berhasil diekstrak dari arsip ZIP.');
            }

            return [
                'files' => $extractedFiles,
                'skipped' => $skipped,
                'stripped_root' => $strippedRoot,
            ];
        } finally {
            $zip->close();
        }
    }

    protected function finalizeUpload(
        string $repo,
        string $repoPath,
        array $savedFiles,
        string $commitMsg,
        string $userEmail,
        bool $deferCommit,
        array $extraMeta = []
    ) {
        @set_time_limit(0);
        try {
            foreach (array_chunk($savedFiles, 200) as $chunk) {
                $this->runGit($repoPath, array_merge(['add', '--'], $chunk), $userEmail, 3600);
            }
        } catch (\Throwable $e) {}

        $filesCount = count($savedFiles);
        $filesPreview = array_slice($savedFiles, 0, 200);

        if ($deferCommit) {
            return response()->json(array_merge([
                'message' => 'Batch uploaded and staged.',
                'files' => $filesPreview,
                'files_count' => $filesCount,
                'deferred' => true,
            ], $extraMeta));
        }

        try {
            $this->runGit($repoPath, ['commit', '-m', $commitMsg], $userEmail, 3600);
        } catch (\Throwable $e) {
            // Commit might fail if nothing changed
        }

        Audit::log('repository.upload', "{$repo}: " . implode(', ', array_slice($savedFiles, 0, 10)) . ($filesCount > 10 ? " (+{$filesCount} total)" : ''));
        $this->triggerAutoDeploy($repo);

        $extractedDisplayCount = (int)($extraMeta['extracted_count'] ?? $filesCount);
        $defaultMsg = !empty($extraMeta['extracted'])
            ? "Berhasil mengunggah dan mengekstrak {$extractedDisplayCount} file ke repository" . (!empty($extraMeta['kept_zip']) ? ' (file ZIP disimpan).' : '.')
            : 'Files and folders uploaded and committed successfully.';

        return response()->json(array_merge([
            'message' => $extraMeta['message'] ?? $defaultMsg,
            'files' => $filesPreview,
            'files_count' => $filesCount,
        ], $extraMeta));
    }

    public function upload(Request $r, string $repo)
    {
        @set_time_limit(0);
        $repoPath = $this->resolveRepoPath($repo, true);
        $subpath = trim((string)$r->input('path', ''), '/');
        $targetDir = $this->safePath($repoPath, $subpath);

        if (!is_dir($targetDir)) {
            File::makeDirectory($targetDir, 0775, true, true);
        }

        $files = $r->file('files');
        if (!$files) {
            $single = $r->file('file');
            if ($single) {
                $files = [$single];
            }
        }

        if (empty($files) || !is_array($files)) {
            return response()->json(['message' => 'No files uploaded.'], 422);
        }

        // Support folder upload with preserved relative paths
        $relativePaths = $r->input('relative_paths');
        if (is_string($relativePaths)) {
            $relativePaths = json_decode($relativePaths, true) ?: [];
        }
        if (!is_array($relativePaths)) {
            $relativePaths = [];
        }

        $deferCommit = filter_var($r->input('defer_commit', false), FILTER_VALIDATE_BOOLEAN);
        $extractZip = filter_var($r->input('extract_zip', false), FILTER_VALIDATE_BOOLEAN);
        $keepZip = filter_var($r->input('keep_zip', false), FILTER_VALIDATE_BOOLEAN);
        $stripRootFolder = filter_var($r->input('strip_root_folder', false), FILTER_VALIDATE_BOOLEAN);

        $rawCommitMsg = trim((string)$r->input('commit_message', ''));
        $hasCustomCommitMsg = $rawCommitMsg !== '';
        $commitMsg = $rawCommitMsg;
        if (!$hasCustomCommitMsg) {
            $count = count($files);
            $commitMsg = $count === 1 ? 'Add file via upload' : "Add {$count} files via upload";
        }

        $userEmail = $r->user()?->email ?? 'admin@localhost';
        $totalChunks = (int)$r->input('total_chunks', 1);

        // Handle chunked upload for large individual files (e.g. large .zip or assets)
        if ($totalChunks > 1) {
            $chunkIndex = (int)$r->input('chunk_index', 0);
            $uploadId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$r->input('upload_id', ''));
            $chunkFile = $files[0] ?? null;

            if ($uploadId === '' || $chunkIndex < 0 || $chunkIndex >= $totalChunks) {
                return response()->json(['message' => 'Invalid chunk metadata.'], 422);
            }
            if (!$chunkFile || !$chunkFile->isValid()) {
                $err = $chunkFile ? $chunkFile->getErrorMessage() : 'Missing chunk';
                return response()->json(['message' => 'Chunk upload failed: ' . $err], 422);
            }

            $relGiven = (string)($relativePaths[0] ?? $r->input('relative_path', $chunkFile->getClientOriginalName()));
            $safeRelPath = $this->sanitizeUploadRelPath($relGiven);
            if ($safeRelPath === null) {
                return response()->json(['message' => 'Invalid relative file path.'], 422);
            }

            $chunkDir = storage_path('app/upload_chunks/' . $uploadId);
            if (!is_dir($chunkDir)) {
                @mkdir($chunkDir, 0775, true);
            }
            if (!is_dir($chunkDir)) {
                return response()->json(['message' => 'Failed to create upload chunk directory.'], 500);
            }
            $chunkFile->move($chunkDir, 'part_' . $chunkIndex);

            if ($chunkIndex < $totalChunks - 1) {
                return response()->json([
                    'message' => 'Chunk received.',
                    'chunk_index' => $chunkIndex,
                    'total_chunks' => $totalChunks,
                    'completed' => false,
                ]);
            }

            $fullRel = ltrim(($subpath ? ($subpath . '/' . $safeRelPath) : $safeRelPath), '/');
            $isZipFile = strtolower(pathinfo($safeRelPath, PATHINFO_EXTENSION)) === 'zip';
            $shouldExtract = $extractZip && $isZipFile;
            $assembledTemp = $chunkDir . '/assembled.bin';

            $out = fopen($assembledTemp, 'wb');
            if ($out === false) {
                File::deleteDirectory($chunkDir);
                return response()->json(['message' => 'Failed to assemble uploaded chunks.'], 500);
            }

            for ($i = 0; $i < $totalChunks; $i++) {
                $partPath = $chunkDir . '/part_' . $i;
                if (!is_file($partPath)) {
                    fclose($out);
                    File::deleteDirectory($chunkDir);
                    return response()->json(['message' => "Missing upload chunk {$i}."], 422);
                }
                $in = fopen($partPath, 'rb');
                if ($in !== false) {
                    $copied = stream_copy_to_stream($in, $out);
                    fclose($in);
                    if ($copied === false) {
                        fclose($out);
                        File::deleteDirectory($chunkDir);
                        return response()->json(['message' => "Failed writing chunk {$i} (cek ruang disk server)."], 507);
                    }
                    @unlink($partPath);
                }
            }
            fclose($out);

            if ($shouldExtract) {
                $zipParent = dirname($fullRel);
                $extractTargetSub = ($zipParent === '.' || $zipParent === '') ? '' : trim($zipParent, '/');

                try {
                    $extractRes = $this->extractZipArchive($repoPath, $assembledTemp, $extractTargetSub, $stripRootFolder);
                } catch (\Throwable $e) {
                    File::deleteDirectory($chunkDir);
                    return response()->json(['message' => 'Gagal mengekstrak ZIP: ' . $e->getMessage()], 422);
                }

                $savedFiles = $extractRes['files'];
                if ($keepZip) {
                    $destFile = $repoPath . '/' . $fullRel;
                    $destDir = dirname($destFile);
                    if (!is_dir($destDir)) {
                        File::makeDirectory($destDir, 0775, true, true);
                    }
                    if (!@rename($assembledTemp, $destFile)) {
                        @copy($assembledTemp, $destFile);
                    }
                    $savedFiles[] = $fullRel;
                }
                File::deleteDirectory($chunkDir);

                $extractedCount = count($extractRes['files']);
                if (!$hasCustomCommitMsg) {
                    $commitMsg = 'Extract ' . basename($safeRelPath) . " ({$extractedCount} files)";
                }

                return $this->finalizeUpload($repo, $repoPath, $savedFiles, $commitMsg, $userEmail, $deferCommit, [
                    'extracted' => true,
                    'extracted_count' => $extractedCount,
                    'stripped_root' => $extractRes['stripped_root'],
                    'kept_zip' => $keepZip,
                ]);
            }

            $destFile = $repoPath . '/' . $fullRel;
            $destDir = dirname($destFile);
            if (!is_dir($destDir)) {
                File::makeDirectory($destDir, 0775, true, true);
            }
            if (!@rename($assembledTemp, $destFile)) {
                if (!@copy($assembledTemp, $destFile)) {
                    File::deleteDirectory($chunkDir);
                    return response()->json(['message' => 'Failed to create destination file.'], 500);
                }
            }
            File::deleteDirectory($chunkDir);

            return $this->finalizeUpload($repo, $repoPath, [$fullRel], $commitMsg, $userEmail, $deferCommit);
        }

        $savedFiles = [];
        $uploadErrors = [];
        $extractedCount = 0;

        foreach ($files as $idx => $file) {
            if (!$file->isValid()) {
                $uploadErrors[] = $file->getClientOriginalName() . ': ' . $file->getErrorMessage();
                continue;
            }

            $relGiven = (string)($relativePaths[$idx] ?? $file->getClientOriginalName());
            $safeRelPath = $this->sanitizeUploadRelPath($relGiven);
            if ($safeRelPath === null) continue;

            $fullRel = ltrim(($subpath ? ($subpath . '/' . $safeRelPath) : $safeRelPath), '/');
            $isZipFile = strtolower(pathinfo($safeRelPath, PATHINFO_EXTENSION)) === 'zip';

            if ($extractZip && $isZipFile) {
                $zipParent = dirname($fullRel);
                $extractTargetSub = ($zipParent === '.' || $zipParent === '') ? '' : trim($zipParent, '/');

                try {
                    $realUploaded = $file->getRealPath();
                    if (!$realUploaded || !is_file($realUploaded)) {
                        throw new \RuntimeException('File sementara ZIP tidak ditemukan.');
                    }
                    $extractRes = $this->extractZipArchive($repoPath, $realUploaded, $extractTargetSub, $stripRootFolder);
                    $savedFiles = array_merge($savedFiles, $extractRes['files']);
                    $extractedCount += count($extractRes['files']);

                    if ($keepZip) {
                        $destFile = $repoPath . '/' . $fullRel;
                        $destDir = dirname($destFile);
                        if (!is_dir($destDir)) {
                            File::makeDirectory($destDir, 0775, true, true);
                        }
                        $file->move($destDir, basename($destFile));
                        $savedFiles[] = $fullRel;
                    }
                } catch (\Throwable $e) {
                    $uploadErrors[] = $file->getClientOriginalName() . ': ' . $e->getMessage();
                }
                continue;
            }

            $destFile = $repoPath . '/' . $fullRel;
            $destDir = dirname($destFile);

            if (!is_dir($destDir)) {
                File::makeDirectory($destDir, 0775, true, true);
            }

            $file->move($destDir, basename($destFile));
            $savedFiles[] = $fullRel;
        }

        if (empty($savedFiles)) {
            $detail = !empty($uploadErrors) ? (' (' . implode('; ', array_slice($uploadErrors, 0, 3)) . ')') : '';
            return response()->json(['message' => 'No valid files were saved.' . $detail], 422);
        }

        $extraMeta = [];
        if ($extractedCount > 0) {
            $extraMeta = [
                'extracted' => true,
                'extracted_count' => $extractedCount,
                'kept_zip' => $keepZip,
            ];
            if (!$hasCustomCommitMsg) {
                $commitMsg = "Extract uploaded ZIP ({$extractedCount} files)";
            }
        }

        return $this->finalizeUpload($repo, $repoPath, $savedFiles, $commitMsg, $userEmail, $deferCommit, $extraMeta);
    }

    /**
     * Ekstrak file .zip yang sudah berada di dalam repository.
     */
    public function extractZip(Request $r, string $repo)
    {
        @set_time_limit(0);
        $d = $r->validate([
            'path' => 'required|string',
            'target_path' => 'nullable|string',
            'delete_zip' => 'nullable|boolean',
            'strip_root_folder' => 'nullable|boolean',
            'commit_message' => 'nullable|string|max:255',
        ]);

        $repoPath = $this->resolveRepoPath($repo, true);
        $zipRel = trim((string)$d['path'], '/');
        $zipFullPath = $this->safePath($repoPath, $zipRel);

        if (!is_file($zipFullPath)) {
            return response()->json(['message' => "File ZIP '{$zipRel}' tidak ditemukan."], 404);
        }

        $targetSub = array_key_exists('target_path', $d) && $d['target_path'] !== null
            ? trim((string)$d['target_path'], '/')
            : (dirname($zipRel) === '.' ? '' : trim(dirname($zipRel), '/'));

        $this->safePath($repoPath, $targetSub);

        $deleteZip = array_key_exists('delete_zip', $d) ? (bool)$d['delete_zip'] : true;
        $stripRoot = !empty($d['strip_root_folder']);

        try {
            $result = $this->extractZipArchive($repoPath, $zipFullPath, $targetSub, $stripRoot);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Gagal mengekstrak ZIP: ' . $e->getMessage()], 422);
        }

        $userEmail = $r->user()?->email ?? 'admin@localhost';
        $zipName = basename($zipRel);
        $extractedCount = count($result['files']);
        $commitMsg = trim((string)($d['commit_message'] ?? ''));
        if ($commitMsg === '') {
            $commitMsg = "Extract {$zipName} ({$extractedCount} files)";
        }

        if ($deleteZip) {
            try {
                $this->runGit($repoPath, ['rm', '-f', '--ignore-unmatch', '--', $zipRel], $userEmail);
            } catch (\Throwable $e) {}
            if (file_exists($zipFullPath)) {
                @unlink($zipFullPath);
            }
        }

        try {
            foreach (array_chunk($result['files'], 200) as $chunk) {
                $this->runGit($repoPath, array_merge(['add', '--'], $chunk), $userEmail, 3600);
            }
            $this->runGit($repoPath, ['commit', '-m', $commitMsg], $userEmail, 3600);
        } catch (\Throwable $e) {
            // Commit might fail if nothing changed
        }

        Audit::log('repository.extract_zip', "{$repo}/{$zipRel} -> " . ($targetSub !== '' ? $targetSub : '/') . " ({$extractedCount} files)");
        $this->triggerAutoDeploy($repo);

        return response()->json([
            'message' => "Berhasil mengekstrak {$extractedCount} file dari '{$zipName}'" . ($deleteZip ? ' dan menghapus file ZIP.' : '.'),
            'extracted_count' => $extractedCount,
            'files' => array_slice($result['files'], 0, 200),
            'target_path' => $targetSub,
            'deleted_zip' => $deleteZip,
            'stripped_root' => $result['stripped_root'],
            'skipped' => $result['skipped'],
        ]);
    }

    public function saveFile(Request $r, string $repo)
    {
        $d = $r->validate([
            'path' => 'required|string',
            'content' => 'nullable|string',
            'new_path' => 'nullable|string',
            'commit_message' => 'nullable|string|max:255',
        ]);

        $repoPath = $this->resolveRepoPath($repo, true);
        $subpath = trim($d['path'], '/');
        $fullPath = $this->safePath($repoPath, $subpath);
        $content = $d['content'] ?? '';

        $newSub = !empty($d['new_path']) ? trim($d['new_path'], '/') : null;
        $isRenaming = ($newSub && $newSub !== $subpath);

        $targetSub = $isRenaming ? $newSub : $subpath;
        $targetFullPath = $isRenaming ? $this->safePath($repoPath, $targetSub) : $fullPath;

        $dir = dirname($targetFullPath);
        if (!is_dir($dir)) {
            File::makeDirectory($dir, 0775, true, true);
        }

        $isNew = !file_exists($fullPath);
        file_put_contents($targetFullPath, $content);

        $filename = basename($targetFullPath);
        $commitMsg = trim((string)($d['commit_message'] ?? ''));
        if (empty($commitMsg)) {
            if ($isRenaming) {
                $commitMsg = "Rename " . basename($fullPath) . " to {$filename} and update";
            } else {
                $commitMsg = $isNew ? "Create {$filename}" : "Update {$filename}";
            }
        }

        $userEmail = $r->user()?->email ?? 'admin@localhost';
        try {
            if ($isRenaming && file_exists($fullPath)) {
                try {
                    $this->runGit($repoPath, ['rm', '-f', $subpath], $userEmail);
                } catch (\Throwable $e) {
                    @unlink($fullPath);
                }
            }
            $this->runGit($repoPath, ['add', $targetSub], $userEmail);
            $this->runGit($repoPath, ['commit', '-m', $commitMsg], $userEmail);
        } catch (\Throwable $e) {
            // Commit might fail if no changes
        }

        Audit::log($isNew ? 'repository.file_create' : 'repository.file_edit', "{$repo}/{$targetSub}");
        $this->triggerAutoDeploy($repo);
        return response()->json([
            'message' => 'File berhasil disimpan dan dicatat dalam commit.',
            'path' => $targetSub,
        ]);
    }

    public function createFolder(Request $r, string $repo)
    {
        $path = $r->input('path') ?? $r->query('path');
        if (empty($path)) {
            return response()->json(['message' => 'Path folder diperlukan.'], 422);
        }

        $repoPath = $this->resolveRepoPath($repo, true);
        $subpath = trim((string)$path, '/');
        $fullPath = $this->safePath($repoPath, $subpath);

        if (file_exists($fullPath)) {
            return response()->json(['message' => "Folder atau file '{$subpath}' sudah ada."], 422);
        }

        File::makeDirectory($fullPath, 0775, true, true);
        file_put_contents($fullPath . '/.gitkeep', '');

        $folderName = basename($fullPath);
        $commitMsg = trim((string)($r->input('commit_message') ?? $r->query('commit_message') ?? "Create folder {$folderName}"));

        $userEmail = $r->user()?->email ?? 'admin@localhost';
        $relKeep = ltrim(($subpath ? ($subpath . '/.gitkeep') : '.gitkeep'), '/');
        try {
            $this->runGit($repoPath, ['add', $relKeep], $userEmail);
            $this->runGit($repoPath, ['commit', '-m', $commitMsg], $userEmail);
        } catch (\Throwable $e) {}

        Audit::log('repository.create_folder', "{$repo}/{$subpath}");
        return response()->json([
            'message' => "Folder '{$subpath}' berhasil dibuat.",
            'path' => $subpath,
        ]);
    }

    public function renameFile(Request $r, string $repo)
    {
        $oldPath = $r->input('old_path') ?? $r->query('old_path');
        $newPath = $r->input('new_path') ?? $r->query('new_path');
        if (empty($oldPath) || empty($newPath)) {
            return response()->json(['message' => 'Path lama dan path baru diperlukan.'], 422);
        }

        $repoPath = $this->resolveRepoPath($repo, true);
        $oldSub = trim((string)$oldPath, '/');
        $newSub = trim((string)$newPath, '/');

        $oldFull = $this->safePath($repoPath, $oldSub);
        $newFull = $this->safePath($repoPath, $newSub);

        if (!file_exists($oldFull)) {
            return response()->json(['message' => "File atau folder '{$oldSub}' tidak ditemukan."], 404);
        }
        if (file_exists($newFull)) {
            return response()->json(['message' => "Tujuan '{$newSub}' sudah ada."], 422);
        }

        $newDir = dirname($newFull);
        if (!is_dir($newDir)) {
            File::makeDirectory($newDir, 0775, true, true);
        }

        $commitMsg = trim((string)($r->input('commit_message') ?? $r->query('commit_message') ?? "Rename {$oldSub} to {$newSub}"));
        $userEmail = $r->user()?->email ?? 'admin@localhost';

        try {
            $this->runGit($repoPath, ['mv', $oldSub, $newSub], $userEmail);
            $this->runGit($repoPath, ['commit', '-m', $commitMsg], $userEmail);
        } catch (\Throwable $e) {
            rename($oldFull, $newFull);
            try {
                $this->runGit($repoPath, ['add', '-A'], $userEmail);
                $this->runGit($repoPath, ['commit', '-m', $commitMsg], $userEmail);
            } catch (\Throwable $e2) {}
        }

        Audit::log('repository.rename', "{$repo}: {$oldSub} -> {$newSub}");
        $this->triggerAutoDeploy($repo);

        return response()->json([
            'message' => "Berhasil mengubah '{$oldSub}' menjadi '{$newSub}'.",
            'old_path' => $oldSub,
            'new_path' => $newSub,
        ]);
    }

    public function deleteFile(Request $r, string $repo)
    {
        $path = $r->input('path') ?? $r->query('path');
        if (empty($path)) {
            return response()->json(['message' => 'Path file atau folder yang akan dihapus diperlukan.'], 422);
        }

        $repoPath = $this->resolveRepoPath($repo, true);
        $subpath = trim((string)$path, '/');
        $fullPath = $this->safePath($repoPath, $subpath);

        if (!file_exists($fullPath)) {
            return response()->json(['message' => "File atau folder '{$subpath}' tidak ditemukan."], 404);
        }

        $isDir = is_dir($fullPath);
        $name = basename($fullPath);
        $commitMsg = trim((string)($r->input('commit_message') ?? $r->query('commit_message') ?? ''));
        if (empty($commitMsg)) {
            $commitMsg = $isDir ? "Delete folder {$name}" : "Delete {$name}";
        }

        $userEmail = $r->user()?->email ?? 'admin@localhost';
        try {
            $gitArgs = $isDir ? ['rm', '-rf', $subpath] : ['rm', '-f', $subpath];
            $this->runGit($repoPath, $gitArgs, $userEmail);
            $this->runGit($repoPath, ['commit', '-m', $commitMsg], $userEmail);
        } catch (\Throwable $e) {
            if ($isDir) {
                File::deleteDirectory($fullPath);
            } else {
                @unlink($fullPath);
            }
            try {
                $this->runGit($repoPath, ['add', '-A'], $userEmail);
                $this->runGit($repoPath, ['commit', '-m', $commitMsg], $userEmail);
            } catch (\Throwable $e2) {}
        }

        Audit::log($isDir ? 'repository.dir_delete' : 'repository.file_delete', "{$repo}/{$subpath}");
        $this->triggerAutoDeploy($repo);
        return response()->json([
            'message' => ($isDir ? "Folder" : "File") . " '{$name}' berhasil dihapus.",
            'path' => $subpath,
        ]);
    }

    public function commits(Request $r, string $repo)
    {
        $repoPath = $this->resolveRepoPath($repo);
        $subpath = trim((string)$r->query('path', ''), '/');

        $args = ['log', '-n', '50', '--format=%H|%h|%an|%ae|%ar|%s|%aI'];
        if ($subpath) {
            $this->safePath($repoPath, $subpath);
            $args[] = '--';
            $args[] = $subpath;
        }

        $commits = [];
        try {
            $out = trim($this->runGit($repoPath, $args));
            if ($out) {
                $lines = explode("\n", $out);
                foreach ($lines as $line) {
                    $p = explode('|', trim($line), 7);
                    if (count($p) >= 6) {
                        $commits[] = [
                            'hash' => $p[0],
                            'short_hash' => $p[1],
                            'author' => $p[2],
                            'email' => $p[3],
                            'time_ago' => $p[4],
                            'message' => $p[5],
                            'date' => $p[6] ?? '',
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {}

        return response()->json($commits);
    }

    public function sqlScripts(Request $r, string $repo)
    {
        $repoPath = $this->resolveRepoPath($repo);
        $scripts = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($repoPath, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), ['sql', 'pgsql'])) {
                $sub = ltrim(substr($file->getPathname(), strlen($repoPath)), '/');
                if (str_starts_with($sub, '.git')) continue;

                $scripts[] = [
                    'name' => $file->getFilename(),
                    'path' => $sub,
                    'size' => $file->getSize(),
                ];
            }
        }

        usort($scripts, fn($a, $b) => strcasecmp($a['path'], $b['path']));
        return response()->json($scripts);
    }

    /**
     * Deteksi otomatis skema database yang diminta program di dalam repository.
     * Contoh: file .sql, atau SQL inline di main.py (gaya Smartroom).
     */
    public function schemaPreview(Request $r, string $repo)
    {
        $this->resolveRepoPath($repo);

        try {
            $preview = (new RepoSchemaInspector())->preview($repo);
            return response()->json($preview);
        } catch (\Throwable $e) {
            return response()->json([
                'repo' => $repo,
                'sources' => [],
                'tables' => [],
                'has_schema' => false,
                'message' => 'Gagal memindai skema repository: ' . $e->getMessage(),
            ]);
        }
    }

    protected function triggerAutoDeploy(string $repo): void
    {
        try {
            $projects = \Illuminate\Support\Facades\DB::table('projects')
                ->where('repository', $repo)
                ->where('auto_deploy', true)
                ->get();
            foreach ($projects as $p) {
                app(\App\Services\DeploymentService::class)->deploy($p->id);
            }
        } catch (\Throwable $e) {}
    }

    /**
     * Inisiasi dan buat database baru otomatis khusus untuk repository ini.
     */
    public function initDatabase(Request $r, string $repo, ProvisioningService $svc)
    {
        $repoPath = $this->resolveRepoPath($repo, true);
        $user = $r->user();
        if ($user && $user->role === 'user') {
            return response()->json(['message' => 'Role Operator tidak diizinkan membuat database.'], 403);
        }

        // Check if repo already has an active project
        $existing = DB::table('projects')
            ->join('project_databases as d', 'd.project_id', '=', 'projects.id')
            ->where('projects.repository', $repo)
            ->where('projects.status', 'active')
            ->select('projects.id', 'projects.name', 'projects.slug', 'd.db_name')
            ->first();

        if ($existing) {
            return response()->json([
                'message' => "Repository '{$repo}' sudah terhubung ke proyek database '{$existing->name}' ({$existing->db_name}).",
                'project' => $existing,
            ], 409);
        }

        $defaultSlug = Str::slug($repo) ?: 'repo';
        if (strlen($defaultSlug) < 3) $defaultSlug .= '-db';
        $defaultDbName = preg_replace('/[^a-z0-9_]/', '_', strtolower($repo)) . '_db';
        $defaultDbName = ltrim($defaultDbName, '0123456789_') ?: 'db_' . $defaultSlug;
        $defaultDbName = substr($defaultDbName, 0, 30);
        $defaultDbUser = substr(preg_replace('/[^a-z0-9_]/', '_', strtolower($repo)) . '_user', 0, 30);
        $defaultDbUser = ltrim($defaultDbUser, '0123456789_') ?: 'u_' . $defaultSlug;

        $d = $r->validate([
            'name' => 'nullable|string|max:100',
            'slug' => 'nullable|string|regex:/^[a-z][a-z0-9-]{2,40}$/|unique:projects,slug',
            'db_name' => 'nullable|string|regex:/^[a-z][a-z0-9_]{2,40}$/',
            'db_user' => 'nullable|string|regex:/^[a-z][a-z0-9_]{2,40}$/',
            'description' => 'nullable|string|max:500',
            'template_id' => 'nullable|integer|exists:database_templates,id',
            'init_sql_path' => 'nullable|string|max:255',
            'auto_schema' => 'nullable|boolean',
        ]);

        $name = !empty($d['name']) ? trim($d['name']) : ($repo . ' Database');
        $slug = !empty($d['slug']) ? trim($d['slug']) : ($defaultSlug . '-' . substr(bin2hex(random_bytes(3)), 0, 4));
        $dbName = !empty($d['db_name']) ? trim($d['db_name']) : ($defaultDbName . '_' . substr(bin2hex(random_bytes(2)), 0, 4));
        $dbUser = !empty($d['db_user']) ? trim($d['db_user']) : ($defaultDbUser . '_' . substr(bin2hex(random_bytes(2)), 0, 4));
        $templateId = !empty($d['template_id']) ? (int)$d['template_id'] : 1;

        // Default: bila tidak memilih file SQL tertentu, deteksi & terapkan skema repo otomatis.
        $autoSchema = array_key_exists('auto_schema', $d)
            ? (bool)$d['auto_schema']
            : empty($d['init_sql_path']);

        $provisionData = [
            'name' => $name,
            'slug' => $slug,
            'description' => $d['description'] ?? "Database otomatis terhubung untuk repositori {$repo}",
            'db_name' => $dbName,
            'db_user' => $dbUser,
            'encoding' => 'UTF8',
            'locale' => 'C.UTF-8',
            'template_id' => $templateId,
            'backup_policy' => 'none',
            'repository' => $repo,
            'init_sql_path' => $d['init_sql_path'] ?? null,
            'auto_schema' => $autoSchema,
        ];

        try {
            $result = $svc->create($provisionData);
            Audit::log('repository.init_db', "{$repo} -> {$dbName}", 'ok', ['project_slug' => $slug]);
            $result['repository'] = $repo;
            $result['env_synced'] = true;
            return response()->json($result, 201);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Terapkan skema yang terdeteksi dari repository ke database proyek yang sudah terhubung.
     * Berguna saat repo dihubungkan ke database lama, atau saat program menambah tabel baru.
     */
    public function applySchema(Request $r, string $repo, ProvisioningService $svc)
    {
        $this->resolveRepoPath($repo, true);
        $user = $r->user();
        if ($user && $user->role === 'user') {
            return response()->json(['message' => 'Role Operator tidak diizinkan mengubah skema database.'], 403);
        }

        $project = DB::table('projects')
            ->join('project_databases as d', 'd.project_id', '=', 'projects.id')
            ->join('database_connections as c', 'c.project_id', '=', 'projects.id')
            ->where('projects.repository', $repo)
            ->where('projects.status', 'active')
            ->select(
                'projects.id',
                'projects.name',
                'projects.slug',
                'projects.created_by',
                'd.db_name',
                'd.db_user',
                'c.password_encrypted'
            )
            ->first();

        if (!$project) {
            return response()->json([
                'message' => "Repository '{$repo}' belum terhubung ke database manapun. Buat atau hubungkan database terlebih dahulu.",
            ], 422);
        }

        if (!$user->isSuperAdmin() && $project->created_by != $user->id) {
            abort(403, 'Akses ditolak: Anda hanya dapat mengubah skema database milik Anda.');
        }

        $discovery = (new RepoSchemaInspector())->discover($repo);
        if (!$discovery['has_schema']) {
            return response()->json([
                'message' => "Tidak ada skema database yang terdeteksi di repository '{$repo}'.",
                'sources' => [],
                'tables' => [],
            ], 422);
        }

        $report = [
            'project' => ['id' => $project->id, 'name' => $project->name, 'db_name' => $project->db_name],
            'applied' => [],
            'tables' => [],
            'warnings' => [],
            'sources' => array_map(
                fn(array $s) => ['path' => $s['path'], 'kind' => $s['kind'], 'tables' => $s['tables']],
                $discovery['sources']
            ),
        ];

        try {
            $password = Crypt::decryptString($project->password_encrypted);
            $pdo = $svc->admin($project->db_name, $project->db_user, $password);

            foreach ($discovery['sources'] as $src) {
                // Pengaman: jangan jalankan perintah destruktif pada database yang sudah berisi data.
                $destructive = (bool) preg_match(
                    '/\b(DROP\s+(TABLE|SCHEMA|DATABASE)|TRUNCATE\s+(TABLE\s+)?\w+|DELETE\s+FROM|ALTER\s+TABLE[\s\S]{0,200}?DROP\s+(COLUMN|CONSTRAINT))\b/i',
                    $src['sql']
                );
                if ($destructive) {
                    $report['warnings'][] = "{$src['path']}: dilewati karena mengandung perintah destruktif (DROP/TRUNCATE/DELETE). Jalankan manual bila memang disengaja.";
                    continue;
                }

                try {
                    $pdo->exec($src['sql']);
                    $report['applied'][] = $src['path'];
                    foreach ($src['tables'] as $tbl) {
                        if (!in_array($tbl, $report['tables'], true)) {
                            $report['tables'][] = $tbl;
                        }
                    }
                } catch (\Throwable $se) {
                    $report['warnings'][] = "{$src['path']}: " . $se->getMessage();
                }
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Gagal menerapkan skema: ' . $e->getMessage()], 422);
        }

        Audit::log('repository.apply_schema', "{$repo} -> {$project->db_name}", 'ok', [
            'project_id' => $project->id,
            'applied' => $report['applied'],
            'tables' => $report['tables'],
            'warnings' => $report['warnings'],
        ]);

        $message = !empty($report['applied'])
            ? "Skema repository '{$repo}' berhasil diterapkan ke database '{$project->db_name}'."
            : "Tidak ada skema yang berhasil diterapkan. Periksa peringatan di bawah.";

        return response()->json(['message' => $message] + $report);
    }

    /**
     * Hubungkan repository ke database yang sudah ada.
     */
    public function linkDatabase(Request $r, string $repo)
    {
        $repoPath = $this->resolveRepoPath($repo, true);
        $user = $r->user();
        if ($user && $user->role === 'user') {
            return response()->json(['message' => 'Role Operator tidak diizinkan mengubah hubungan database.'], 403);
        }

        $d = $r->validate([
            'project_id' => 'required|integer|exists:projects,id',
        ]);

        $project = DB::table('projects')->where('id', $d['project_id'])->first();
        if (!$project) abort(404, 'Proyek database tidak ditemukan.');

        if (!$user->isSuperAdmin() && $project->created_by != $user->id) {
            abort(403, 'Akses ditolak: Anda hanya dapat menghubungkan proyek database milik Anda.');
        }

        // Link project to this repo
        DB::table('projects')->where('id', $project->id)->update([
            'repository' => $repo,
            'updated_at' => now(),
        ]);

        // Auto-Sync .env ke folder repository
        $syncedFiles = [];
        $conn = DB::table('database_connections')->where('project_id', $project->id)->first();
        if ($conn) {
            try {
                $dbPassword = Crypt::decryptString($conn->password_encrypted);
                $syncedFiles = app(RepoEnvSyncService::class)->sync($repo, [
                    'host' => $conn->host,
                    'port' => $conn->port,
                    'db_name' => $conn->db_name,
                    'db_user' => $conn->username,
                    'password' => $dbPassword,
                ]);
            } catch (\Throwable $e) {}
        }

        Audit::log('repository.link_db', "{$repo} <-> {$project->name}", 'ok', [
            'project_id' => $project->id,
            'synced_files' => $syncedFiles,
        ]);

        return response()->json([
            'message' => "Repository '{$repo}' berhasil dihubungkan ke proyek database '{$project->name}'." . (!empty($syncedFiles) ? ' File .env di repository otomatis disinkronkan.' : ''),
            'project_id' => $project->id,
            'repository' => $repo,
            'env_synced' => !empty($syncedFiles),
            'synced_files' => $syncedFiles,
        ]);
    }

    /**
     * Putus hubungan repository dari proyek database.
     */
    public function unlinkDatabase(Request $r, string $repo)
    {
        $repoPath = $this->resolveRepoPath($repo, true);
        $user = $r->user();
        if ($user && $user->role === 'user') {
            return response()->json(['message' => 'Role Operator tidak diizinkan mengubah hubungan database.'], 403);
        }

        DB::table('projects')->where('repository', $repo)->update([
            'repository' => null,
            'updated_at' => now(),
        ]);

        Audit::log('repository.unlink_db', $repo, 'ok');

        return response()->json([
            'message' => "Hubungan database pada repository '{$repo}' berhasil diputus.",
        ]);
    }

    /**
     * Manual / trigger sinkronisasi file .env di repository sesuai konfigurasi database terhubung.
     */
    public function syncEnv(Request $r, string $repo)
    {
        $repoPath = $this->resolveRepoPath($repo, true);
        $user = $r->user();
        if ($user && $user->role === 'user') {
            return response()->json(['message' => 'Role Operator tidak diizinkan mengubah file repository.'], 403);
        }

        $project = DB::table('projects')
            ->join('project_databases as d', 'd.project_id', '=', 'projects.id')
            ->join('database_connections as c', 'c.project_id', '=', 'projects.id')
            ->where('projects.repository', $repo)
            ->where('projects.status', 'active')
            ->select('projects.id', 'projects.name', 'd.db_name', 'd.db_user', 'c.host', 'c.port', 'c.password_encrypted')
            ->first();

        if (!$project) {
            return response()->json([
                'message' => "Repository '{$repo}' belum terhubung ke database manapun. Hubungkan atau buat database terlebih dahulu.",
            ], 422);
        }

        $dbPassword = Crypt::decryptString($project->password_encrypted);
        $syncedFiles = app(RepoEnvSyncService::class)->sync($repo, [
            'host' => $project->host,
            'port' => $project->port,
            'db_name' => $project->db_name,
            'db_user' => $project->db_user,
            'password' => $dbPassword,
        ]);

        Audit::log('repository.sync_env', "{$repo} (.env synced from {$project->db_name})");

        return response()->json([
            'message' => "File .env di repository '{$repo}' berhasil disinkronkan dengan database '{$project->db_name}'.",
            'synced_files' => $syncedFiles,
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'db_name' => $project->db_name,
            ],
        ]);
    }
}
