<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('package_versions', function (Blueprint $table) {
            // The /p2 validator aggregate — count(*), max(updated_at), max(id)
            // where package_id = ? and is_dev = ? — runs on every metadata
            // request, 304s included. The (package_id, is_dev, order) index
            // seeks the right rows but carries no updated_at, so each row is
            // fetched from the table just to read one timestamp. With
            // updated_at in the index the aggregate never leaves it.
            $table->index(['package_id', 'is_dev', 'updated_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('package_versions', function (Blueprint $table) {
            $table->dropIndex(['package_id', 'is_dev', 'updated_at']);
        });
    }
};
