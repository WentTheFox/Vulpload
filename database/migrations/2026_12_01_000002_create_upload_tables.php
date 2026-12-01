<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upload_folders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('parent_id')->nullable();
            $table->string('name');
            $table->boolean('disable_thumbnails')->default(false);
            $table->boolean('disable_conversion')->default(false);
            $table->boolean('secondary_domain')->default(false);
            $table->text('share_token')->nullable(); // encrypted
            $table->string('share_token_index', 64)->nullable()->unique(); // blind index of the token
            $table->date('share_expires_at')->nullable();
            $table->string('share_lang', 5)->default('en');
            $table->timestamps();

            $table->index(['user_id', 'parent_id']);
        });

        // A separate statement: PostgreSQL only has the primary key to reference once the table exists
        Schema::table('upload_folders', function (Blueprint $table) {
            $table->foreign('parent_id')->references('id')->on('upload_folders')->cascadeOnDelete();
        });

        Schema::create('image_upload_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            // null = the account's root key
            $table->foreignUuid('folder_id')->nullable()->constrained('upload_folders')->cascadeOnDelete();
            $table->string('upload_key')->unique();
            $table->timestamps();
        });

        Schema::create('uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('uploaded_by')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('folder_id')->nullable()->constrained('upload_folders')->cascadeOnDelete();
            $table->string('orig_filename');
            $table->string('filename')->unique();
            $table->string('delete_key')->nullable()->unique();
            $table->string('extension', 10);
            $table->string('mimetype');
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('additional_size')->default(0);
            $table->timestamp('uploaded_at')->useCurrent();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->boolean('secondary_domain')->default(false);

            $table->index(['uploaded_by', 'folder_id', 'uploaded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uploads');
        Schema::dropIfExists('image_upload_keys');
        Schema::dropIfExists('upload_folders');
    }
};
