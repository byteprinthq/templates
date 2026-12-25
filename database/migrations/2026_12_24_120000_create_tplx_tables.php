<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tplx_options', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->longText('data');
        });
        Schema::create('tplx_templates', function (Blueprint $table): void {
            $table->id();
            // Nobody: it belongs to the collection of the panel, because its person is gone.
            $table->unsignedInteger('user_id')->nullable()->index();
            $table->string('name', 80);
            $table->string('note', 500)->default('');
            $table->boolean('all')->default(false)->index();
            $table->json('words')->nullable();
            $table->json('eggs');
            $table->string('picture', 40)->nullable();
            $table->boolean('foreign')->default(false);
            $table->timestamps();
        });
        Schema::create('tplx_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('template_id')->constrained('tplx_templates')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('note', 200)->default('');
            // making, ready
            $table->string('status', 12);
            // The folder it lies in, below the place for templates. Drawn, so that nobody can guess it.
            $table->string('folder', 40)->unique();
            // panel or s3
            $table->string('store', 8);
            $table->unsignedBigInteger('packed')->default(0);
            $table->unsignedBigInteger('bytes')->default(0);
            $table->unsignedInteger('files')->default(0);
            $table->unsignedInteger('parts')->default(0);
            $table->longText('facts');
            $table->timestamps();
            $table->unique(['template_id', 'number']);
        });
        Schema::create('tplx_people', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('template_id')->constrained('tplx_templates')->cascadeOnDelete();
            $table->string('address', 191);
            $table->unsignedInteger('user_id')->nullable()->index();
            $table->timestamp('created_at')->nullable();
            $table->unique(['template_id', 'address']);
        });
        Schema::create('tplx_jobs', function (Blueprint $table): void {
            $table->id();
            // look, make, put, back, new, bring
            $table->string('kind', 8);
            $table->unsignedInteger('user_id')->nullable()->index();
            $table->unsignedInteger('server_id')->nullable()->index();
            $table->unsignedBigInteger('template_id')->nullable()->index();
            $table->unsignedBigInteger('version_id')->nullable();
            $table->string('batch', 40)->nullable();
            $table->unsignedInteger('row')->default(0);
            // running, waiting (for a person), done, failed, cancelled
            $table->string('status', 12)->index();
            $table->string('step', 12);
            $table->json('steps');
            $table->longText('data');
            // The values of one server: passwords among them. Encrypted, and emptied when the job is over.
            $table->longText('secret')->nullable();
            $table->unsignedTinyInteger('percent')->default(0);
            $table->unsignedInteger('tick')->default(0);
            $table->string('note', 40)->nullable();
            $table->string('detail', 300)->nullable();
            $table->boolean('cancel')->default(false);
            // A put whose old files still lie there: it can be taken back.
            $table->boolean('kept')->default(false)->index();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            // The same press twice makes one job.
            $table->unique(['batch', 'row']);
        });
        Schema::create('tplx_pictures', function (Blueprint $table): void {
            $table->string('id', 40)->primary();
            $table->mediumText('data');
            $table->unsignedInteger('created_at');
        });
    }

    public function down(): void
    {
        foreach (['pictures', 'jobs', 'people', 'versions', 'templates', 'options'] as $table) {
            Schema::dropIfExists("tplx_$table");
        }
    }
};
