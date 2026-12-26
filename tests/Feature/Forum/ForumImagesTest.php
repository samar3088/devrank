<?php

namespace Tests\Feature\Forum;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesForum;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** Pictures in posts: no hidden data, a daily limit, and nothing left behind. */
class ForumImagesTest extends TestCase
{
    use MakesForum, MakesUsers {
        setUp as private setUpUsers;
    }

    protected function setUp(): void
    {
        $this->setUpUsers();
        Storage::fake('public');
    }

    private function upload(string $bytes, string $name = 'qa.jpg')
    {
        return $this->postJson('/forum/upload-image', ['image' => UploadedFile::fake()->createWithContent($name, $bytes)]);
    }

    private function jpeg(int $width = 60, int $height = 30): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor($width, $height));

        return ob_get_clean();
    }

    /** A photo with an EXIF block: turned on its side (6) and with a place written in it. */
    private function photoWithPlace(int $direction = 6, int $count = 1, ?string $jpeg = null): string
    {
        $text = "QA-GPS-PLACE\0";
        $tiff = "II*\0".pack('V', 8).pack('v', 2)
            .pack('vvVvv', 0x0112, 3, $count, $direction, $count > 1 ? $direction : 0)   // Orientation
            .pack('vvVV', 0x010E, 2, strlen($text), 38).pack('V', 0) // ImageDescription
            .$text;
        $app1 = "Exif\0\0".$tiff;

        return "\xFF\xD8\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg ?? $this->jpeg(), 2);
    }

    public function test_a_photo_loses_its_hidden_data_and_keeps_its_direction(): void
    {
        $photo = $this->photoWithPlace();
        $this->assertStringContainsString('QA-GPS-PLACE', $photo);

        $url = $this->actingAs($this->user())->upload($photo)->assertOk()->json('url');
        $this->assertMatchesRegularExpression('#^/storage/forum-images/[\w-]+\.jpg$#', $url);
        $saved = Storage::disk('public')->get('forum-images/'.basename($url));
        $this->assertStringNotContainsString('QA-GPS-PLACE', $saved);
        $this->assertSame([30, 60], array_slice(getimagesizefromstring($saved), 0, 2));
    }

    public function test_pictures_are_made_smaller_and_broken_ones_refused(): void
    {
        $user = $this->user();
        $url  = $this->actingAs($user)->upload($this->jpeg(3000, 1000))->assertOk()->json('url');
        $this->assertSame([1600, 533], array_slice(getimagesizefromstring(Storage::disk('public')->get('forum-images/'.basename($url))), 0, 2));

        $this->upload(substr($this->jpeg(), 0, 200))->assertStatus(422)->assertJsonValidationErrors('image');
        $this->upload('<?php echo 1;')->assertStatus(422);
        $this->assertCount(1, Storage::disk('public')->files('forum-images'));
    }

    public function test_a_see_through_picture_stays_see_through(): void
    {
        $image = imagecreatetruecolor(4, 4);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $url = $this->actingAs($this->user())->upload(ob_get_clean(), 'qa.png')->assertOk()->json('url');

        $saved = imagecreatefromstring(Storage::disk('public')->get('forum-images/'.basename($url)));
        $this->assertSame(127, imagecolorsforindex($saved, imagecolorat($saved, 1, 1))['alpha']);
    }

    public function test_twenty_pictures_a_day(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        foreach (range(1, 20) as $_) {
            $this->upload($this->jpeg())->assertOk();
        }
        $this->upload($this->jpeg())->assertStatus(422)->assertJsonPath('errors.image.0', 'You can add 20 pictures a day. Please try again tomorrow.');
        $this->actingAs($this->user())->upload($this->jpeg())->assertOk();
    }

    public function test_pictures_no_post_uses_are_removed_after_two_days(): void
    {
        $disk = Storage::disk('public');
        foreach (['used', 'in-answer', 'hidden', 'deleted', 'unused', 'fresh'] as $name) {
            $disk->put("forum-images/$name.png", 'x');
            touch($disk->path("forum-images/$name.png"), $name === 'fresh' ? time() : now()->subDays(3)->timestamp);
        }
        $img   = fn ($name) => '<p>A picture for the QA Test here</p><img src="/storage/forum-images/'.$name.'.png" alt="" />';
        $topic = $this->topic($this->user(), ['body' => $img('used')]);
        $this->reply($this->user(), $topic, $img('in-answer'));
        $this->topic($this->user(), ['body' => $img('hidden'), 'status' => 'moderated']);
        $this->topic($this->user(), ['body' => $img('deleted')])->delete();

        $this->artisan('forum:clean-images --dry-run')->expectsOutputToContain('2 picture(s) would be deleted')->assertSuccessful();
        $this->assertCount(6, $disk->files('forum-images'));

        $this->artisan('forum:clean-images')->expectsOutputToContain('2 picture(s) deleted')->assertSuccessful();
        $this->assertEqualsCanonicalizing(
            ['fresh', 'hidden', 'in-answer', 'used'],
            array_map(fn ($f) => basename($f, '.png'), $disk->files('forum-images')),
        );
        $this->artisan('forum:clean-images')->expectsOutputToContain('0 picture(s) deleted')->assertSuccessful();
    }

    private function saved(string $bytes, string $name = 'qa.jpg'): \GdImage
    {
        $url = $this->actingAs($this->user())->upload($bytes, $name)->assertOk()->json('url');

        return imagecreatefromstring(Storage::disk('public')->get('forum-images/'.basename($url)));
    }

    public function test_every_direction_a_camera_can_write_comes_out_upright(): void
    {
        // Red in the top left corner of the stored picture; where a viewer must see it, per direction.
        $corner = [1 => 'top left', 2 => 'top right', 3 => 'bottom right', 4 => 'bottom left', 5 => 'top left', 6 => 'top right', 7 => 'bottom right', 8 => 'bottom left'];
        $image  = imagecreatetruecolor(80, 40);
        imagefilledrectangle($image, 0, 0, 15, 15, 0xFF0000);
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = ob_get_clean();

        foreach ($corner as $direction => $expected) {
            $seen = $this->saved($this->photoWithPlace($direction, 1, $jpeg));
            [$w, $h] = [imagesx($seen), imagesy($seen)];
            $this->assertSame($direction > 4 ? [40, 80] : [80, 40], [$w, $h], "direction $direction");
            foreach (['top left' => [4, 4], 'top right' => [$w - 5, 4], 'bottom left' => [4, $h - 5], 'bottom right' => [$w - 5, $h - 5]] as $place => [$x, $y]) {
                $this->assertSame($place === $expected, (imagecolorat($seen, $x, $y) >> 16 & 0xFF) > 150, "direction $direction, $place");
            }
        }
    }

    public function test_a_photo_with_a_strange_direction_is_not_an_error(): void
    {
        $this->assertSame(60, imagesx($this->saved($this->photoWithPlace(6, 2))));
    }

    /** Left half white, which is marked see-through; right half red. */
    private function png(int $width, int $height): string
    {
        $row  = "\0".str_repeat("\xFF\xFF\xFF", $width / 2).str_repeat("\xFF\0\0", $width / 2);
        $zip  = deflate_init(ZLIB_ENCODING_DEFLATE);
        $data = '';
        for ($i = 0; $i < $height; $i++) {
            $data .= deflate_add($zip, $row, ZLIB_NO_FLUSH);
        }
        $data .= deflate_add($zip, '', ZLIB_FINISH);
        $part = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n".$part('IHDR', pack('NNC5', $width, $height, 8, 2, 0, 0, 0))
            .$part('tRNS', pack('n3', 255, 255, 255)).$part('IDAT', $data).$part('IEND', '');
    }

    public function test_a_png_too_big_for_the_memory_is_refused(): void
    {
        $this->actingAs($this->user())->upload($this->png(5200, 5000), 'qa.png')->assertStatus(422)->assertJsonValidationErrors('image');
    }

    public function test_a_png_with_one_see_through_colour_keeps_it(): void
    {
        foreach ([40, 2000] as $side) {
            $seen = $this->saved($this->png($side, $side), 'qa.png');
            $this->assertSame(127, imagecolorsforindex($seen, imagecolorat($seen, 2, 2))['alpha'], "$side px");
            $this->assertSame(['red' => 255, 'green' => 0, 'blue' => 0, 'alpha' => 0], imagecolorsforindex($seen, imagecolorat($seen, imagesx($seen) - 3, 2)));
        }
    }

    public function test_a_gif_that_claims_to_be_huge_is_refused(): void
    {
        $gif = 'GIF89a'.pack('vv', 60000, 60000)."\x80\0\0\0\0\0\xFF\xFF\xFF,".pack('vvvv', 0, 0, 60000, 60000)."\0\x02\x02D\x01\0;";
        $this->actingAs($this->user())->upload($gif, 'qa.gif')->assertStatus(422);
    }

    public function test_a_logo_stays_when_the_new_one_cannot_be_saved(): void
    {
        $company = $this->user('company', ['company_logo' => 'old-logo.jpg']);
        Storage::disk('public')->put('old-logo.jpg', 'x');
        // A full disk: put() answers false and raises nothing.
        $full = \Mockery::mock(Storage::disk('public'));
        $full->shouldReceive('put')->andReturnFalse();
        Storage::set('public', $full);

        $this->actingAs($company)->post('/company/profile/logo', ['logo' => UploadedFile::fake()->createWithContent('qa.jpg', $this->jpeg())])->assertSessionHasErrors('logo');
        $this->assertSame('old-logo.jpg', $company->fresh()->company_logo);
        Storage::disk('public')->assertExists('old-logo.jpg');
    }

    public function test_logos_have_a_rate_limit(): void
    {
        $this->actingAs($this->user('company'));
        foreach (range(1, 10) as $_) {
            $this->post('/company/profile/logo')->assertStatus(302);
        }
        $this->post('/company/profile/logo')->assertStatus(429);
    }

    public function test_a_very_thin_picture_is_accepted(): void
    {
        $url = $this->actingAs($this->user())->upload($this->jpeg(1, 3300))->assertOk()->json('url');
        $this->assertSame([1, 1600], array_slice(getimagesizefromstring(Storage::disk('public')->get('forum-images/'.basename($url))), 0, 2));
    }

    public function test_a_company_logo_loses_its_hidden_data_and_replaces_the_old_one(): void
    {
        $disk    = Storage::disk('public');
        $company = $this->user('company');
        $send    = fn (string $bytes) => $this->actingAs($company)->from('/company/profile')
            ->post('/company/profile/logo', ['logo' => UploadedFile::fake()->createWithContent('qa.jpg', $bytes)]);

        $send($this->photoWithPlace())->assertSessionHasNoErrors();
        $first = $company->fresh()->company_logo;
        $this->assertMatchesRegularExpression('#^company-logos/[\w-]+\.jpg$#', $first);
        $this->assertStringNotContainsString('QA-GPS-PLACE', $disk->get($first));
        $this->assertSame([30, 60], array_slice(getimagesizefromstring($disk->get($first)), 0, 2));

        // A file that cannot be read is refused, and the logo stays.
        $send(substr($this->jpeg(), 0, 200))->assertSessionHasErrors('logo');
        $this->assertSame($first, $company->fresh()->company_logo);
        $disk->assertExists($first);

        $send($this->jpeg())->assertSessionHasNoErrors();
        $this->assertSame([$company->fresh()->company_logo], $disk->files('company-logos'));
    }
}
