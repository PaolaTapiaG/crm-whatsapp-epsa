<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->uuid('outbound_request_id')->nullable()->unique();
        });
        Schema::table('tickets', function (Blueprint $table): void {
            $table->timestamp('attention_due_at')->nullable()->index();
        });

        DB::table('tickets')->select('id', 'metadata')->whereNotNull('metadata')->chunkById(250, function ($tickets): void {
            foreach ($tickets as $ticket) {
                $metadata = json_decode($ticket->metadata, true);
                $date = match ($metadata['case_type'] ?? null) {
                    'emergencia' => $metadata['attention_due_at'] ?? null,
                    'reclamo' => $metadata['response_due_at'] ?? null,
                    default => null,
                };
                if (is_string($date) && strtotime($date) !== false) {
                    DB::table('tickets')->where('id', $ticket->id)
                        ->update(['attention_due_at' => CarbonImmutable::parse($date)->utc()]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex(['attention_due_at']);
            $table->dropColumn('attention_due_at');
        });
        Schema::table('messages', function (Blueprint $table): void {
            $table->dropUnique(['outbound_request_id']);
            $table->dropColumn('outbound_request_id');
        });
    }
};
