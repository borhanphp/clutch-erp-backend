<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Organizations become separate tenants: every user belongs to one, company codes only
     * need to be unique inside an organization, and platform admins (who register
     * organizations) sign in with accounts of their own.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('organization_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });

        // Everyone who signed in before this change belongs to the organization that existed.
        if (DB::table('users')->exists()) {
            $organizationId = DB::table('organizations')->orderBy('id')->value('id')
                ?? DB::table('organizations')->insertGetId(['name' => config('app.name'), 'created_at' => now(), 'updated_at' => now()]);

            DB::table('users')->update(['organization_id' => $organizationId]);
        }

        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->unique(['organization_id', 'code']);
        });

        Schema::create('platform_admins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_admins');

        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique(['organization_id', 'code']);
            $table->unique(['code']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('organization_id');
        });
    }
};
