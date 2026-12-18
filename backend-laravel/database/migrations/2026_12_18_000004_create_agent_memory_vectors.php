<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('agent_memory_vectors', function (Blueprint $table) {
            $table->foreignId('message_id')->primary()->constrained('messages')->cascadeOnDelete();
            $table->string('model');
            $table->string('fingerprint', 64);
            $table->json('embedding');
            $table->timestamp('expires_at');
            $table->index('expires_at');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE agent_memory_vectors ADD COLUMN semantic_vector vector');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_memory_vectors');
    }
};
