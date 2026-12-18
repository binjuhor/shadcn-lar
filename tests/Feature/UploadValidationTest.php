<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class UploadValidationTest extends TestCase
{
    use RefreshDatabase;

    /** A valid 1x1 PNG, so the test needs no GD extension. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();

        config()->set('filesystems.disks.r2', [
            'driver' => 's3',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'region' => 'auto',
            'bucket' => 'test-bucket',
            'endpoint' => 'https://example.r2.cloudflarestorage.com',
            'use_path_style_endpoint' => true,
        ]);
    }

    private function presign(array $overrides = [])
    {
        return $this->actingAs($this->user)->postJson(route('dashboard.generatePresignedUrl'), array_merge([
            'bucketId' => 'uploads/images',
            'filename' => 'photo.png',
            'mimeType' => 'image/png',
            'contentLength' => 1024,
        ], $overrides));
    }

    #[Test]
    public function presigned_upload_accepts_an_allowed_image(): void
    {
        $this->presign()
            ->assertOk()
            ->assertJsonStructure(['path', 'url', 'headers']);
    }

    #[Test]
    public function presigned_upload_rejects_html_and_svg(): void
    {
        $this->presign(['filename' => 'page.html', 'mimeType' => 'text/html'])
            ->assertUnprocessable()->assertJsonValidationErrors('filename');

        $this->presign(['filename' => 'logo.svg', 'mimeType' => 'image/svg+xml'])
            ->assertUnprocessable()->assertJsonValidationErrors('filename');
    }

    #[Test]
    public function presigned_upload_rejects_a_mime_type_that_does_not_match_the_extension(): void
    {
        $this->presign(['filename' => 'photo.png', 'mimeType' => 'text/html'])
            ->assertUnprocessable()->assertJsonValidationErrors('filename');
    }

    #[Test]
    public function presigned_upload_only_allows_pdf_in_attachments(): void
    {
        $this->presign(['bucketId' => 'uploads/images', 'filename' => 'doc.pdf', 'mimeType' => 'application/pdf'])
            ->assertUnprocessable();

        $this->presign(['bucketId' => 'uploads/attachments', 'filename' => 'doc.pdf', 'mimeType' => 'application/pdf'])
            ->assertOk();
    }

    #[Test]
    public function presigned_upload_rejects_an_unknown_bucket_with_422_instead_of_500(): void
    {
        $this->presign(['bucketId' => 'uploads/../secrets'])
            ->assertUnprocessable()->assertJsonValidationErrors('filename');
    }

    #[Test]
    public function presigned_upload_keys_are_always_unique(): void
    {
        $first = $this->presign(['unique' => false])->assertOk()->json('path');
        $second = $this->presign(['unique' => false])->assertOk()->json('path');

        $this->assertNotSame($first, $second);
        $this->assertMatchesRegularExpression('#^uploads/images/\d{4}/\d{2}/[0-9a-f-]{36}_photo\.png$#', $first);
    }

    #[Test]
    public function product_featured_image_must_be_an_image(): void
    {
        Storage::fake('public');
        Permission::findOrCreate('products.create', 'web');
        $this->user->givePermissionTo('products.create');

        $payload = [
            'name' => 'Headphones',
            'price' => 99,
            'stock_quantity' => 5,
            'status' => 'draft',
        ];

        $this->actingAs($this->user)
            ->post(route('dashboard.ecommerce.products.store'), $payload + [
                'featured_image' => UploadedFile::fake()->createWithContent('evil.html', '<script>alert(1)</script>'),
            ])
            ->assertSessionHasErrors('featured_image');

        $this->assertEmpty(Storage::disk('public')->allFiles('products'));

        $this->actingAs($this->user)
            ->post(route('dashboard.ecommerce.products.store'), $payload + [
                'featured_image' => UploadedFile::fake()->createWithContent('photo.png', base64_decode(self::PNG)),
            ])
            ->assertSessionHasNoErrors();

        $this->assertCount(1, Storage::disk('public')->allFiles('products'));
    }
}
