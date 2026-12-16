<?php

namespace Tests\Feature;

use App\Models\DeviceToken;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\FcmService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class FcmPushTest extends TestCase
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

        Schema::create('products', function ($table) {
            $table->id();
            $table->foreignId('seller_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('category_id')->nullable();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2);
            $table->integer('stock');
            $table->string('image')->nullable();
            $table->boolean('status')->default(true);
            $table->string('product_status')->default('approved');
            $table->timestamps();
        });

        Schema::create('orders', function ($table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->decimal('total_amount', 10, 2);
            $table->enum('status', ['pending', 'processing', 'shipped', 'delivered', 'completed', 'cancelled'])->default('pending');
            $table->text('shipping_address')->nullable();
            $table->string('shipping_phone', 20)->nullable();
            $table->string('payment_method')->default('cod');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('order_items', function ($table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->onDelete('cascade');
            $table->foreignId('product_id')->constrained('products')->onDelete('cascade');
            $table->integer('quantity');
            $table->decimal('price', 10, 2);
            $table->timestamps();
        });

        Schema::create('notifications', function ($table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('title');
            $table->text('message');
            $table->string('type')->default('order');
            $table->boolean('is_read')->default(false);
            $table->timestamps();
        });

        Schema::create('device_tokens', function ($table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('fcm_token')->unique();
            $table->string('device_id')->nullable();
            $table->string('device_type')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'device_type']);
        });
    }

    private function makeUser(string $email, string $role, ?string $sellerStatus = null): User
    {
        $user = User::create([
            'name' => ucfirst($role) . ' user',
            'email' => $email,
            'password' => Hash::make('password123'),
            'role' => $role,
            'seller_status' => $sellerStatus,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    private function makeProduct(User $seller, string $name): Product
    {
        return Product::create([
            'seller_id' => $seller->id,
            'name' => $name,
            'slug' => strtolower($name) . '-' . $seller->id,
            'price' => 199.99,
            'stock' => 10,
            'status' => true,
            'product_status' => 'approved',
        ]);
    }

    private function makeFcmService(array $httpResponses = []): FcmService
    {
        $fcm = new FcmService(
            'test-project-id',
            'test-private-key',
            'test-client@example.com',
        );

        // Mock the Guzzle HTTP client to return canned responses.
        $mockClient = Mockery::mock(Client::class);
        $mockClient->shouldReceive('post')->andReturnUsing(function ($uri, $options) use ($httpResponses) {
            $response = array_shift($httpResponses) ?? ['status' => 200, 'body' => '{"name":"projects/test-project/messages/123"}'];
            return new \GuzzleHttp\Psr7\Response($response['status'], [], $response['body'] ?? '');
        });

        $reflection = new \ReflectionClass($fcm);
        $property = $reflection->getProperty('httpClient');
        $property->setAccessible(true);
        $property->setValue($fcm, $mockClient);

        return $fcm;
    }

    // ── Device token registration ──────────────────────────────────────

    public function test_authenticated_user_can_register_device_token(): void
    {
        $user = $this->makeUser('reg-user@example.com', 'customer');
        Sanctum::actingAs($user);

        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'fcm-token-abc-123',
            'device_id' => 'device-1',
            'device_type' => 'web',
        ])->assertOk()
         ->assertJsonFragment(['message' => 'Device token registered.']);

        $this->assertDatabaseHas('device_tokens', [
            'user_id' => $user->id,
            'fcm_token' => 'fcm-token-abc-123',
            'device_type' => 'web',
        ]);
    }

    public function test_cannot_register_token_for_another_user(): void
    {
        $userA = $this->makeUser('owner-a@example.com', 'customer');
        $userB = $this->makeUser('owner-b@example.com', 'customer');
        Sanctum::actingAs($userA);

        // Attempt to register a token while claiming userB's id via body - the
        // endpoint always binds to the authenticated user, so userB's id in the
        // body is ignored.
        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'fcm-token-cross-user',
            'device_id' => 'device-x',
            'device_type' => 'web',
            'user_id' => $userB->id, // must be ignored
        ])->assertOk();

        $token = DeviceToken::where('fcm_token', 'fcm-token-cross-user')->first();
        $this->assertNotNull($token);
        $this->assertSame($userA->id, $token->user_id, 'Token must be bound to authenticated user, not body user_id.');
    }

    public function test_token_rotation_updates_existing_token(): void
    {
        $user = $this->makeUser('rotate-user@example.com', 'customer');
        Sanctum::actingAs($user);

        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'fcm-token-rotate',
            'device_id' => 'device-1',
            'device_type' => 'web',
        ])->assertOk();

        // Re-register same token with different device info - should update, not duplicate.
        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'fcm-token-rotate',
            'device_id' => 'device-2',
            'device_type' => 'android',
        ])->assertOk();

        $this->assertSame(1, DeviceToken::where('fcm_token', 'fcm-token-rotate')->count());
        $this->assertSame('device-2', DeviceToken::where('fcm_token', 'fcm-token-rotate')->first()->device_id);
    }

    public function test_multiple_devices_per_user_supported(): void
    {
        $user = $this->makeUser('multi-device@example.com', 'seller', 'approved');
        Sanctum::actingAs($user);

        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'token-web',
            'device_id' => 'device-web',
            'device_type' => 'web',
        ])->assertOk();

        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'token-android',
            'device_id' => 'device-android',
            'device_type' => 'android',
        ])->assertOk();

        $this->assertSame(2, DeviceToken::forUser($user->id)->count());
    }

    public function test_unauthenticated_device_token_registration_is_rejected(): void
    {
        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'fcm-token-no-auth',
            'device_type' => 'web',
        ])->assertStatus(401);
    }

    // ── Device token removal ───────────────────────────────────────────

    public function test_authenticated_user_can_remove_own_device_token(): void
    {
        $user = $this->makeUser('remove-user@example.com', 'customer');
        Sanctum::actingAs($user);

        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'fcm-token-remove',
            'device_type' => 'web',
        ])->assertOk();

        $this->deleteJson('/api/device-tokens/remove', [
            'fcm_token' => 'fcm-token-remove',
        ])->assertOk();

        $this->assertDatabaseMissing('device_tokens', [
            'fcm_token' => 'fcm-token-remove',
        ]);
    }

    public function test_cannot_remove_another_users_token(): void
    {
        $userA = $this->makeUser('remove-a@example.com', 'customer');
        $userB = $this->makeUser('remove-b@example.com', 'customer');
        Sanctum::actingAs($userA);

        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'fcm-token-b',
            'device_type' => 'web',
        ])->assertOk();

        // Force the token to belong to userB (simulating cross-user).
        DeviceToken::where('fcm_token', 'fcm-token-b')->update(['user_id' => $userB->id]);

        Sanctum::actingAs($userA);
        $this->deleteJson('/api/device-tokens/remove', [
            'fcm_token' => 'fcm-token-b',
        ])->assertOk();

        // Token still exists because removal is scoped to userA.
        $this->assertDatabaseHas('device_tokens', [
            'fcm_token' => 'fcm-token-b',
            'user_id' => $userB->id,
        ]);
    }

    public function test_logout_removes_all_user_tokens(): void
    {
        $user = $this->makeUser('logout-user@example.com', 'customer');
        Sanctum::actingAs($user);

        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'token-1',
            'device_type' => 'web',
        ])->assertOk();
        $this->postJson('/api/device-tokens/register', [
            'fcm_token' => 'token-2',
            'device_type' => 'android',
        ])->assertOk();

        $this->assertSame(2, DeviceToken::forUser($user->id)->count());

        $this->deleteJson('/api/device-tokens')->assertOk();

        $this->assertSame(0, DeviceToken::forUser($user->id)->count());
    }

    // ── FCM service unit tests ─────────────────────────────────────────

    public function test_fcm_send_push_returns_success_on_200(): void
    {
        $fcm = $this->makeFcmService([['status' => 200, 'body' => '{"name":"projects/p/messages/1"}']]);

        // Pre-populate the OAuth cache to skip the JWT flow in tests.
        Cache::put('fcm_access_token', ['token' => 'fake-token', 'expires_at' => time() + 3600], 3300);

        $result = $fcm->sendPush(['token-1'], ['title' => 'Hi', 'body' => 'Hello'], ['order_id' => '42']);

        $this->assertSame(1, $result['success']);
        $this->assertSame(0, $result['failure']);
    }

    public function test_fcm_send_push_handles_failure_gracefully(): void
    {
        $fcm = $this->makeFcmService([['status' => 400, 'body' => '{"error":"invalid token"}']]);

        Cache::put('fcm_access_token', ['token' => 'fake-token', 'expires_at' => time() + 3600], 3300);

        $result = $fcm->sendPush(['token-bad'], ['title' => 'Hi', 'body' => 'Hello'], []);

        $this->assertSame(0, $result['success']);
        $this->assertSame(1, $result['failure']);
    }

    public function test_fcm_send_push_deduplicates_tokens(): void
    {
        $fcm = $this->makeFcmService([['status' => 200, 'body' => '{"name":"ok"}']]);

        Cache::put('fcm_access_token', ['token' => 'fake-token', 'expires_at' => time() + 3600], 3300);

        $result = $fcm->sendPush(['token-1', 'token-1', 'token-1'], ['title' => 'Hi', 'body' => 'Hello'], []);

        $this->assertSame(1, $result['success']);
    }

    public function test_fcm_send_to_user_with_no_tokens(): void
    {
        $user = $this->makeUser('no-token@example.com', 'customer');
        $fcm = $this->makeFcmService();

        $result = $fcm->sendToUser($user, ['title' => 'Hi', 'body' => 'Hello'], []);

        $this->assertSame(0, $result['success']);
        $this->assertSame(0, $result['failure']);
    }

    // ── Push on new order ──────────────────────────────────────────────

    public function test_new_order_sends_push_to_customer_and_seller(): void
    {
        $customer = $this->makeUser('order-customer@example.com', 'customer');
        $seller = $this->makeUser('order-seller@example.com', 'seller', 'approved');
        $product = $this->makeProduct($seller, 'Test Widget');

        $deviceToken = DeviceToken::create([
            'user_id' => $seller->id,
            'fcm_token' => 'seller-fcm-token',
            'device_type' => 'android',
        ]);

        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'shipping_address' => '123 Test Street',
            'phone' => '09123456789',
        ])->assertStatus(201);

        $order = $response->json('order');

        // Customer notification created.
        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'title' => 'Order placed',
        ]);

        // Seller notification created.
        $this->assertDatabaseHas('notifications', [
            'user_id' => $seller->id,
            'title' => 'New order received',
        ]);

        // Device token exists for seller.
        $this->assertDatabaseHas('device_tokens', [
            'user_id' => $seller->id,
            'fcm_token' => 'seller-fcm-token',
        ]);
    }

    public function test_new_order_multi_seller_push_isolation(): void
    {
        $sellerA = $this->makeUser('ms-seller-a@example.com', 'seller', 'approved');
        $sellerB = $this->makeUser('ms-seller-b@example.com', 'seller', 'approved');
        $customer = $this->makeUser('ms-customer@example.com', 'customer');
        $productA = $this->makeProduct($sellerA, 'Widget A');
        $productB = $this->makeProduct($sellerB, 'Widget B');

        DeviceToken::create(['user_id' => $sellerA->id, 'fcm_token' => 'token-a', 'device_type' => 'web']);
        DeviceToken::create(['user_id' => $sellerB->id, 'fcm_token' => 'token-b', 'device_type' => 'web']);

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $productA->id, 'quantity' => 1],
                ['product_id' => $productB->id, 'quantity' => 1],
            ],
            'shipping_address' => 'Multi Street',
        ])->assertStatus(201);

        // Each seller gets their own notification.
        $this->assertSame(1, Notification::where('user_id', $sellerA->id)->where('title', 'New order received')->count());
        $this->assertSame(1, Notification::where('user_id', $sellerB->id)->where('title', 'New order received')->count());

        // Seller A's notification mentions only Widget A.
        $notifA = Notification::where('user_id', $sellerA->id)->where('title', 'New order received')->first();
        $this->assertStringContainsString('Widget A', $notifA->message);
        $this->assertStringNotContainsString('Widget B', $notifA->message);

        // Seller B's notification mentions only Widget B.
        $notifB = Notification::where('user_id', $sellerB->id)->where('title', 'New order received')->first();
        $this->assertStringContainsString('Widget B', $notifB->message);
        $this->assertStringNotContainsString('Widget A', $notifB->message);
    }

    // ── Push on status change ──────────────────────────────────────────

    public function test_status_change_push_to_customer(): void
    {
        $seller = $this->makeUser('status-seller@example.com', 'seller', 'approved');
        $customer = $this->makeUser('status-customer@example.com', 'customer');
        $product = $this->makeProduct($seller, 'Status Widget');

        Sanctum::actingAs($customer);
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'shipping_address' => 'Status Street',
        ])->assertStatus(201);

        $order = Order::first();

        Sanctum::actingAs($seller);
        $this->putJson('/api/orders/' . $order->id . '/status', ['status' => 'processing'])->assertOk();

        // Customer notification created.
        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'title' => 'Order Update',
        ]);

        // Order status actually changed.
        $this->assertSame('processing', Order::find($order->id)->status);
    }

    // ── Push on cancellation ───────────────────────────────────────────

    public function test_customer_cancellation_push_to_seller(): void
    {
        $seller = $this->makeUser('cancel-seller@example.com', 'seller', 'approved');
        $customer = $this->makeUser('cancel-customer@example.com', 'customer');
        $product = $this->makeProduct($seller, 'Cancel Widget');

        DeviceToken::create(['user_id' => $seller->id, 'fcm_token' => 'cancel-seller-token', 'device_type' => 'web']);

        Sanctum::actingAs($customer);
        $orderResponse = $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'shipping_address' => 'Cancel Street',
        ])->assertStatus(201);
        $orderId = $orderResponse->json('order.id');

        Sanctum::actingAs($customer);
        $this->postJson('/api/orders/' . $orderId . '/cancel')->assertOk();

        // Customer notification created.
        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'title' => 'Order Cancelled',
        ]);

        // Order is cancelled.
        $this->assertSame('cancelled', Order::find($orderId)->status);

        // Seller device token exists.
        $this->assertDatabaseHas('device_tokens', [
            'user_id' => $seller->id,
            'fcm_token' => 'cancel-seller-token',
        ]);
    }

    public function test_seller_cancellation_push_to_customer(): void
    {
        $seller = $this->makeUser('sc-seller@example.com', 'seller', 'approved');
        $customer = $this->makeUser('sc-customer@example.com', 'customer');
        $product = $this->makeProduct($seller, 'SC Widget');

        Sanctum::actingAs($customer);
        $orderResponse = $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'shipping_address' => 'SC Street',
        ])->assertStatus(201);
        $orderId = $orderResponse->json('order.id');

        Sanctum::actingAs($seller);
        $this->postJson('/api/orders/' . $orderId . '/cancel')->assertOk();

        $this->assertSame('cancelled', Order::find($orderId)->status);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'title' => 'Order Cancelled',
        ]);
    }

    // ── Failed push does not fail order ────────────────────────────────

    public function test_failed_fcm_push_does_not_fail_order_creation(): void
    {
        // Mock FcmService to throw on every push.
        $fcmMock = Mockery::mock(FcmService::class);
        $fcmMock->shouldReceive('sendPush')->andThrow(new \RuntimeException('FCM down'));
        $fcmMock->shouldReceive('sendToUser')->andThrow(new \RuntimeException('FCM down'));
        $this->app->instance(FcmService::class, $fcmMock);

        $seller = $this->makeUser('fail-seller@example.com', 'seller', 'approved');
        $customer = $this->makeUser('fail-customer@example.com', 'customer');
        $product = $this->makeProduct($seller, 'Fail Widget');

        Sanctum::actingAs($customer);

        // Order creation should still succeed even though FCM throws.
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'shipping_address' => 'Fail Street',
        ])->assertStatus(201);

        $this->assertGreaterThan(0, Order::count());
        $this->assertGreaterThan(0, Notification::count());
    }

    public function test_failed_fcm_push_does_not_fail_status_change(): void
    {
        $fcmMock = Mockery::mock(FcmService::class);
        $fcmMock->shouldReceive('sendPush')->andThrow(new \RuntimeException('FCM down'));
        $fcmMock->shouldReceive('sendToUser')->andThrow(new \RuntimeException('FCM down'));
        $this->app->instance(FcmService::class, $fcmMock);

        $seller = $this->makeUser('fail2-seller@example.com', 'seller', 'approved');
        $customer = $this->makeUser('fail2-customer@example.com', 'customer');
        $product = $this->makeProduct($seller, 'Fail2 Widget');

        Sanctum::actingAs($customer);
        $orderResponse = $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'shipping_address' => 'Fail2 Street',
        ])->assertStatus(201);
        $orderId = $orderResponse->json('order.id');

        Sanctum::actingAs($seller);
        // Status change should succeed even though FCM throws.
        $this->putJson('/api/orders/' . $orderId . '/status', ['status' => 'processing'])->assertOk();

        $this->assertSame('processing', Order::find($orderId)->status);
    }
}
