<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('addition_requests', function (Blueprint $table): void {
            $table->foreignId('discord_server_id')
                ->nullable()
                ->constrained('discord_servers')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('addition_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('discord_server_id');
        });
    }
};
