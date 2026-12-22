<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de afiliaciones (individuales y corporativas): una línea de tiempo de todo lo que
 * le pasa a la afiliación y a sus afiliados. Solo se agrega; nunca se edita ni se borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('affiliation_log_entries')) {
            return;
        }

        Schema::create('affiliation_log_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('affiliation_type', 20);
            $table->unsignedBigInteger('affiliation_id');
            $table->unsignedBigInteger('affiliate_id')->nullable();
            $table->string('affiliate_name', 190)->nullable();
            $table->string('category', 30);
            $table->string('event', 60);
            $table->string('title', 500);
            $table->json('details')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name', 190)->nullable();
            $table->string('panel', 40)->nullable();
            $table->string('source', 30)->default('sistema');
            $table->string('dedupe_key', 120)->nullable()->unique();
            $table->timestamp('occurred_at', 3)->useCurrent();
            $table->timestamp('created_at', 3)->useCurrent();

            $table->index(['affiliation_type', 'affiliation_id', 'occurred_at'], 'affiliation_log_timeline_idx');
            $table->index(['affiliation_type', 'affiliation_id', 'category'], 'affiliation_log_category_idx');
            $table->index(['affiliation_type', 'affiliation_id', 'affiliate_id'], 'affiliation_log_affiliate_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliation_log_entries');
    }
};
