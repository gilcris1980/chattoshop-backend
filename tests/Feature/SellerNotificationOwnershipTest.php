<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SellerNotificationOwnershipTest extends TestCase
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

    private function makeUser(string $email, string $role, ?string $sellerStatus = null): User
    {
        $user = User::create([
            'name' => $role . ' user',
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

    public function test_customer_order_creates_notification_only_for_the_owning_seller(): void
    {
        $sellerA = $this->makeUser('notify-seller-a@example.com', 'seller', 'approved');
        $sellerB = $this->makeUser('notify-seller-b@example.com', 'seller', 'approved');
        $customer = $this->makeUser('notify-customer@example.com', 'customer');
        $productA = $this->makeProduct($sellerA, 'Seller A Lamp');
        $this->makeProduct($sellerB, 'Seller B Lamp');

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $productA->id, 'quantity' => 1]],
            'shipping_address' => '1 Test Street',
        ])->assertStatus(201);

        $order = Order::firstOrFail();

        $this->assertSame(1, Notification::where('user_id', $sellerA->id)->count());
        $this->assertSame(0, Notification::where('user_id', $sellerB->id)->count());
        $this->assertSame(1, Notification::where('user_id', $customer->id)->count());
        $this->assertDatabaseHas('notifications', [
            'user_id' => $sellerA->id,
            'title' => 'New order received',
            'message' => 'Order #' . $order->id . ': ' . $customer->name . ' ordered Seller A Lamp × 1.',
            'is_read' => false,
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'title' => 'Order placed',
            'message' => 'Order #' . $order->id . ': Your order for Seller A Lamp × 1 was placed successfully.',
            'is_read' => false,
        ]);
    }

    public function test_multi_seller_order_notifies_each_seller_without_cross_seller_data(): void
    {
        $sellerA = $this->makeUser('multi-seller-a@example.com', 'seller', 'approved');
        $sellerB = $this->makeUser('multi-seller-b@example.com', 'seller', 'approved');
        $customer = $this->makeUser('multi-customer@example.com', 'customer');
        $productA = $this->makeProduct($sellerA, 'Seller A Widget');
        $productB = $this->makeProduct($sellerB, 'Seller B Widget');

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $productA->id, 'quantity' => 1],
                ['product_id' => $productB->id, 'quantity' => 2],
            ],
            'shipping_address' => '1 Test Street',
        ])->assertStatus(201);

        $this->assertSame(2, Order::count());
        $this->assertSame(1, Notification::where('user_id', $sellerA->id)->count());
        $this->assertSame(1, Notification::where('user_id', $sellerB->id)->count());
        $this->assertSame(2, Notification::where('user_id', $customer->id)->count());

        // Each order contains only its own seller's item.
        foreach (Order::all() as $order) {
            $this->assertCount(1, $order->items);
            $this->assertSame(
                $order->items->first()->product->seller_id,
                $order->items->first()->product->seller->id
            );
        }

        // Each seller's notification names only their own product.
        $sellerAMessage = Notification::where('user_id', $sellerA->id)->firstOrFail()->message;
        $sellerBMessage = Notification::where('user_id', $sellerB->id)->firstOrFail()->message;
        $this->assertStringContainsString('Seller A Widget × 1', $sellerAMessage);
        $this->assertStringNotContainsString('Seller B Widget', $sellerAMessage);
        $this->assertStringContainsString('Seller B Widget × 2', $sellerBMessage);
        $this->assertStringNotContainsString('Seller A Widget', $sellerBMessage);

        // Customer notifications describe their own orders with order references.
        foreach (Notification::where('user_id', $customer->id)->get() as $notification) {
            $this->assertMatchesRegularExpression('/^Order #\d+: /', $notification->message);
        }
    }

    public function test_seller_only_retrieves_own_notifications_and_correct_unread_count(): void
    {
        $sellerA = $this->makeUser('read-seller-a@example.com', 'seller', 'approved');
        $sellerB = $this->makeUser('read-seller-b@example.com', 'seller', 'approved');

        Notification::create(['user_id' => $sellerA->id, 'title' => 'A', 'message' => 'A only', 'type' => 'order']);
        Notification::create(['user_id' => $sellerB->id, 'title' => 'B', 'message' => 'B only', 'type' => 'order']);
        Notification::create(['user_id' => $sellerB->id, 'title' => 'B2', 'message' => 'B second', 'type' => 'order']);

        Sanctum::actingAs($sellerA);

        $response = $this->getJson('/api/notifications')->assertOk();
        $titles = collect($response->json('data'))->pluck('title')->all();
        $this->assertSame(['A'], $titles);

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertExactJson(['unread_count' => 1]);

        // Seller A cannot delete Seller B's notification.
        $bNotification = Notification::where('user_id', $sellerB->id)->firstOrFail();
        $this->deleteJson('/api/notifications/' . $bNotification->id)->assertStatus(404);
        $this->assertSame(2, Notification::where('user_id', $sellerB->id)->count());
    }

    public function test_mark_all_as_read_only_updates_the_authenticated_seller(): void
    {
        $sellerA = $this->makeUser('mark-seller-a@example.com', 'seller', 'approved');
        $sellerB = $this->makeUser('mark-seller-b@example.com', 'seller', 'approved');

        Notification::create(['user_id' => $sellerA->id, 'title' => 'A', 'message' => 'A only', 'type' => 'order']);
        Notification::create(['user_id' => $sellerB->id, 'title' => 'B', 'message' => 'B only', 'type' => 'order']);

        Sanctum::actingAs($sellerA);

        $this->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonFragment(['message' => 'All notifications marked as read']);

        $this->assertSame(0, Notification::where('user_id', $sellerA->id)->where('is_read', false)->count());
        $this->assertSame(1, Notification::where('user_id', $sellerB->id)->where('is_read', false)->count());
        // Marking as read must not delete records.
        $this->assertSame(1, Notification::where('user_id', $sellerA->id)->count());

        // Both alias method names resolve to the same is_read update.
        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertExactJson(['unread_count' => 0]);
    }

    public function test_unauthenticated_notification_requests_are_rejected(): void
    {
        $this->getJson('/api/notifications')->assertStatus(401);
        $this->getJson('/api/notifications/unread-count')->assertStatus(401);
        $this->postJson('/api/notifications/read-all')->assertStatus(401);
    }

    public function test_customer_and_admin_notifications_remain_scoped_to_their_owner(): void
    {
        $customer = $this->makeUser('scope-customer@example.com', 'customer');
        $admin = $this->makeUser('scope-admin@example.com', 'admin');
        $seller = $this->makeUser('scope-seller@example.com', 'seller', 'approved');

        Notification::create(['user_id' => $customer->id, 'title' => 'Customer', 'message' => 'c', 'type' => 'order']);
        Notification::create(['user_id' => $admin->id, 'title' => 'Admin', 'message' => 'a', 'type' => 'system']);
        Notification::create(['user_id' => $seller->id, 'title' => 'Seller', 'message' => 's', 'type' => 'order']);

        Sanctum::actingAs($customer);
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonFragment(['title' => 'Customer'])
            ->assertJsonMissing(['title' => 'Seller'])
            ->assertJsonMissing(['title' => 'Admin']);

        Sanctum::actingAs($admin);
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonFragment(['title' => 'Admin'])
            ->assertJsonMissing(['title' => 'Seller'])
            ->assertJsonMissing(['title' => 'Customer']);
    }

    public function test_multi_product_order_message_uses_first_product_and_additional_count(): void
    {
        $seller = $this->makeUser('summary-seller@example.com', 'seller', 'approved');
        $customer = $this->makeUser('summary-customer@example.com', 'customer');
        $speaker = $this->makeProduct($seller, 'Speaker');
        $cable = $this->makeProduct($seller, 'Cable');
        $case = $this->makeProduct($seller, 'Case');

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $speaker->id, 'quantity' => 2],
                ['product_id' => $cable->id, 'quantity' => 1],
                ['product_id' => $case->id, 'quantity' => 1],
            ],
            'shipping_address' => '1 Test Street',
        ])->assertStatus(201);

        $message = Notification::where('user_id', $seller->id)->firstOrFail()->message;
        $this->assertStringContainsString('Speaker × 2 and 2 more items', $message);
        $this->assertStringNotContainsString('Cable ×', $message);
        $this->assertStringNotContainsString($customer->email, $message);
    }

    public function test_status_and_cancellation_messages_include_product_names(): void
    {
        $seller = $this->makeUser('status-seller@example.com', 'seller', 'approved');
        $customer = $this->makeUser('status-customer@example.com', 'customer');
        $product = $this->makeProduct($seller, 'Speaker');

        Sanctum::actingAs($customer);
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'shipping_address' => '1 Test Street',
        ])->assertStatus(201);

        $order = Order::firstOrFail();

        Sanctum::actingAs($seller);
        $this->putJson('/api/orders/' . $order->id . '/status', ['status' => 'processing'])
            ->assertOk();

        $statusMessage = Notification::where('user_id', $customer->id)
            ->where('title', 'Order Update')->firstOrFail()->message;
        $this->assertStringContainsString('Speaker × 1 is being processed.', $statusMessage);

        // Use a second pending order: the first is already processing and cannot be cancelled.
        Sanctum::actingAs($customer);
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'shipping_address' => '1 Test Street',
        ])->assertStatus(201);
        $secondOrder = Order::orderBy('id', 'desc')->firstOrFail();

        $this->postJson('/api/orders/' . $secondOrder->id . '/cancel')->assertOk();

        $cancelMessage = Notification::where('user_id', $customer->id)
            ->where('title', 'Order Cancelled')->firstOrFail()->message;
        $this->assertStringContainsString('Speaker × 1 has been cancelled.', $cancelMessage);
    }
}
