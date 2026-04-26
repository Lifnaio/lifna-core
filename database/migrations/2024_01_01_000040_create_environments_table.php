<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('environments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('name'); // main, develop, or branch name
            $table->string('slug'); // url-safe
            $table->enum('type', ['production', 'development', 'preview', 'update'])->default('development');
            $table->string('branch')->default('main');
            $table->string('url')->nullable(); // full URL
            $table->enum('status', [
                'pending', 'provisioning', 'active', 'deploying', 'syncing',
                'failed', 'suspended', 'deleting', 'deleted',
            ])->default('pending');
            $table->boolean('is_primary')->default(false);
            $table->string('php_version')->default('8.3');
            $table->string('server_path')->nullable();
            $table->string('database_name')->nullable();
            $table->integer('port')->nullable();
            $table->text('env_vars')->nullable(); // encrypted (Crypt::encryptString of JSON)
            $table->boolean('auto_deploy')->default(false);
            $table->timestamp('last_deploy_at')->nullable();
            $table->timestamp('last_health_check_at')->nullable();
            $table->boolean('health_ok')->default(false);
            $table->text('health_message')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['site_id', 'slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('environments');
    }
};
