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
        if (Schema::hasTable('noerd_tenants')) {
            (new Info(new ConsoleOutput()))->render('The table [noerd_tenants] exists already and is left as it is.');

            return;
        }

        Schema::create('noerd_tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        PackageMigration::dropTable('noerd_tenants', __FILE__);
    }
};
