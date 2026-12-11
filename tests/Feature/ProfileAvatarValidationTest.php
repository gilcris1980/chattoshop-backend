<?php

namespace Tests\Feature;

use App\Models\User;
use Cloudinary\Api\ApiResponse;
use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class ProfileAvatarValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
            $table->enum('role', ['system_admin', 'admin', 'seller', 'customer'])->default('customer');
            $table->string('phone')->nullable();
            $table->text('address')->nullable();
            $table->string('avatar')->nullable();
            $table->string('seller_status')->nullable();
        });
    }

    private function makeUser(): User
    {
        $user = User::create([
            'name' => 'Profile User',
            'email' => 'profile-avatar@example.com',
            'password' => Hash::make('password123'),
            'role' => 'customer',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    private function mockCloudinary($uploadResult = null, bool $throwOnUpload = false): void
    {
        $uploadApi = Mockery::mock(\Cloudinary\Api\Upload\UploadApi::class);

        if ($throwOnUpload) {
            $uploadApi->shouldReceive('upload')->once()->andThrow(new \RuntimeException('Cloudinary unavailable'));
        } else {
            $uploadApi->shouldReceive('upload')->once()->andReturn(
                new ApiResponse($uploadResult ?? ['secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1/avatars/new.jpg'], [])
            );
        }

        $cloudinary = Mockery::mock(Cloudinary::class);
        $cloudinary->shouldReceive('uploadApi')->andReturn($uploadApi);

        $this->app->instance(Cloudinary::class, $cloudinary);
    }

    public function test_valid_image_exactly_10mb_is_accepted(): void
    {
        $user = $this->makeUser();
        $newUrl = 'https://res.cloudinary.com/demo/image/upload/v1/avatars/new.jpg';
        $this->mockCloudinary(['secure_url' => $newUrl]);

        Sanctum::actingAs($user);

        // 10240 KB = 10,485,760 bytes exactly.
        $file = UploadedFile::fake()->create('avatar.jpg', 10240, 'image/jpeg');
        $this->assertSame(10485760, $file->getSize());

        $this->post('/api/profile', [
            'name' => 'Profile User',
            'avatar' => $file,
        ])->assertOk()->assertJsonFragment(['message' => 'Profile updated successfully']);

        $this->assertSame($newUrl, $user->fresh()->avatar);
    }

    public function test_image_above_10mb_is_rejected_without_upload(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['avatar' => 'https://res.cloudinary.com/demo/image/upload/v1/avatars/old.jpg'])->save();

        $cloudinary = Mockery::mock(Cloudinary::class);
        $cloudinary->shouldNotReceive('uploadApi');
        $this->app->instance(Cloudinary::class, $cloudinary);

        Sanctum::actingAs($user);

        $this->post('/api/profile', [
            'name' => 'Profile User',
            'avatar' => UploadedFile::fake()->create('avatar.jpg', 10241, 'image/jpeg'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['avatar'])
            ->assertJsonFragment(['Profile picture must not exceed 10 MB.']);

        $this->assertSame(
            'https://res.cloudinary.com/demo/image/upload/v1/avatars/old.jpg',
            $user->fresh()->avatar
        );
    }

    public function test_invalid_image_file_is_rejected(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->post('/api/profile', [
            'name' => 'Profile User',
            'avatar' => UploadedFile::fake()->create('notes.txt', 1, 'text/plain'),
        ])->assertStatus(422)->assertJsonValidationErrors(['avatar']);

        $this->assertNull($user->fresh()->avatar);
    }

    public function test_failed_cloudinary_upload_preserves_previous_avatar(): void
    {
        $oldUrl = 'https://res.cloudinary.com/demo/image/upload/v1/avatars/old.jpg';
        $user = $this->makeUser();
        $user->forceFill(['avatar' => $oldUrl])->save();

        // A failure must not call destroy() on the previous picture.
        $uploadApi = Mockery::mock(\Cloudinary\Api\Upload\UploadApi::class);
        $uploadApi->shouldReceive('upload')->once()->andThrow(new \RuntimeException('Cloudinary unavailable'));
        $uploadApi->shouldNotReceive('destroy');
        $cloudinary = Mockery::mock(Cloudinary::class);
        $cloudinary->shouldReceive('uploadApi')->andReturn($uploadApi);
        $this->app->instance(Cloudinary::class, $cloudinary);

        Sanctum::actingAs($user);

        $this->post('/api/profile', [
            'name' => 'Profile User',
            'avatar' => UploadedFile::fake()->image('avatar.png', 100, 100),
        ])->assertStatus(500);

        $this->assertSame($oldUrl, $user->fresh()->avatar);
    }

    public function test_old_cloudinary_asset_is_destroyed_only_after_success(): void
    {
        $oldUrl = 'https://res.cloudinary.com/demo/image/upload/v1/avatars/old.jpg';
        $user = $this->makeUser();
        $user->forceFill(['avatar' => $oldUrl])->save();

        $newUrl = 'https://res.cloudinary.com/demo/image/upload/v1/avatars/new.jpg';
        $events = [];

        $uploadApi = Mockery::mock(\Cloudinary\Api\Upload\UploadApi::class);
        $uploadApi->shouldReceive('upload')->once()->ordered()->andReturn(new ApiResponse(['secure_url' => $newUrl], []));
        $uploadApi->shouldReceive('destroy')->once()->ordered()->with('avatars/old')
            ->andReturnUsing(function () use (&$events) {
                $events[] = 'destroy';

                return new ApiResponse(['result' => 'ok'], []);
            });
        $cloudinary = Mockery::mock(Cloudinary::class);
        $cloudinary->shouldReceive('uploadApi')->andReturn($uploadApi);
        $this->app->instance(Cloudinary::class, $cloudinary);

        User::updated(function () use (&$events) {
            $events[] = 'db_saved';
        });

        Sanctum::actingAs($user);

        $this->post('/api/profile', [
            'name' => 'Profile User',
            'avatar' => UploadedFile::fake()->image('avatar.png', 100, 100),
        ])->assertOk();

        $this->assertSame(['db_saved', 'destroy'], $events, 'Old avatar must be destroyed only after the DB update.');
        $this->assertSame($newUrl, $user->fresh()->avatar);
    }
}
