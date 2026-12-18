<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('operator_push_keys', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->text('keys');
        });
        Schema::create('operator_push_devices', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->foreignId('token_id')->constrained('crm_access_tokens')->cascadeOnDelete();
            $t->text('subscription');
        });
    }
    public function down(): void {
        Schema::dropIfExists('operator_push_devices');
        Schema::dropIfExists('operator_push_keys');
    }
};
