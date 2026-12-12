<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // `sub`-Claim des Vereinsportal-ID-Tokens (dessen `public_uuid`). Nur zur Nachvollziehbarkeit
            // gespeichert; die Anmeldung selbst verknüpft weiterhin per E-Mail-Abgleich (siehe VereinsportalAccountLinker).
            $table->string('vereinsportal_sub')->nullable()->unique()->after('patron_id');
            $table->timestamp('vereinsportal_linked_at')->nullable()->after('vereinsportal_sub');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['vereinsportal_sub']);
            $table->dropColumn(['vereinsportal_sub', 'vereinsportal_linked_at']);
        });
    }
};
