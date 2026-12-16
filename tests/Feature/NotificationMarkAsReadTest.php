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

class NotificationMarkAsReadTest extends TestCase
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

    public function test_seller_can_mark_own_notification_as_read_and_count_decrements(): void
    {
        $seller = $this->makeUser('mark-read-seller@example.com', 'seller', 'approved');

        $unread = Notification::create([
            'user_id' => $seller->id,
            'title' => 'New order received',
            'message' => 'Order #42: Customer ordered Widget × 1.',
            'type' => 'order',
            'is_read' => false,
        ]);

        Sanctum::actingAs($seller);

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertExactJson(['unread_count' => 1]);

        $this->postJson('/api/notifications/' . $unread->id . '/read')
            ->assertOk()
            ->assertJsonFragment(['message' => 'Notification marked as read'])
            ->assertExactJson(['message' => 'Notification marked as read', 'unread_count' => 0]);

        $this->assertTrue($unread->fresh()->is_read);
        // Record is kept, not deleted.
        $this->assertSame(1, Notification::where('user_id', $seller->id)->count());
        $this->assertSame(0, Notification::where('user_id', $seller->id)->where('is_read', false)->count());
    }

    public function test_marking_already_read_notification_is_idempotent_and_does_not_decrement(): void
    {
        $seller = $this->makeUser('mark-idempotent-seller@example.com', 'seller', 'approved');

        $read = Notification::create([
            'user_id' => $seller->id,
            'title' => 'Already read',
            'message' => 'Order #7: something.',
            'type' => 'order',
            'is_read' => true,
        ]);

        Sanctum::actingAs($seller);

        $this->postJson('/api/notifications/' . $read->id . '/read')
            ->assertOk()
            ->assertExactJson(['message' => 'Notification marked as read', 'unread_count' => 0]);

        // Count stays at zero; no second decrement.
        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertExactJson(['unread_count' => 0]);
        $this->assertSame(1, Notification::where('user_id', $seller->id)->count());
    }

    public function test_seller_cannot_mark_another_sellers_notification_as_read(): void
    {
        $sellerA = $this->makeUser('cross-seller-a@example.com', 'seller', 'approved');
        $sellerB = $this->makeUser('cross-seller-b@example.com', 'seller', 'approved');

        $bNotification = Notification::create([
            'user_id' => $sellerB->id,
            'title' => "Seller B's notification",
            'message' => 'Order #9: something.',
            'type' => 'order',
            'is_read' => false,
        ]);

        Sanctum::actingAs($sellerA);

        $this->postJson('/api/notifications/' . $bNotification->id . '/read')
            ->assertStatus(404);

        // Seller B's notification remains unread and untouched.
        $this->assertFalse($bNotification->fresh()->is_read);
        $this->assertSame(1, Notification::where('user_id', $sellerB->id)->where('is_read', false)->count());
        $this->assertSame(1, Notification::where('user_id', $sellerB->id)->count());
    }

    public function test_customer_cannot_mark_another_customers_notification_as_read(): void
    {
        $customerA = $this->makeUser('cross-customer-a@example.com', 'customer');
        $customerB = $this->makeUser('cross-customer-b@example.com', 'customer');

        $bNotification = Notification::create([
            'user_id' => $customerB->id,
            'title' => "Customer B's notification",
            'message' => 'Order #3: your order.',
            'type' => 'order',
            'is_read' => false,
        ]);

        Sanctum::actingAs($customerA);

        $this->postJson('/api/notifications/' . $bNotification->id . '/read')
            ->assertStatus(404);

        $this->assertFalse($bNotification->fresh()->is_read);
    }

    public function test_unauthenticated_mark_as_read_is_rejected(): void
    {
        $user = $this->makeUser('unauth-mark@example.com', 'customer');
        $notification = Notification::create([
            'user_id' => $user->id,
            'title' => 'X',
            'message' => 'x',
            'type' => 'order',
            'is_read' => false,
        ]);

        $this->postJson('/api/notifications/' . $notification->id . '/read')->assertStatus(401);
    }

    public function test_mark_as_read_does_not_modify_order_stock_payment_shipping_or_profile(): void
    {
        $seller = $this->makeUser('mark-order-seller@example.com', 'seller', 'approved');
        $customer = $this->makeUser('mark-order-customer@example.com', 'customer');
        $product = $this->makeProduct($seller, 'Protected Widget');

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'phone' => '09123456789',
            'shipping_address' => '1 Test Street',
        ])->assertStatus(201);

        $order = Order::firstOrFail();
        $notification = Notification::where('user_id', $seller->id)
            ->where('title', 'New order received')
            ->firstOrFail();

        $originalStock = $product->fresh()->stock;
        $originalPhone = $customer->fresh()->phone;
        $originalAddress = $customer->fresh()->address;

        Sanctum::actingAs($seller);
        $this->postJson('/api/notifications/' . $notification->id . '/read')->assertOk();

        // Order status, stock, payment, shipping, and profile are untouched.
        $this->assertSame('pending', Order::find($order->id)->status);
        $this->assertSame($originalStock, $product->fresh()->stock);
        $this->assertSame('cod', Order::find($order->id)->payment_method);
        $this->assertSame('1 Test Street', Order::find($order->id)->shipping_address);
        $this->assertSame('09123456789', Order::find($order->id)->shipping_phone);
        $this->assertSame($originalPhone, $customer->fresh()->phone);
        $this->assertSame($originalAddress, $customer->fresh()->address);
    }

    public function test_mark_all_as_read_still_works(): void
    {
        $seller = $this->makeUser('mark-all-still@example.com', 'seller', 'approved');

        Notification::create(['user_id' => $seller->id, 'title' => 'A', 'message' => 'a', 'type' => 'order']);
        Notification::create(['user_id' => $seller->id, 'title' => 'B', 'message' => 'b', 'type' => 'order']);

        Sanctum::actingAs($seller);

        $this->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonFragment(['message' => 'All notifications marked as read']);

        $this->assertSame(0, Notification::where('user_id', $seller->id)->where('is_read', false)->count());
        // Records are preserved.
        $this->assertSame(2, Notification::where('user_id', $seller->id)->count());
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
}
