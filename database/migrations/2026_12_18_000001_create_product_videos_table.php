<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Many videos per product (was: one products.video_link).
 *
 * type     link   = external URL (YouTube, Facebook, TikTok, Drive ...), kept in `url`
 *          upload = a video file from the media library (mp4/webm/mov), kept in `upload_id`
 * Optional: poster image (thumbnail_upload_id), variant (attribute_value_id, e.g. "Red"),
 *          title, duration, order, primary flag, status and a free `meta` JSON for later needs.
 *
 * products.video_link stays and always holds the primary video's URL, so older readers keep working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_videos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();

            $table->string('type', 20)->default('link');        // link | upload
            $table->string('provider', 30)->nullable();           // youtube, facebook, tiktok, vimeo, instagram, drive, self, other
            $table->text('url')->nullable();                      // for type = link
            $table->foreignId('upload_id')->nullable()->constrained('uploads')->nullOnDelete();           // for type = upload
            $table->foreignId('thumbnail_upload_id')->nullable()->constrained('uploads')->nullOnDelete(); // poster image

            // Video for one variant only (e.g. colour "Red"); null = whole product.
            $table->foreignId('attribute_value_id')->nullable()->constrained('attribute_values')->nullOnDelete();

            $table->string('title')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_primary')->default(false);
            $table->string('status', 20)->default('active');      // active | hidden
            $table->json('meta')->nullable();
            $table->unsignedInteger('added_by')->nullable();      // users.id is INT on this project

            $table->timestamps();

            $table->index(['product_id', 'status', 'sort_order']);
        });

        // Long Facebook / Drive links did not fit in 100 characters.
        Schema::table('products', function (Blueprint $table) {
            $table->text('video_link')->nullable()->change();
        });

        // Every existing video_link becomes the product's first (primary) video.
        DB::table('products')
            ->whereNotNull('video_link')
            ->where('video_link', '!=', '')
            ->orderBy('id')
            ->select(['id', 'video_link'])
            ->chunkById(500, function ($rows) {
                $now = now();
                $insert = [];
                foreach ($rows as $row) {
                    $url = trim((string) $row->video_link);
                    if ($url === '') {
                        continue;
                    }
                    $insert[] = [
                        'product_id' => $row->id,
                        'type' => 'link',
                        'provider' => \App\Models\ProductVideo::detectProvider($url),
                        'url' => $url,
                        'sort_order' => 0,
                        'is_primary' => true,
                        'status' => 'active',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                if ($insert) {
                    DB::table('product_videos')->insert($insert);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_videos');
        // products.video_link is left as TEXT: shrinking it back could cut existing links.
    }
};
