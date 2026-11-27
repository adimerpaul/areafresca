<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configuraciones', function (Blueprint $table) {
            $table->boolean('descuento_temporada')->default(false)->after('logo');
        });
    }

    public function down(): void
    {
        Schema::table('configuraciones', fn (Blueprint $table) => $table->dropColumn('descuento_temporada'));
    }
};
