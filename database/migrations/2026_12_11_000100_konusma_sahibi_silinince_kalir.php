<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hesap silinince KONUŞMALARI KALIR.
 *
 * Eskiden conversations.user_id "ON DELETE CASCADE" idi: bir hesabı silmek
 * o kişinin bütün tekliflerini ve mesajlarını da götürüyordu. Merkezde
 * silinen hesap artık burada da siliniyor (bkz. IdentitySyncer); üyelik
 * gitmeli, yapılan iş kalmalı (kullanıcı kararı, 2026-12-11).
 *
 * Sahipsiz kalan satır kimin olduğunu `sahip_adi` ile söyler: ad, hesap
 * silinirken yazılır (bkz. User::booted). Kullanıcı tablosuna bakmak bunu
 * veremez — satır artık yok.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
        });

        Schema::table('conversations', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->string('sahip_adi', 100)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        /*
         * Sahipsiz satırlar geri alınamaz (user_id yeniden zorunlu olamaz);
         * yalnızca ad sütunu kalkar, anahtar nullOnDelete olarak durur.
         */
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropColumn('sahip_adi');
        });
    }
};
