<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retos OTP para reactivar afiliaciones excluidas (individuales y corporativas). Cada clave sirve
 * solo para su usuario, su afiliación y la selección de afiliados que se vio en la vista previa
 * (`selection_hash`). Aditiva e idempotente: se aplica con `--path`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('affiliation_reactivation_otp_challenges')) {
            return;
        }

        Schema::create('affiliation_reactivation_otp_challenges', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('user_id');
            $table->string('affiliation_type', 20)->comment('individual | corporativa');
            $table->unsignedBigInteger('affiliation_id');
            $table->char('selection_hash', 64);
            $table->string('code_hash', 255);
            $table->timestamp('expires_at');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(3);
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->unsignedSmallInteger('emails_sent')->default(0);
            $table->unsignedSmallInteger('phones_sent')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'affiliation_type', 'affiliation_id'], 'aroc_user_affiliation_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliation_reactivation_otp_challenges');
    }
};
