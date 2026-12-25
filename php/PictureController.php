<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class PictureController
{
    public function __invoke(string $id): Response
    {
        $data = DB::table('tplx_pictures')->where('id', $id)->value('data') ?? abort(404);

        // The name is the check sum of the picture: a new picture has a new address.
        return new Response(base64_decode((string) $data), 200, ['Content-Type' => 'image/webp', 'Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'"]);
    }

    /** Drawn anew from its points, so that nothing but a picture is kept. @return string its name */
    public static function keep(string $file): string
    {
        $size = @getimagesizefromstring($file);
        if ($size === false || ! in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) || $size[0] < 16 || $size[1] < 16 || $size[0] * $size[1] > 16_000_000) {
            throw new Refused('picture');
        }
        $from = @imagecreatefromstring($file) ?: throw new Refused('picture');
        $wide = min(800, $size[0]);
        $high = max(1, (int) round($size[1] * $wide / $size[0]));
        $to = imagecreatetruecolor($wide, min(1200, $high));
        imagealphablending($to, false);
        imagesavealpha($to, true);
        imagecopyresampled($to, $from, 0, 0, 0, 0, $wide, $high, $size[0], $size[1]);
        ob_start();
        imagewebp($to, null, 82);
        $data = (string) ob_get_clean();
        $id = substr(hash('sha256', $data), 0, 40);
        DB::table('tplx_pictures')->insertOrIgnore(['id' => $id, 'data' => base64_encode($data), 'created_at' => now()->getTimestamp()]);

        return $id;
    }

    /** Pictures no template shows any more. */
    public static function tidy(): void
    {
        DB::table('tplx_pictures')->where('created_at', '<', now()->getTimestamp() - 3600)->whereNotIn('id', Template::query()->whereNotNull('picture')->pluck('picture'))->delete();
    }
}
