<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff accounts (§14). Until now the panel had one kind of person in it:
 * whoever knew the password could refund a payment and replace the mail
 * server. A receptionist needs the front desk and nothing else.
 *
 * Everybody who already has an account stays what they were — an owner —
 * which is why the default is the highest role and not the lowest: this
 * migration must not lock the only person out of their own hotel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role', 20)->default('owner')->after('email');
            // Switched off, not deleted: a status change or a payment at
            // the desk keeps the name of the person who made it.
            $table->timestamp('disabled_at')->nullable()->after('role');
            // Set while an invitation is waiting for its first password.
            $table->timestamp('invited_at')->nullable()->after('disabled_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['role', 'disabled_at', 'invited_at']);
        });
    }
};
