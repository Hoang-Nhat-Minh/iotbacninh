<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $isMysql = in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
        $applyBin = static function (ColumnDefinition $column) use ($isMysql): ColumnDefinition {
            return $isMysql ? $column->collation('utf8mb4_bin') : $column;
        };

        // 1. label_ocr_templates
        Schema::create('label_ocr_templates', function (Blueprint $table) {
            $table->id();
            $table->string('template_id', 64);
            $table->string('version', 32);
            $table->string('kind', 32)->default('questionnaire');
            $table->string('title', 255);
            $table->string('audience', 255)->nullable();
            $table->unsignedSmallInteger('pages')->default(1);
            $table->json('schema');
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['template_id', 'version']);
        });

        // 2. label_ocr_batches
        Schema::create('label_ocr_batches', function (Blueprint $table) {
            $table->id();
            $table->string('name', 255);
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // 3. label_ocr_models
        Schema::create('label_ocr_models', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('kind', 16);
            $table->string('provider', 64);
            $table->json('config')->nullable();
            $table->text('secret')->nullable();
            $table->boolean('enabled')->default(true);
            $table->foreignId('fallback_model_id')->nullable()->constrained('label_ocr_models')->nullOnDelete();
            $table->unsignedInteger('rate_limit_per_min')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['kind', 'enabled']);
        });

        // 4. label_ocr_model_defaults
        Schema::create('label_ocr_model_defaults', function (Blueprint $table) {
            $table->id();
            $table->string('template_id', 64);
            $table->string('field_type', 32);
            $table->foreignId('model_id')->constrained('label_ocr_models')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['template_id', 'field_type']);
        });

        // 5. label_ocr_forms
        Schema::create('label_ocr_forms', function (Blueprint $table) use ($applyBin) {
            $table->id();
            $table->foreignId('batch_id')->nullable()->constrained('label_ocr_batches')->nullOnDelete();
            $table->string('template_id', 64)->index();
            $table->string('template_version', 32);
            $applyBin($table->string('code', 64)->nullable())->index();
            $table->foreignId('linked_form_id')->nullable()->constrained('label_ocr_forms')->nullOnDelete();
            $table->string('status', 32)->default('pending')->index();
            $table->string('location', 255)->nullable();
            $table->string('surveyor', 255)->nullable();
            $table->json('meta')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // 6. label_ocr_pages
        Schema::create('label_ocr_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('label_ocr_forms')->cascadeOnDelete();
            $table->unsignedSmallInteger('page_no');
            $table->string('original_path', 500);
            $table->string('aligned_path', 500)->nullable();
            $table->float('align_score')->nullable();
            $table->string('status', 32)->default('pending');
            $table->boolean('needs_assignment')->default(false);
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['form_id', 'page_no']);
        });

        // 7. label_ocr_fields
        Schema::create('label_ocr_fields', function (Blueprint $table) use ($applyBin) {
            $table->id();
            $table->foreignId('form_id')->constrained('label_ocr_forms')->cascadeOnDelete();
            $table->string('field_key', 128);
            $table->unsignedSmallInteger('page_no');
            $applyBin($table->longText('value')->nullable());
            $table->json('value_delta')->nullable();
            $applyBin($table->longText('ocr_text')->nullable());
            $table->float('ocr_conf')->nullable();
            $table->json('words')->nullable();
            $table->json('ink_ratios')->nullable();
            $table->foreignId('ocr_model_id')->nullable()->constrained('label_ocr_models')->nullOnDelete();
            $table->string('status', 32)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['form_id', 'field_key']);
        });

        // 8. label_ocr_field_events
        Schema::create('label_ocr_field_events', function (Blueprint $table) use ($applyBin) {
            $table->id();
            $table->foreignId('field_id')->constrained('label_ocr_fields')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $applyBin($table->longText('old_value')->nullable());
            $applyBin($table->longText('new_value')->nullable());
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['field_id', 'created_at']);
        });

        // 9. label_ocr_marks
        Schema::create('label_ocr_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('label_ocr_forms')->cascadeOnDelete();
            $table->foreignId('field_id')->nullable()->constrained('label_ocr_fields')->cascadeOnDelete();
            $table->json('char_range')->nullable();
            $table->json('bbox')->nullable();
            $table->string('color', 24);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['form_id', 'color']);
        });

        // 10. label_ocr_comments
        Schema::create('label_ocr_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mark_id')->constrained('label_ocr_marks')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
        });

        // 11. label_ocr_snapshots
        Schema::create('label_ocr_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('label_ocr_forms')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('data');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['form_id', 'version']);
        });

        // 12. label_ocr_jobs
        Schema::create('label_ocr_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('model_id')->nullable()->constrained('label_ocr_models')->nullOnDelete();
            $table->string('scope', 32);
            $table->json('target_ids')->nullable();
            $table->string('status', 32)->default('queued');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->text('error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        // 13. label_ocr_results
        Schema::create('label_ocr_results', function (Blueprint $table) use ($applyBin) {
            $table->id();
            $table->foreignId('job_id')->constrained('label_ocr_jobs')->cascadeOnDelete();
            $table->foreignId('field_id')->constrained('label_ocr_fields')->cascadeOnDelete();
            $applyBin($table->longText('text')->nullable());
            $table->float('conf')->nullable();
            $table->json('words')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamps();
        });

        // 14. label_ocr_usage
        Schema::create('label_ocr_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('model_id')->constrained('label_ocr_models')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('calls')->default(0);
            $table->unsignedInteger('images')->default(0);
            $table->timestamps();

            $table->unique(['model_id', 'day']);
        });

        // 15. label_ocr_pii_viewers
        Schema::create('label_ocr_pii_viewers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // 16. label_ocr_ydoc_updates
        Schema::create('label_ocr_ydoc_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('label_ocr_forms')->cascadeOnDelete();
            $table->unsignedBigInteger('seq');
            $table->binary('update');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['form_id', 'seq']);
        });

        if ($isMysql) {
            DB::statement('ALTER TABLE label_ocr_ydoc_updates MODIFY `update` LONGBLOB NOT NULL');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('label_ocr_ydoc_updates');
        Schema::dropIfExists('label_ocr_pii_viewers');
        Schema::dropIfExists('label_ocr_usage');
        Schema::dropIfExists('label_ocr_results');
        Schema::dropIfExists('label_ocr_jobs');
        Schema::dropIfExists('label_ocr_snapshots');
        Schema::dropIfExists('label_ocr_comments');
        Schema::dropIfExists('label_ocr_marks');
        Schema::dropIfExists('label_ocr_field_events');
        Schema::dropIfExists('label_ocr_fields');
        Schema::dropIfExists('label_ocr_pages');
        Schema::dropIfExists('label_ocr_forms');
        Schema::dropIfExists('label_ocr_model_defaults');
        Schema::dropIfExists('label_ocr_models');
        Schema::dropIfExists('label_ocr_batches');
        Schema::dropIfExists('label_ocr_templates');
    }
};
