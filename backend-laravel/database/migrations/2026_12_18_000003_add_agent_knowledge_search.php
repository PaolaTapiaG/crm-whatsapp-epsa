<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('knowledge_articles', function (Blueprint $table) {
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->text('source')->nullable();
        });
        Schema::create('knowledge_embeddings', function (Blueprint $table) {
            $table->foreignId('knowledge_article_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('fingerprint', 64);
            $table->string('model');
            $table->json('embedding');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
            DB::statement('ALTER TABLE knowledge_embeddings ADD COLUMN semantic_vector vector');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_embeddings');
        Schema::table('knowledge_articles', fn (Blueprint $table) => $table->dropColumn(['valid_from', 'valid_until', 'source']));
    }
};
