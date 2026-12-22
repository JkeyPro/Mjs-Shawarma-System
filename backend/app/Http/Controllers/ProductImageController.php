<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Storage;

class ProductImageController extends Controller
{
    public function show(string $filename)
    {
        abort_unless(
            preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(?:jpg|jpeg|png|webp)\z/i', $filename) === 1,
            404,
        );

        $path = 'products/'.$filename;
        $disk = Storage::disk(config('filesystems.product_uploads_disk', 'public'));
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, $filename, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
