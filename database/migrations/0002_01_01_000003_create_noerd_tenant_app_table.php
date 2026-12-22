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
        if (Schema::hasTable('noerd_tenant_app')) {
            (new Info(new ConsoleOutput()))->render('The table [noerd_tenant_app] exists already and is left as it is.');

            return;
        }

        Schema::create('noerd_tenant_app', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->index()->constrained('noerd_apps')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('noerd_tenants')->cascadeOnDelete();
            $table->boolean('is_hidden')->default(false);
            $table->integer('sort_order')->default(0);

            $table->unique(['tenant_id', 'app_id']);
        });
    }

    public function down(): void
    {
        PackageMigration::dropTable('noerd_tenant_app', __FILE__);
    }
};
