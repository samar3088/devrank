<?php

namespace App\Services;

use App\Models\Reply;
use App\Models\Topic;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Uploaded pictures (forum posts, company logos): drawn again without their hidden data. Forum ones go when no post uses them. */
class ForumImageService
{
    private const FOLDER = 'forum-images';
    private const MAX_SIDE = 1600;

    /** Returns the picture's path on the public disk, or null when it cannot be read or saved. */
    public function store(UploadedFile $file, string $folder = self::FOLDER): ?string
    {
        [$width, $height, $type] = @getimagesize($file->path()) ?: [0, 0, 0];
        // A PNG or WebP takes twice the memory of a photo while it is read.
        if ($width * $height === 0 || $width * $height > ($type === IMAGETYPE_JPEG ? 40_000_000 : 25_000_000)) {
            return null;
        }
        // A GIF holds no camera data, and drawing it again would stop its movement.
        if ($type === IMAGETYPE_GIF) {
            return $file->store($folder, 'public') ?: null;
        }

        ini_set('memory_limit', '256M');   // the largest pictures allowed need about 200 MB
        $image = @imagecreatefromstring($file->get());
        if (! $image) {
            return null;
        }

        imagepalettetotruecolor($image);
        $shrink = min(1, self::MAX_SIDE / max($width, $height));
        $size   = [max(1, (int) round($width * $shrink)), max(1, (int) round($height * $shrink))];
        if (imagecolortransparent($image) >= 0) {
            // One colour is marked see-through; copying leaves it out, so it stays see-through.
            $clear = imagecreatetruecolor(...$size);
            imagealphablending($clear, false);
            imagefill($clear, 0, 0, imagecolorallocatealpha($clear, 0, 0, 0, 127));
            imagecopyresized($clear, $image, 0, 0, 0, 0, ...[...$size, $width, $height]);
            $image = $clear;
        } elseif ($shrink < 1) {
            $image = imagescale($image, ...$size);
        }

        // The hidden data also says which way up a photo is: mirrored or not, then degrees to turn.
        $direction = $type === IMAGETYPE_JPEG ? (@exif_read_data($file->path())['Orientation'] ?? 1) : 1;
        [$mirror, $turn] = [2 => [true, 0], 3 => [false, 180], 4 => [true, 180], 5 => [true, 90], 6 => [false, 270], 7 => [true, 270], 8 => [false, 90]]
            [is_int($direction) ? $direction : 1] ?? [false, 0];
        if ($mirror) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        if ($turn) {
            $image = imagerotate($image, $turn, 0);
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        ob_start();
        match ($type) {
            IMAGETYPE_PNG  => imagepng($image),
            IMAGETYPE_WEBP => imagewebp($image, null, 85),
            default        => imagejpeg($image, null, 85),
        };
        $path = $folder.'/'.Str::random(40).([IMAGETYPE_PNG => '.png', IMAGETYPE_WEBP => '.webp'][$type] ?? '.jpg');

        return Storage::disk('public')->put($path, ob_get_clean()) ? $path : null;
    }

    /** Pictures older than two days that no question or answer shows. Deleted posts do not count. */
    public function unused(): array
    {
        $used = [];
        foreach ([Topic::class, Reply::class] as $model) {
            $model::where('body', 'like', '%/'.self::FOLDER.'/%')->select(['id', 'body'])->chunkById(500, function ($rows) use (&$used) {
                foreach ($rows as $row) {
                    preg_match_all('#/'.self::FOLDER.'/([\w.-]+)#', $row->body, $found);
                    $used += array_flip($found[1]);
                }
            });
        }
        $disk = Storage::disk('public');

        return array_values(array_filter($disk->files(self::FOLDER), fn ($file) => ! isset($used[basename($file)])
            && $disk->lastModified($file) < now()->subDays(2)->timestamp));
    }
}
