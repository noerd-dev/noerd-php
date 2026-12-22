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
        if (Schema::hasTable('noerd_user_settings')) {
            (new Info(new ConsoleOutput()))->render('The table [noerd_user_settings] exists already and is left as it is.');

            return;
        }

        Schema::create('noerd_user_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('noerd_users')->cascadeOnDelete();
            $table->foreignId('selected_tenant_id')->nullable()->index()->constrained('noerd_tenants')->nullOnDelete();
            $table->string('locale', 10)->default('en');
            $table->string('format_locale', 10)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        PackageMigration::dropTable('noerd_user_settings', __FILE__);
    }
};
