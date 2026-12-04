<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('knowledge_articles', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('answer');
            $table->text('keywords')->nullable();
            $table->boolean('published')->default(false);
            $table->index('published');
            $table->timestamps();
        });

        Schema::create('agent_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('message_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('knowledge_article_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->text('body')->nullable();
            $table->string('status', 24);
            $table->string('reason', 80)->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'status', 'id']);
        });

        $postgres = DB::connection()->getDriverName() === 'pgsql';
        if ($postgres) {
            DB::statement('ALTER TABLE knowledge_articles ENABLE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE agent_drafts ENABLE ROW LEVEL SECURITY');
        }

        if (!Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table): void {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
            if ($postgres) {
                DB::statement('ALTER TABLE jobs ENABLE ROW LEVEL SECURITY');
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_drafts');
        Schema::dropIfExists('knowledge_articles');
        // Existing installations may already use the shared jobs table.
    }
};
