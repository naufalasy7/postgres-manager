<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('llm_conversations')) {
            Schema::create('llm_conversations', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();
                $t->string('title', 200)->default('Percakapan Baru');
                $t->string('model', 120)->default('qwen2.5:1.5b');
                $t->text('system_prompt')->nullable();
                $t->jsonb('settings')->nullable();
                $t->timestamps();
                $t->index(['user_id', 'updated_at']);
            });
        }

        if (!Schema::hasTable('llm_messages')) {
            Schema::create('llm_messages', function (Blueprint $t) {
                $t->id();
                $t->foreignId('conversation_id')->constrained('llm_conversations')->cascadeOnDelete();
                $t->string('role', 20); // system, user, assistant
                $t->text('content');
                $t->string('model', 120)->nullable();
                $t->jsonb('meta')->nullable();
                $t->timestamps();
                $t->index(['conversation_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('llm_messages');
        Schema::dropIfExists('llm_conversations');
    }
};
