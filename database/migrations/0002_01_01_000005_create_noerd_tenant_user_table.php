<?php

declare(strict_types=1);

use Illuminate\Console\View\Components\Info;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Noerd\Helpers\PackageMigration;
use Symfony\Component\Console\Output\ConsoleOutput;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('noerd_tenant_user')) {
            (new Info(new ConsoleOutput()))->render('The table [noerd_tenant_user] exists already and is left as it is.');

            return;
        }

        Schema::create('noerd_tenant_user', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('noerd_users')->cascadeOnDelete();
            $table->foreignId('tenant_id')->index()->constrained('noerd_tenants')->cascadeOnDelete();
            $table->string('profile_key', 32)->nullable();
            // The SHA-256 hash of the membership's REST token.
            $table->string('api_token', 64)->nullable()->unique();

            $table->primary(['user_id', 'tenant_id']);
        });
    }

    public function down(): void
    {
        PackageMigration::dropTable('noerd_tenant_user', __FILE__);
    }
};
