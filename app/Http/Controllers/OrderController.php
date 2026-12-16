<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Notification;
use App\Services\FcmService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{
    protected $fcm;

    public function __construct(FcmService $fcm)
    {
        $this->fcm = $fcm;
    }
    public function index(Request $request)
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            // Admin list excludes archived orders (customers/sellers still see them).
            $orders = Order::with(['user', 'items.product'])
                ->active()
                ->orderBy('created_at', 'desc')
                ->paginate(10);
        } elseif ($user->isSeller()) {
            $sellerProductIds = Product::where('seller_id', $user->id)->pluck('id');
            $orderIds = OrderItem::whereIn('product_id', $sellerProductIds)->pluck('order_id')->unique();

            // Seller order list priority: pending first, cancelled last, newest first
            // within each status. Sorting is done in SQL so it stays correct across
            // all paginated pages. CASE WHEN is portable across MySQL/Postgres/SQLite.
            $statusPriority = "CASE status"
                . " WHEN 'pending' THEN 1"
                . " WHEN 'processing' THEN 2"
                . " WHEN 'shipped' THEN 3"
                . " WHEN 'delivered' THEN 4"
                . " WHEN 'completed' THEN 5"
                . " ELSE 6 END";

            $orders = Order::with(['user', 'items.product'])
                ->whereIn('id', $orderIds)
                ->orderByRaw($statusPriority . ' ASC')
                ->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc')
                ->paginate(10);
        } else {
            $orders = Order::with(['user', 'items.product'])
                ->where('user_id', $user->id)
                ->orderBy('created_at', 'desc')
                ->paginate(10);
        }

        return response()->json($orders);
    }

    public function store(Request $request)
    {
        if ($request->user()->role !== 'customer') {
            $msg = $request->user()->isSeller()
                ? 'Sellers cannot purchase products. Please use a customer account.'
                : 'Only customers can place orders.';
            return response()->json(['message' => $msg], 403);
        }

        $validator = Validator::make($request->all(), [
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            // phone is optional on the wire so a customer can still check out
            // without it, but when present it is validated as a string (keeps
            // leading zeroes) and never overwrites a saved profile value when
            // empty/blank — see the isDirty() guard below.
            'phone' => 'nullable|string|max:20',
            // Align address length with ProfileController (max 500 chars).
            'shipping_address' => 'required|string|max:500',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $validatedItems = [];
        foreach ($request->items as $item) {
            if ($item['quantity'] <= 0) {
                return response()->json(['message' => 'Invalid product quantity.'], 422);
            }

            $product = Product::findOrFail($item['product_id']);

            if ($product->product_status !== 'approved' || !$product->status) {
                return response()->json([
                    'message' => "Product '{$product->name}' is not available for purchase"
                ], 400);
            }

            if ($product->stock < $item['quantity']) {
                return response()->json([
                    'message' => 'Insufficient stock available.'
                ], 422);
            }

            // Check if user is buying their own product
            if ($product->seller_id === $request->user()->id) {
                return response()->json([
                    'message' => "You cannot purchase your own product: {$product->name}"
                ], 400);
            }

            $validatedItems[] = [
                'product' => $product,
                'quantity' => $item['quantity'],
            ];
        }

        // Group items by seller so each seller gets their own order
        $sellerGroups = [];
        foreach ($validatedItems as $item) {
            $sellerGroups[$item['product']->seller_id][] = $item;
        }

        $orders = DB::transaction(function () use ($request, $sellerGroups) {
            $createdOrders = [];
            $pushNotifications = [];

            foreach ($sellerGroups as $sellerId => $groupItems) {
                $totalAmount = 0;
                foreach ($groupItems as $item) {
                    $totalAmount += $item['product']->price * $item['quantity'];
                }

                $order = Order::create([
                    'user_id' => $request->user()->id,
                    'total_amount' => $totalAmount,
                    'shipping_address' => $request->shipping_address,
                    'shipping_phone' => $request->phone,
                    'payment_method' => 'cod',
                    'notes' => $request->notes,
                    'status' => 'pending',
                ]);

                foreach ($groupItems as $item) {
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $item['product']->id,
                        'quantity' => $item['quantity'],
                        'price' => $item['product']->price,
                    ]);

                    $item['product']->decrement('stock', $item['quantity']);
                }

                // $groupItems already holds this seller's products only, so no
                // extra queries are needed and no other seller's item is exposed.
                $summary = $this->orderSummary($groupItems);
                $customerName = $this->customerName($request->user());

                $this->createNotification(
                    $request->user()->id,
                    'Order placed',
                    'Order #' . $order->id . ': Your order for ' . $summary . ' was placed successfully.',
                    'order'
                );
                $this->createNotification(
                    $sellerId,
                    'New order received',
                    'Order #' . $order->id . ': ' . $customerName . ' ordered ' . $summary . '.',
                    'order'
                );

                // Queue push notifications to send after the transaction commits.
                $pushNotifications[] = [
                    'order' => $order,
                    'seller_id' => $sellerId,
                    'summary' => $summary,
                    'customer_name' => $customerName,
                ];

                $createdOrders[] = $order;
            }

            // Synchronize the authenticated customer's profile with the
            // checkout shipping information, atomically with the order
            // creation. This runs once (not per seller) and only touches the
            // authenticated user's own phone and address. If the transaction
            // rolls back for any reason (stock failure, order creation error,
            // etc.), this profile update rolls back too.
            $user = $request->user();
            if ($request->filled('phone')) {
                $user->phone = $request->phone;
            }
            if ($request->filled('shipping_address')) {
                $user->address = $request->shipping_address;
            }
            if ($user->isDirty()) {
                $user->save();
            }

            return [$createdOrders, $pushNotifications];
        });

        [$createdOrders, $pushNotifications] = $orders;

        // Send push notifications only after the DB transaction has committed.
        // Push failures are swallowed so they never cause the order to fail.
        try {
            foreach ($pushNotifications as $push) {
                $orderData = [
                    'order_id' => (string) $push['order']->id,
                    'type' => 'order',
                ];

                // Customer confirmation push.
                $result = $this->fcm->sendToUser(
                    $push['order']->user,
                    [
                        'title' => 'Order placed',
                        'body' => 'Your order for ' . $push['summary'] . ' was placed successfully.',
                    ],
                    $orderData
                );
                $this->fcm->removeInvalidTokens($push['order']->user, $result['invalid_tokens'] ?? []);

                // Seller new-order push.
                $seller = \App\Models\User::find($push['seller_id']);
                if ($seller) {
                    $result = $this->fcm->sendToUser(
                        $seller,
                        [
                            'title' => 'New order received',
                            'body' => $push['customer_name'] . ' ordered ' . $push['summary'] . '.',
                        ],
                        $orderData
                    );
                    $this->fcm->removeInvalidTokens($seller, $result['invalid_tokens'] ?? []);
                }
            }
        } catch (Exception $e) {
            Log::warning('FCM new-order push failed: ' . $e->getMessage());
        }

        $orders = Order::with(['user', 'items.product'])
            ->whereIn('id', array_map(fn($order) => $order->id, $createdOrders))
            ->orderBy('id')
            ->get();

        return response()->json([
            'order' => $orders->first(),
            'orders' => $orders,
            'message' => 'Order created successfully'
        ], 201);
    }

    public function show(Request $request, $id)
    {
        $user = $request->user();
        $order = Order::with(['user', 'items.product.seller'])->findOrFail($id);

        if (!$user->isAdmin()) {
            if ($user->isSeller()) {
                $sellerProductIds = Product::where('seller_id', $user->id)->pluck('id');
                $orderHasSellerProducts = OrderItem::where('order_id', $order->id)
                    ->whereIn('product_id', $sellerProductIds)
                    ->exists();
                if (!$orderHasSellerProducts) {
                    return response()->json(['message' => 'Forbidden'], 403);
                }
            } elseif ($order->user_id !== $user->id) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        return response()->json($order);
    }

    public function updateStatus(Request $request, $id)
    {
        $user = $request->user();

        if ($user->role === 'seller' && $user->seller_status === 'pending') {
            return response()->json([
                'message' => 'Your account is pending administrator approval.'
            ], 403);
        }

        $order = Order::findOrFail($id);
        
        // Order status flow: pending → processing → shipped → delivered → completed
        $allowedStatuses = ['pending', 'processing', 'shipped', 'delivered', 'completed', 'cancelled'];
        
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:' . implode(',', $allowedStatuses),
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $validTransitions = [
            'pending'    => ['processing'],
            'processing' => ['shipped'],
            'shipped'    => ['delivered'],
            'delivered'  => ['completed'],
            'completed'  => [],
            'cancelled'  => [],
        ];

        if (!in_array($request->status, $validTransitions[$order->status] ?? [])) {
            return response()->json([
                'message' => "Cannot transition from '{$order->status}' to '{$request->status}'"
            ], 400);
        }

        if ($user->role === 'customer') {
            return response()->json(['message' => 'Customers cannot update order status'], 403);
        }
        
        if ($user->isSeller()) {
            $sellerProductIds = Product::where('seller_id', $user->id)->pluck('id');
            $orderHasSellerProducts = OrderItem::where('order_id', $order->id)
                ->whereIn('product_id', $sellerProductIds)
                ->exists();
            
            if (!$orderHasSellerProducts) {
                return response()->json(['message' => 'Unauthorized - This order does not contain your products'], 403);
            }
        }

        $oldStatus = $order->status;

       \Log::info($request->all());

        $order->status = $request->status;
        $order->save();

        if ($request->status !== $oldStatus) {
            $statusMessages = [
                'processing' => 'is being processed',
                'shipped' => 'has been shipped',
                'delivered' => 'has been delivered',
                'completed' => 'has been completed',
                'cancelled' => 'has been cancelled',
            ];

            if (isset($statusMessages[$request->status])) {
                // Eager-load once (two queries) instead of per-item product lookups.
                $order->loadMissing('items.product');
                $summary = $this->orderSummary(
                    $order->items->map(fn ($item) => [
                        'product' => $item->product,
                        'quantity' => $item->quantity,
                    ])->all()
                );

                $this->createNotification(
                    $order->user_id,
                    'Order Update',
                    'Order #' . $order->id . ': ' . $summary . ' ' . $statusMessages[$request->status] . '.',
                    'order'
                );

                // Push notification to the customer on status change.
                try {
                    $result = $this->fcm->sendToUser(
                        $order->user,
                        [
                            'title' => 'Order ' . ucfirst($request->status),
                            'body' => 'Order #' . $order->id . ': ' . $summary . ' ' . $statusMessages[$request->status] . '.',
                        ],
                        [
                            'order_id' => (string) $order->id,
                            'type' => 'order_status',
                        ]
                    );
                    $this->fcm->removeInvalidTokens($order->user, $result['invalid_tokens'] ?? []);
                } catch (Exception $e) {
                    Log::warning('FCM status-change push failed: ' . $e->getMessage());
                }
            }

            if ($request->status === 'cancelled') {
                foreach ($order->items as $item) {
                    $item->product->increment('stock', $item->quantity);
                }
            }
        }

        return response()->json([
            'order' => $order->load(['user', 'items.product']),
            'message' => 'Order status updated successfully'
        ]);
    }

    public function cancel($id)
    {
        $order = Order::findOrFail($id);
        $user = request()->user();

        // Order owners (customers) keep their existing cancellation behaviour unchanged.
        $isOwner = $order->user_id === $user->id;

        if (!$isOwner) {
            // Sellers may cancel, but only orders that contain exclusively their own products.
            if (!$user->isSeller()) {
                return response()->json(['message' => 'Unauthorized'], 403);
            }

            if ($user->seller_status === 'pending') {
                return response()->json([
                    'message' => 'Your account is pending administrator approval.'
                ], 403);
            }

            $sellerProductIds = Product::where('seller_id', $user->id)
                ->pluck('id')
                ->map(fn ($productId) => (int) $productId)
                ->all();

            $orderProductIds = OrderItem::where('order_id', $order->id)
                ->pluck('product_id')
                ->map(fn ($productId) => (int) $productId)
                ->all();

            if (array_intersect($orderProductIds, $sellerProductIds) === []) {
                return response()->json([
                    'message' => 'Unauthorized - This order does not contain your products'
                ], 403);
            }

            // Multi-seller safety: never cancel an order that holds another seller's items.
            if (array_diff($orderProductIds, $sellerProductIds) !== []) {
                return response()->json([
                    'message' => 'This order contains items from another seller and cannot be cancelled.'
                ], 403);
            }
        }

        // Enforced server-side: only pending orders can be cancelled, by anyone.
        if ($order->status !== 'pending') {
            return response()->json(['message' => 'Cannot cancel order with status: ' . $order->status . '. Only pending orders can be cancelled.'], 400);
        }

        $order->update(['status' => 'cancelled']);

        $order->loadMissing('items.product');
        $summary = $this->orderSummary(
            $order->items->map(fn ($item) => [
                'product' => $item->product,
                'quantity' => $item->quantity,
            ])->all()
        );

        foreach ($order->items as $item) {
            $item->product->increment('stock', $item->quantity);
        }

        $this->createNotification(
            $order->user_id,
            'Order Cancelled',
            'Order #' . $order->id . ': ' . $summary . ' has been cancelled.',
            'order'
        );

        // Push notification on cancellation.
        try {
            $orderData = [
                'order_id' => (string) $order->id,
                'type' => 'order_status',
            ];

            if ($isOwner) {
                // Customer cancelled: notify affected sellers.
                $sellerIds = $order->items
                    ->map(fn ($item) => $item->product->seller_id)
                    ->unique();

                foreach ($sellerIds as $sellerId) {
                    $seller = \App\Models\User::find($sellerId);
                    if ($seller) {
                        $result = $this->fcm->sendToUser(
                            $seller,
                            [
                                'title' => 'Order cancelled',
                                'body' => 'Order #' . $order->id . ': ' . $summary . ' has been cancelled by the customer.',
                            ],
                            $orderData
                        );
                        $this->fcm->removeInvalidTokens($seller, $result['invalid_tokens'] ?? []);
                    }
                }
            } else {
                // Seller cancelled: notify the customer.
                $result = $this->fcm->sendToUser(
                    $order->user,
                    [
                        'title' => 'Order cancelled',
                        'body' => 'Order #' . $order->id . ': ' . $summary . ' has been cancelled by the seller.',
                    ],
                    $orderData
                );
                $this->fcm->removeInvalidTokens($order->user, $result['invalid_tokens'] ?? []);
            }
        } catch (Exception $e) {
            Log::warning('FCM cancellation push failed: ' . $e->getMessage());
        }

        return response()->json(['message' => 'Order cancelled successfully']);
    }

    public function archive(Request $request, $id)
    {
        // System admins only (route middleware enforces this as well).
        if (!$request->user() || !$request->user()->isSystemAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $order = Order::findOrFail($id);

        // Only cancelled orders may be archived — pending orders may still
        // require fulfilment and everything else is still in progress.
        if ($order->status !== 'cancelled') {
            return response()->json([
                'message' => 'Only cancelled orders can be archived. Current status: ' . $order->status . '.'
            ], 400);
        }

        // Duplicate submission guard.
        if ($order->archived_at !== null) {
            return response()->json([
                'message' => 'This order is already archived.'
            ], 400);
        }

        // Archive only stamps archived_at. No status, stock, payment or
        // notification changes, and nothing is ever deleted.
        $order->archived_at = now();
        $order->save();

        return response()->json([
            'order' => $order->load(['user', 'items.product']),
            'message' => 'Order archived successfully'
        ]);
    }

    public function destroy($id)
    {
        try {
            $order = Order::findOrFail($id);

            $order->items()->delete();
            $order->delete();

            return response()->json(['message' => 'Order deleted successfully']);

        } catch (\Exception $e) {
            return response()->json([
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ], 500);
        }
    }

    // First product name + quantity, then a count of any additional distinct
    // products. Items are already loaded by the caller, so this adds no queries.
    private function orderSummary(array $items): string
    {
        if (count($items) === 0) {
            return 'your items';
        }

        $first = $items[0];
        $name = trim((string) ($first['product']->name ?? ''));
        $name = $name !== '' ? $name : 'item';
        $quantity = (int) ($first['quantity'] ?? 1);
        $summary = $name . ' × ' . $quantity;

        $distinct = count(array_unique(array_map(
            fn ($item) => $item['product']->id,
            $items
        )));

        if ($distinct > 1) {
            $extra = $distinct - 1;
            $summary .= ' and ' . $extra . ' more ' . ($extra === 1 ? 'item' : 'items');
        }

        return $summary;
    }

    // Only the display name is used; email, phone and address are never included.
    private function customerName($user): string
    {
        $name = trim((string) ($user->name ?? ''));

        return $name !== '' ? $name : 'A customer';
    }

    private function createNotification($userId, $title, $message, $type)
    {
        Notification::create([
            'user_id' => $userId,
            'title' => $title,
            'message' => $message,
            'type' => $type,
            'is_read' => false,
        ]);
    }

    public function allStats(Request $request)
    {
        $user = $request->user();
        
        if (!$user->isAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        
        // NOTE: counts/sums below are all-time and intentionally include
        // archived orders (archived orders are still real financial records;
        // only admin *lists* hide them). Only recent_orders excludes them.
        return response()->json([
            'total_orders' => Order::count(),
            'total_revenue' => Order::whereIn('status', ['delivered', 'completed'])->sum('total_amount'),
            'pending_orders' => Order::where('status', 'pending')->count(),
            'status_breakdown' => [
                'pending' => Order::where('status', 'pending')->count(),
                'processing' => Order::where('status', 'processing')->count(),
                'shipped' => Order::where('status', 'shipped')->count(),
                'delivered' => Order::where('status', 'delivered')->count(),
                'completed' => Order::where('status', 'completed')->count(),
                'cancelled' => Order::where('status', 'cancelled')->count(),
            ],
            'recent_orders' => Order::with('user')->active()->latest()->limit(10)->get(),
        ]);
    }

    public function stats(Request $request)
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            // Counts include archived orders; only recent_orders hides them.
            return response()->json([
                'total_orders' => Order::count(),
                'total_sales' => Order::whereIn('status', ['delivered', 'completed'])->sum('total_amount'),
                'pending_orders' => Order::where('status', 'pending')->count(),
                'recent_orders' => Order::with('user')->active()->latest()->limit(5)->get(),
            ]);
        } elseif ($user->isSeller()) {
            $sellerProductIds = Product::where('seller_id', $user->id)->pluck('id');
            $orderItems = OrderItem::whereIn('product_id', $sellerProductIds)->get();
            
            return response()->json([
                'total_orders' => $orderItems->unique('order_id')->count(),
                'total_sales' => $orderItems->sum(function($item) {
                    return $item->price * $item->quantity;
                }),
                'pending_orders' => Order::whereHas('items', function($q) use ($sellerProductIds) {
                    $q->whereIn('product_id', $sellerProductIds);
                })->where('status', 'pending')->count(),
            ]);
        }

        return response()->json([
            'total_orders' => Order::where('user_id', $user->id)->count(),
            'total_spent' => Order::where('user_id', $user->id)->whereIn('status', ['delivered', 'completed'])->sum('total_amount'),
        ]);
    }
}