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
        if (Schema::hasTable('noerd_apps')) {
            (new Info(new ConsoleOutput()))->render('The table [noerd_apps] exists already and is left as it is.');

            return;
        }

        Schema::create('noerd_apps', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('name')->unique();
            $table->string('icon');
            $table->string('route');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        PackageMigration::dropTable('noerd_apps', __FILE__);
    }
};
