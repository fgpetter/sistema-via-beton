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
        Schema::table('ocorrencias', function (Blueprint $table) {
            $table->string('propriedades_sdm_status', 20)->default('pendente')->index();
            $table->timestamp('propriedades_sdm_tentada_em')->nullable();
            $table->json('propriedades_sdm_rastreio')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ocorrencias', function (Blueprint $table) {
            $table->dropIndex(['propriedades_sdm_status']);
            $table->dropColumn(['propriedades_sdm_status', 'propriedades_sdm_tentada_em', 'propriedades_sdm_rastreio']);
        });
    }
};
