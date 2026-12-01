<?php
namespace App\Services;
use PDO;
use Illuminate\Support\Facades\{DB, Crypt, File};

class ProvisioningService {
    public function admin(string $db = 'postgres', ?string $user = null, ?string $pass = null): PDO {
        $c = config('pgmanager');
        return new PDO("pgsql:host={$c['host']};port={$c['port']};dbname=$db", $user ?? $c['admin_user'], $pass ?? $c['admin_password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /** Provisioning dengan compensating rollback (CREATE DATABASE tidak bisa di dalam transaksi). */
    public function create(array $d): array {
        $db = $d['db_name']; $user = $d['db_user']; $slug = $d['slug'];
        $made = ['role' => false, 'db' => false, 'dir' => null];
        $pass = bin2hex(random_bytes(16));
        $steps = []; $pdo = null;
        try {
            $pdo = $this->admin();
            $q = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname=?'); $q->execute([$db]);
            if ($q->fetch()) throw new \RuntimeException("Database '$db' sudah ada");
            $q = $pdo->prepare('SELECT 1 FROM pg_roles WHERE rolname=?'); $q->execute([$user]);
            if ($q->fetch()) throw new \RuntimeException("Role '$user' sudah ada");
            $steps[] = 'validasi + cek ketersediaan';

            $pdo->exec('CREATE ROLE '.Pg::id($user).' LOGIN PASSWORD '.$pdo->quote($pass).' NOSUPERUSER NOCREATEDB NOCREATEROLE'); $made['role'] = true;
            try { $pdo->exec('GRANT '.Pg::id($user).' TO CURRENT_USER'); } catch (\Throwable) {} // PG16+: agar rollback bisa DROP
            $steps[] = 'role dibuat';

            $pdo->exec('CREATE DATABASE '.Pg::id($db).' OWNER '.Pg::id($user).' TEMPLATE template0 ENCODING '.$pdo->quote($d['encoding'])
                .' LC_COLLATE '.$pdo->quote($d['locale']).' LC_CTYPE '.$pdo->quote($d['locale'])); $made['db'] = true;
            $pdo->exec('REVOKE ALL ON DATABASE '.Pg::id($db).' FROM PUBLIC');
            $steps[] = 'database dibuat + privilege';

            $tpl = DB::table('database_templates')->find($d['template_id']);
            if ($tpl && trim($tpl->sql_init ?? '') !== '') { $this->admin($db, $user, $pass)->exec($tpl->sql_init); $steps[] = "template '{$tpl->name}' diinisialisasi"; }

            // Inisialisasi skrip SQL dari repository terhubung bila dipilih
            $schemaReport = ['applied' => [], 'tables' => [], 'warnings' => [], 'sources' => []];
            if (!empty($d['repository']) && !empty($d['init_sql_path'])) {
                $root = config('pgmanager.root') ?: base_path('../../');
                $sqlPath = trim($d['init_sql_path'], '/');
                $repoName = trim($d['repository'], '/');
                $repoValid = $repoName !== ''
                    && !str_contains($repoName, '..')
                    && (bool)preg_match('/^[A-Za-z0-9_.\-]+$/', $repoName);
                $sqlFile = $repoValid
                    ? rtrim($root, '/') . '/repositories/' . $repoName . '/' . $sqlPath
                    : null;
                if (str_contains($sqlPath, '..') || !is_file((string)$sqlFile)) {
                    $sqlFile = null;
                }
                if ($sqlFile && file_exists($sqlFile)) {
                    $repoSql = file_get_contents($sqlFile);
                    if ($repoSql) {
                        $this->admin($db, $user, $pass)->exec($repoSql);
                        $steps[] = "skrip '{$d['init_sql_path']}' dari repo '{$d['repository']}' dieksekusi";
                        $inspector = new RepoSchemaInspector();
                        $schemaReport['applied'][] = $d['init_sql_path'];
                        $schemaReport['tables'] = $inspector->extractTables($repoSql);
                    }
                }
            } elseif (!empty($d['repository']) && !empty($d['auto_schema'])) {
                // Auto-deteksi skema yang dibutuhkan program (file .sql, SQL inline Python/JS/PHP).
                // Kegagalan satu sumber tidak membatalkan database; dicatat sebagai warning.
                try {
                    $inspector = new RepoSchemaInspector();
                    $discovery = $inspector->discover($d['repository']);
                    $schemaReport['sources'] = array_map(
                        fn(array $s) => ['path' => $s['path'], 'kind' => $s['kind'], 'tables' => $s['tables']],
                        $discovery['sources']
                    );

                    if (!empty($discovery['sources'])) {
                        $schemaPdo = $this->admin($db, $user, $pass);
                        foreach ($discovery['sources'] as $src) {
                            try {
                                $schemaPdo->exec($src['sql']);
                                $schemaReport['applied'][] = $src['path'];
                                foreach ($src['tables'] as $tbl) {
                                    if (!in_array($tbl, $schemaReport['tables'], true)) {
                                        $schemaReport['tables'][] = $tbl;
                                    }
                                }
                            } catch (\Throwable $se) {
                                $schemaReport['warnings'][] = "{$src['path']}: " . $se->getMessage();
                            }
                        }
                    }

                    if (!empty($schemaReport['applied'])) {
                        $steps[] = 'skema repo otomatis: ' . implode(', ', $schemaReport['applied'])
                            . ' (' . count($schemaReport['tables']) . ' tabel: ' . implode(', ', $schemaReport['tables']) . ')';
                    }
                    if (!empty($schemaReport['warnings'])) {
                        $steps[] = 'peringatan skema: ' . implode('; ', $schemaReport['warnings']);
                    }
                } catch (\Throwable $se) {
                    $schemaReport['warnings'][] = $se->getMessage();
                    $steps[] = 'auto-skema repo gagal: ' . $se->getMessage();
                }
            }

            $currentUser = auth()->user();
            $root = rtrim(config('pgmanager.root') ?: base_path('../../'), '/');
            if ($currentUser && !$currentUser->isSuperAdmin()) {
                $userFolder = \Illuminate\Support\Str::slug($currentUser->name ?: explode('@', $currentUser->email)[0]) ?: "user_{$currentUser->id}";
                $userBaseDir = "$root/projects/$userFolder";
                if (!is_dir($userBaseDir)) {
                    @mkdir($userBaseDir, 0775, true);
                    @file_put_contents("$userBaseDir/.gitkeep", '');
                }
                $dir = "$userBaseDir/$slug";
            } else {
                $dir = "$root/projects/$slug";
            }
            foreach (['config','migrations','backups','exports','logs'] as $s) if (!is_dir("$dir/$s")) mkdir("$dir/$s", 0750, true);
            $made['dir'] = $dir;
            $env = "DB_HOST=".config('pgmanager.host')."\nDB_PORT=".config('pgmanager.port')."\nDB_DATABASE=$db\nDB_USERNAME=$user\nDB_PASSWORD=$pass\n";
            file_put_contents("$dir/config/.env", $env); chmod("$dir/config/.env", 0600);
            $steps[] = 'direktori + .env (0600)';

            // Auto-Sync .env langsung ke folder repository jika terhubung
            if (!empty($d['repository'])) {
                try {
                    $synced = app(\App\Services\RepoEnvSyncService::class)->sync($d['repository'], [
                        'host' => config('pgmanager.host'),
                        'port' => config('pgmanager.port'),
                        'db_name' => $db,
                        'db_user' => $user,
                        'password' => $pass,
                    ]);
                    if (!empty($synced)) {
                        $steps[] = "file .env otomatis disinkronkan ke repo '{$d['repository']}' (" . implode(', ', $synced) . ")";
                    }
                } catch (\Throwable $se) {
                    $steps[] = "sync .env repo: " . $se->getMessage();
                }
            }

            $pid = DB::transaction(function () use ($d, $dir, $pass) {
                $id = DB::table('projects')->insertGetId([
                    'name' => $d['name'],
                    'slug' => $d['slug'],
                    'description' => $d['description'] ?? null,
                    'template_id' => $d['template_id'],
                    'repository' => $d['repository'] ?? null,
                    'directory' => $dir,
                    'backup_policy' => $d['backup_policy'],
                    'created_by' => auth()->id(),
                    'created_at' => now(),
                    'updated_at' => now()
                ]);
                DB::table('project_databases')->insert(['project_id'=>$id,'db_name'=>$d['db_name'],'db_user'=>$d['db_user'],'encoding'=>$d['encoding'],'locale'=>$d['locale'],'created_at'=>now(),'updated_at'=>now()]);
                DB::table('database_connections')->insert(['project_id'=>$id,'host'=>config('pgmanager.host'),'port'=>config('pgmanager.port'),'db_name'=>$d['db_name'],'username'=>$d['db_user'],'password_encrypted'=>Crypt::encryptString($pass),'created_at'=>now(),'updated_at'=>now()]);
                DB::table('database_operations')->insert(['project_id'=>$id,'operation'=>'provision','status'=>'ok','user_id'=>auth()->id(),'created_at'=>now(),'updated_at'=>now()]);
                return $id;
            });
            $steps[] = 'terdaftar di postgres_master';
            Audit::log('project.create', $slug, 'ok', ['db' => $db]);
            $dbUrl = "postgresql://" . rawurlencode($user) . ":" . rawurlencode($pass) . "@" . config('pgmanager.host') . ":" . config('pgmanager.port') . "/{$db}?schema=public&sslmode=disable";
            return [
                'project_id' => $pid,
                'db_name' => $db,
                'db_user' => $user,
                'password' => $pass,
                'host' => config('pgmanager.host'),
                'port' => config('pgmanager.port'),
                'database_url' => $dbUrl,
                'schema' => $schemaReport,
                'steps' => $steps,
            ];
        } catch (\Throwable $e) {
            $report = [];
            try {
                $pdo = $pdo ?? $this->admin();
                if ($made['db']) { $pdo->exec('DROP DATABASE IF EXISTS '.Pg::id($db).' WITH (FORCE)'); $report[] = 'database di-rollback'; }
                if ($made['role']) { $pdo->exec('DROP ROLE IF EXISTS '.Pg::id($user)); $report[] = 'role di-rollback'; }
                if ($made['dir']) { @unlink($made['dir'].'/config/.env'); $report[] = 'direktori dibiarkan utk inspeksi: '.$made['dir']; }
            } catch (\Throwable $r) { $report[] = 'ROLLBACK GAGAL, periksa manual: '.$r->getMessage(); }
            Audit::log('project.create', $slug, 'failed', ['error' => $e->getMessage(), 'rollback' => $report]);
            throw new \RuntimeException($e->getMessage().' | state: '.(implode('; ', $report) ?: 'tidak ada perubahan'));
        }
    }

    /** Perbarui metadata proyek, nama database/role PostgreSQL, atau rotasi password. */
    public function update(object $project, object $dbRow, ?object $connRow, array $d): array {
        $oldDb = $dbRow->db_name;
        $oldUser = $dbRow->db_user;
        $newDb = $d['db_name'] ?? $oldDb;
        $newUser = $d['db_user'] ?? $oldUser;
        $oldRepo = $project->repository;
        $newRepo = array_key_exists('repository', $d) ? ($d['repository'] ?: null) : $oldRepo;

        $rotatePass = !empty($d['reset_password']) || (!empty($d['new_password']) && trim((string)$d['new_password']) !== '');
        $newPass = null;

        if ($newDb !== $oldDb || $newUser !== $oldUser || $rotatePass) {
            $pdo = $this->admin();

            if ($newDb !== $oldDb) {
                $q = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname=?');
                $q->execute([$newDb]);
                if ($q->fetch()) {
                    throw new \RuntimeException("Database '$newDb' sudah ada di PostgreSQL.");
                }
                try { $pdo->exec('GRANT ' . Pg::id($oldUser) . ' TO CURRENT_USER'); } catch (\Throwable) {}
                try {
                    $term = $pdo->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname=? AND pid <> pg_backend_pid()');
                    $term->execute([$oldDb]);
                } catch (\Throwable) {}
                $pdo->exec('ALTER DATABASE ' . Pg::id($oldDb) . ' RENAME TO ' . Pg::id($newDb));
            }

            if ($newUser !== $oldUser) {
                $q = $pdo->prepare('SELECT 1 FROM pg_roles WHERE rolname=?');
                $q->execute([$newUser]);
                if ($q->fetch()) {
                    throw new \RuntimeException("Role '$newUser' sudah ada di PostgreSQL.");
                }
                try { $pdo->exec('GRANT ' . Pg::id($oldUser) . ' TO CURRENT_USER'); } catch (\Throwable) {}
                $pdo->exec('ALTER ROLE ' . Pg::id($oldUser) . ' RENAME TO ' . Pg::id($newUser));
            }

            if ($rotatePass) {
                $newPass = !empty($d['new_password']) ? (string)$d['new_password'] : bin2hex(random_bytes(16));
                $pdo->exec('ALTER ROLE ' . Pg::id($newUser) . ' WITH PASSWORD ' . $pdo->quote($newPass));
            }
        }

        $plainPass = $newPass;
        if ($plainPass === null && $connRow && !empty($connRow->password_encrypted)) {
            try {
                $plainPass = Crypt::decryptString($connRow->password_encrypted);
            } catch (\Throwable) {}
        }

        $host = $connRow->host ?? config('pgmanager.host');
        $port = $connRow->port ?? config('pgmanager.port');

        DB::transaction(function () use ($project, $d, $newDb, $newUser, $newRepo, $newPass) {
            DB::table('projects')->where('id', $project->id)->update([
                'name' => $d['name'] ?? $project->name,
                'slug' => $d['slug'] ?? $project->slug,
                'description' => array_key_exists('description', $d) ? $d['description'] : $project->description,
                'backup_policy' => $d['backup_policy'] ?? $project->backup_policy,
                'status' => $d['status'] ?? $project->status,
                'repository' => $newRepo,
                'updated_at' => now(),
            ]);

            DB::table('project_databases')->where('project_id', $project->id)->update([
                'db_name' => $newDb,
                'db_user' => $newUser,
                'updated_at' => now(),
            ]);

            $connUpdate = [
                'db_name' => $newDb,
                'username' => $newUser,
                'updated_at' => now(),
            ];
            if ($newPass !== null) {
                $connUpdate['password_encrypted'] = Crypt::encryptString($newPass);
            }
            DB::table('database_connections')->where('project_id', $project->id)->update($connUpdate);

            DB::table('database_operations')->insert([
                'project_id' => $project->id,
                'operation' => 'update',
                'status' => 'ok',
                'details' => json_encode([
                    'db_name' => $newDb,
                    'db_user' => $newUser,
                    'password_rotated' => $newPass !== null,
                ]),
                'user_id' => auth()->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        // Perbarui file config/.env di workspace proyek
        if (!empty($project->directory) && is_dir($project->directory . '/config') && $plainPass !== null) {
            $env = "DB_HOST={$host}\nDB_PORT={$port}\nDB_DATABASE={$newDb}\nDB_USERNAME={$newUser}\nDB_PASSWORD={$plainPass}\n";
            @file_put_contents($project->directory . '/config/.env', $env);
            @chmod($project->directory . '/config/.env', 0600);
        }

        // Auto-sync .env ke repository terhubung jika berubah atau baru dihubungkan
        $syncedFiles = [];
        if (!empty($newRepo) && $plainPass !== null && ($newRepo !== $oldRepo || $newDb !== $oldDb || $newUser !== $oldUser || $newPass !== null)) {
            try {
                $syncedFiles = app(RepoEnvSyncService::class)->sync($newRepo, [
                    'host' => $host,
                    'port' => $port,
                    'db_name' => $newDb,
                    'db_user' => $newUser,
                    'password' => $plainPass,
                ]);
            } catch (\Throwable) {}
        }

        $res = [
            'message' => "Database & proyek '{$newDb}' berhasil diperbarui.",
            'project_id' => $project->id,
            'db_name' => $newDb,
            'db_user' => $newUser,
            'repository' => $newRepo,
            'synced_files' => $syncedFiles,
            'password_rotated' => $newPass !== null,
        ];
        if ($newPass !== null) {
            $res['password'] = $newPass;
            $res['database_url'] = 'postgresql://' . rawurlencode($newUser) . ':' . rawurlencode($newPass) . "@{$host}:{$port}/{$newDb}?schema=public&sslmode=disable";
        }
        return $res;
    }

    /** Hapus proyek dari master DB, hentikan proses terkait, hapus workspace, dan DROP database/role PostgreSQL. */
    public function delete(object $project, ?object $dbRow, bool $dropPg = true): array {
        $dbName = $dbRow->db_name ?? null;
        $dbUser = $dbRow->db_user ?? null;

        if ($dropPg && $dbName) {
            $pdo = $this->admin();
            if ($dbUser) {
                try { $pdo->exec('GRANT ' . Pg::id($dbUser) . ' TO CURRENT_USER'); } catch (\Throwable) {}
            }
            try {
                $term = $pdo->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname=? AND pid <> pg_backend_pid()');
                $term->execute([$dbName]);
            } catch (\Throwable) {}

            try {
                $pdo->exec('DROP DATABASE IF EXISTS ' . Pg::id($dbName) . ' WITH (FORCE)');
            } catch (\Throwable $e) {
                $pdo->exec('DROP DATABASE IF EXISTS ' . Pg::id($dbName));
            }

            if ($dbUser) {
                try {
                    $pdo->exec('DROP ROLE IF EXISTS ' . Pg::id($dbUser));
                } catch (\Throwable) {
                    // Role mungkin masih dipakai objek eksternal lain; abaikan jika gagal
                }
            }
        }

        // Hapus direktori workspace proyek dengan pengaman agar selalu berada di dalam /projects
        $root = rtrim(config('pgmanager.root') ?: base_path('../../'), '/');
        $projectsBase = realpath($root . '/projects');
        $projDir = !empty($project->directory) ? realpath($project->directory) : false;
        if ($projectsBase && $projDir && $projDir !== $projectsBase && str_starts_with($projDir, $projectsBase . DIRECTORY_SEPARATOR)) {
            File::deleteDirectory($projDir);
        }

        DB::transaction(function () use ($project) {
            DB::table('projects')->where('id', $project->id)->delete();
        });

        return [
            'deleted' => true,
            'dropped_pg' => $dropPg && (bool)$dbName,
            'db_name' => $dbName,
            'db_user' => $dbUser,
        ];
    }
}
