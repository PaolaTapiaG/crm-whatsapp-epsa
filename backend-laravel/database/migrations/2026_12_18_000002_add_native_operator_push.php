<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('operator_push_devices', function (Blueprint $table) {
            $table->string('transport', 16)->default('web');
        });
    }

    public function down(): void
    {
        Schema::table('operator_push_devices', fn (Blueprint $table) => $table->dropColumn('transport'));
    }
};
