<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('llm_workspaces')) {
            Schema::create('llm_workspaces', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->string('name', 120);
                $t->text('description')->nullable();
                $t->string('context_mode', 30)->default('linked'); // global, linked, none
                $t->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();
                $t->string('repository', 120)->nullable();
                $t->string('model', 120)->nullable();
                $t->text('system_prompt')->nullable();
                $t->timestamps();
                $t->index(['user_id', 'updated_at']);
            });
        }

        if (Schema::hasTable('llm_conversations')) {
            Schema::table('llm_conversations', function (Blueprint $t) {
                if (!Schema::hasColumn('llm_conversations', 'workspace_id')) {
                    $t->foreignId('workspace_id')->nullable()->after('user_id')->constrained('llm_workspaces')->nullOnDelete();
                }
                if (!Schema::hasColumn('llm_conversations', 'repository')) {
                    $t->string('repository', 120)->nullable()->after('project_id');
                }
                if (!Schema::hasColumn('llm_conversations', 'context_mode')) {
                    $t->string('context_mode', 30)->default('auto')->after('repository');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('llm_conversations')) {
            Schema::table('llm_conversations', function (Blueprint $t) {
                if (Schema::hasColumn('llm_conversations', 'workspace_id')) {
                    $t->dropConstrainedForeignId('workspace_id');
                }
                if (Schema::hasColumn('llm_conversations', 'repository')) {
                    $t->dropColumn('repository');
                }
                if (Schema::hasColumn('llm_conversations', 'context_mode')) {
                    $t->dropColumn('context_mode');
                }
            });
        }
        Schema::dropIfExists('llm_workspaces');
    }
};
