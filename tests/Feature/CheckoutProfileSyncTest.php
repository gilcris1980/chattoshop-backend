<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CheckoutProfileSyncTest extends TestCase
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
    }

    private function makeUser(array $attributes = []): User
    {
        $user = User::create(array_merge([
            'name' => 'Test Customer',
            'email' => 'customer-' . uniqid() . '@example.com',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'phone' => null,
            'address' => null,
        ], $attributes));
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    private function makeProduct(User $seller, array $attributes = []): Product
    {
        return Product::create(array_merge([
            'seller_id' => $seller->id,
            'name' => 'Test Product',
            'slug' => 'test-product-' . uniqid(),
            'price' => 100.00,
            'stock' => 10,
            'status' => true,
            'product_status' => 'approved',
        ], $attributes));
    }

    public function test_profile_is_populated_when_customer_places_first_order(): void
    {
        $customer = $this->makeUser(['phone' => null, 'address' => null]);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09123456789',
            'shipping_address' => '123 Test Street, Test City',
        ])->assertStatus(201);

        $order = Order::firstOrFail();
        $this->assertSame('09123456789', $order->shipping_phone);
        $this->assertSame('123 Test Street, Test City', $order->shipping_address);
        $this->assertSame('09123456789', $customer->fresh()->phone);
        $this->assertSame('123 Test Street, Test City', $customer->fresh()->address);
    }

    public function test_profile_is_updated_when_customer_places_order_with_new_shipping_info(): void
    {
        $customer = $this->makeUser([
            'phone' => '09000000000',
            'address' => 'Old Address',
        ]);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09111111111',
            'shipping_address' => 'New Address, New City',
        ])->assertStatus(201);

        $this->assertSame('09111111111', $customer->fresh()->phone);
        $this->assertSame('New Address, New City', $customer->fresh()->address);
    }

    public function test_order_with_unchanged_shipping_info_succeeds_and_does_not_alter_unrelated_fields(): void
    {
        $customer = $this->makeUser([
            'name' => 'Keep My Name',
            'email' => 'keep-me@example.com',
            'password' => Hash::make('password123'),
            'phone' => '09123456789',
            'address' => 'Same Address',
            'avatar' => 'https://example.com/avatar.jpg',
        ]);
        $originalPassword = $customer->password;
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09123456789',
            'shipping_address' => 'Same Address',
        ])->assertStatus(201);

        $fresh = $customer->fresh();
        $this->assertSame('Keep My Name', $fresh->name);
        $this->assertSame('keep-me@example.com', $fresh->email);
        $this->assertSame('09123456789', $fresh->phone);
        $this->assertSame('Same Address', $fresh->address);
        $this->assertSame('https://example.com/avatar.jpg', $fresh->avatar);
        $this->assertSame('customer', $fresh->role);
        $this->assertSame($originalPassword, $fresh->password);
    }

    public function test_insufficient_stock_order_does_not_modify_profile(): void
    {
        $customer = $this->makeUser(['phone' => '09000000000', 'address' => 'Original Address']);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller, ['stock' => 1]);

        Sanctum::actingAs($customer);

        // Request more than available stock: validation fails before the
        // transaction, so the profile must remain unchanged.
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 100]],
            'phone' => '09111111111',
            'shipping_address' => 'New Address',
        ])->assertStatus(422);

        $this->assertSame('09000000000', $customer->fresh()->phone);
        $this->assertSame('Original Address', $customer->fresh()->address);
        $this->assertSame(0, Order::count());
    }

    public function test_invalid_shipping_information_is_rejected_without_modifying_profile(): void
    {
        $customer = $this->makeUser(['phone' => '09000000000', 'address' => 'Original Address']);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customer);

        // phone longer than 20 characters should fail validation.
        $longPhone = str_repeat('9', 21);
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => $longPhone,
            'shipping_address' => 'New Address',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);

        $this->assertSame('09000000000', $customer->fresh()->phone);
        $this->assertSame('Original Address', $customer->fresh()->address);
        $this->assertSame(0, Order::count());
    }

    public function test_missing_required_shipping_address_is_rejected_without_modifying_profile(): void
    {
        $customer = $this->makeUser(['phone' => '09000000000', 'address' => 'Original Address']);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09111111111',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['shipping_address']);

        $this->assertSame('09000000000', $customer->fresh()->phone);
        $this->assertSame('Original Address', $customer->fresh()->address);
        $this->assertSame(0, Order::count());
    }

    public function test_multi_seller_checkout_updates_profile_only_once_and_groups_orders_correctly(): void
    {
        $customer = $this->makeUser(['phone' => null, 'address' => null]);
        $sellerA = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $sellerB = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $productA = $this->makeProduct($sellerA, ['name' => 'Product A']);
        $productB = $this->makeProduct($sellerB, ['name' => 'Product B']);

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $productA->id, 'quantity' => 1],
                ['product_id' => $productB->id, 'quantity' => 2],
            ],
            'phone' => '09222222222',
            'shipping_address' => 'Multi Seller Address',
        ])->assertStatus(201);

        // Two orders created (one per seller).
        $this->assertSame(2, Order::count());
        foreach (Order::all() as $order) {
            $this->assertSame('Multi Seller Address', $order->shipping_address);
            $this->assertSame('09222222222', $order->shipping_phone);
        }

        // Profile updated exactly once.
        $this->assertSame('09222222222', $customer->fresh()->phone);
        $this->assertSame('Multi Seller Address', $customer->fresh()->address);

        // Each order contains only its own seller's item.
        $sellerAOrders = Order::where('user_id', $customer->id)->get();
        foreach ($sellerAOrders as $order) {
            $sellerIds = $order->items->pluck('product.seller_id')->unique();
            $this->assertCount(1, $sellerIds);
        }
    }

    public function test_previous_orders_retain_original_shipping_information_after_profile_changes(): void
    {
        $customer = $this->makeUser(['phone' => null, 'address' => null]);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customer);

        // First order with Address A / Phone A.
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09111111111',
            'shipping_address' => 'Address A',
        ])->assertStatus(201);

        $firstOrder = Order::firstOrFail();
        $this->assertSame('Address A', $firstOrder->shipping_address);
        $this->assertSame('09111111111', $firstOrder->shipping_phone);

        // Restock the product so a second order can be placed.
        $product->increment('stock', 1);

        // Second order with Address B / Phone B — profile now updated.
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09222222222',
            'shipping_address' => 'Address B',
        ])->assertStatus(201);

        // Profile contains the latest information.
        $this->assertSame('09222222222', $customer->fresh()->phone);
        $this->assertSame('Address B', $customer->fresh()->address);

        // First order still retains Address A and Phone A (historical).
        $firstOrder->refresh();
        $this->assertSame('Address A', $firstOrder->shipping_address);
        $this->assertSame('09111111111', $firstOrder->shipping_phone);

        // Second order retains Address B and Phone B.
        $secondOrder = Order::orderBy('id', 'desc')->firstOrFail();
        $this->assertSame('Address B', $secondOrder->shipping_address);
        $this->assertSame('09222222222', $secondOrder->shipping_phone);
    }

    public function test_another_customers_profile_cannot_be_modified_through_manipulated_request(): void
    {
        $customer = $this->makeUser(['phone' => '09000000000', 'address' => 'Customer Address']);
        $victim = $this->makeUser(['phone' => '09999999999', 'address' => 'Victim Address']);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        // Authenticate as $customer but attempt to supply a different user_id
        // in the request body (which must never be trusted).
        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'user_id' => $victim->id,
            'phone' => '09111111111',
            'shipping_address' => 'Hacked Address',
        ])->assertStatus(201);

        // The authenticated customer's profile is updated.
        $this->assertSame('09111111111', $customer->fresh()->phone);
        $this->assertSame('Hacked Address', $customer->fresh()->address);

        // The victim's profile is untouched.
        $this->assertSame('09999999999', $victim->fresh()->phone);
        $this->assertSame('Victim Address', $victim->fresh()->address);
    }

    public function test_existing_customer_and_seller_notifications_still_generated(): void
    {
        $customer = $this->makeUser(['phone' => null, 'address' => null]);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller, ['name' => 'Notification Product']);

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09333333333',
            'shipping_address' => 'Notification Address',
        ])->assertStatus(201);

        $order = Order::firstOrFail();

        $this->assertSame(1, \App\Models\Notification::where('user_id', $customer->id)->where('title', 'Order placed')->count());
        $this->assertSame(1, \App\Models\Notification::where('user_id', $seller->id)->where('title', 'New order received')->count());
        $this->assertSame(1, \App\Models\Notification::where('user_id', $customer->id)->count());
        $this->assertStringContainsString('Order #' . $order->id, \App\Models\Notification::where('user_id', $customer->id)->where('title', 'Order placed')->first()->message);
    }

    public function test_profile_api_returns_latest_saved_shipping_information(): void
    {
        $customer = $this->makeUser(['phone' => null, 'address' => null]);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09444444444',
            'shipping_address' => 'Profile API Address',
        ])->assertStatus(201);

        $profile = $this->getJson('/api/profile')->assertOk()->json();
        $this->assertSame('09444444444', $profile['phone']);
        $this->assertSame('Profile API Address', $profile['address']);
    }

    public function test_blank_phone_does_not_overwrite_saved_profile_information(): void
    {
        $customer = $this->makeUser([
            'phone' => '09000000000',
            'address' => 'Saved Address',
        ]);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customer);

        // Submitting a blank phone must not erase the saved profile phone,
        // while a valid address still updates the profile.
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '',
            'shipping_address' => 'Updated Address',
        ])->assertStatus(201);

        $this->assertSame('09000000000', $customer->fresh()->phone, 'Blank phone must not overwrite saved profile phone.');
        $this->assertSame('Updated Address', $customer->fresh()->address);
    }

    public function test_invalid_phone_length_does_not_overwrite_saved_profile_information(): void
    {
        $customer = $this->makeUser([
            'phone' => '09000000000',
            'address' => 'Saved Address',
        ]);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customer);

        $longPhone = str_repeat('9', 21);
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => $longPhone,
            'shipping_address' => 'Updated Address',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);

        $this->assertSame('09000000000', $customer->fresh()->phone);
        $this->assertSame('Saved Address', $customer->fresh()->address);
        $this->assertSame(0, Order::count());
    }

    public function test_preserving_leading_zeroes_in_phone(): void
    {
        $customer = $this->makeUser(['phone' => null, 'address' => null]);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customer);

        // A phone with a leading zero must be preserved as a string.
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09123456789',
            'shipping_address' => 'Leading Zero Address',
        ])->assertStatus(201);

        $order = Order::firstOrFail();
        $this->assertSame('09123456789', $order->shipping_phone);
        $this->assertSame('09123456789', $customer->fresh()->phone);
    }

    public function test_historical_order_with_null_shipping_phone_remains_accessible(): void
    {
        $customer = $this->makeUser(['phone' => '09000000000', 'address' => 'Saved Address']);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        // Simulate a historical order placed before shipping_phone existed.
        $historical = Order::create([
            'user_id' => $customer->id,
            'total_amount' => 100.00,
            'shipping_address' => 'Old Historical Address',
            'shipping_phone' => null,
            'payment_method' => 'cod',
            'status' => 'completed',
        ]);

        Sanctum::actingAs($customer);

        $this->getJson('/api/orders/' . $historical->id)
            ->assertOk()
            ->assertJsonFragment(['shipping_phone' => null])
            ->assertJsonFragment(['shipping_address' => 'Old Historical Address']);
    }

    public function test_unauthorized_user_cannot_retrieve_other_customers_shipping_information(): void
    {
        $customerA = $this->makeUser(['phone' => '09111111111', 'address' => 'Customer A Address']);
        $customerB = $this->makeUser(['phone' => '09222222222', 'address' => 'Customer B Address']);
        $seller = $this->makeUser(['role' => 'seller', 'seller_status' => 'approved']);
        $product = $this->makeProduct($seller);

        Sanctum::actingAs($customerA);
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09111111111',
            'shipping_address' => 'Customer A Address',
        ])->assertStatus(201);

        $orderId = Order::firstOrFail()->id;

        // Customer B must not be able to retrieve Customer A's order (and thus
        // must not see Customer A's shipping phone/address).
        Sanctum::actingAs($customerB);
        $this->getJson('/api/orders/' . $orderId)->assertStatus(403);
    }
}
