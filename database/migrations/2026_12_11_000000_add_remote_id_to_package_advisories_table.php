<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The id an advisory has at its source — a GHSA for one imported from a
     * GitHub repository. Kept apart from `advisory_id` because that one is
     * unique registry-wide, and a monorepo's single GHSA covers several
     * packages here, each needing its own row.
     */
    public function up(): void
    {
        Schema::table('package_advisories', function (Blueprint $table) {
            $table->string('remote_id')->nullable()->after('source');
            $table->index(['package_id', 'source', 'remote_id']);
        });
    }

    public function down(): void
    {
        Schema::table('package_advisories', function (Blueprint $table) {
            $table->dropIndex(['package_id', 'source', 'remote_id']);
            $table->dropColumn('remote_id');
        });
    }
};
