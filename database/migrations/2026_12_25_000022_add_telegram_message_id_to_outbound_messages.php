<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbound_messages', function (Blueprint $table) {
            $table->bigInteger('telegram_message_id')->nullable()->after('chat_id');
            $table->index(['chat_id', 'telegram_message_id']);
        });
    }

    public function down(): void
    {
        Schema::table('outbound_messages', function (Blueprint $table) {
            $table->dropIndex(['chat_id', 'telegram_message_id']);
            $table->dropColumn('telegram_message_id');
        });
    }
};
