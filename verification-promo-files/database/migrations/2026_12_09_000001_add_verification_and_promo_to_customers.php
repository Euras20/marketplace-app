<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('verification_code', 10)->nullable();
            $table->timestamp('verification_expires_at')->nullable();
            $table->string('promo_code', 32)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['verification_code', 'verification_expires_at', 'promo_code']);
        });
    }
};
