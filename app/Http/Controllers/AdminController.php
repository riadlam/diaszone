<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Order;
use App\Models\Coupon;
use App\Models\DigiflazzStatus;
use App\Models\GiveawayEntry;
use App\Models\VipResellerStatus;
use App\Services\VipResellerService;
use App\Services\TelegramService;
use App\Services\GiveawayTelegramNotifier;
use App\Services\FlashSaleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Seller\SellerStorefrontController;
use Illuminate\Support\Facades\Crypt;

class AdminController extends Controller
{
    /**
     * Show admin dashboard
     */
    public function dashboard()
    {
        // Get statistics from database
        // Calculate revenue from diamond_pack price_dzd
        $totalRevenue = Order::where('status', 'completed')
            ->with('diamondPack')
            ->get()
            ->sum(function ($order) {
                if (!$order->diamondPack) {
                    return 0;
                }
                $priceDzd = $order->diamondPack->price_dzd ?? ($order->diamondPack->price * 260);
                $discountPercentage = $order->diamondPack->discount_percentage ?? 0;
                $discountAmount = ($priceDzd * $discountPercentage) / 100;
                return $priceDzd - $discountAmount;
            });
        
        $todayRevenue = Order::where('status', 'completed')
            ->whereDate('created_at', today())
            ->with('diamondPack')
            ->get()
            ->sum(function ($order) {
                if (!$order->diamondPack) {
                    return 0;
                }
                $priceDzd = $order->diamondPack->price_dzd ?? ($order->diamondPack->price * 260);
                $discountPercentage = $order->diamondPack->discount_percentage ?? 0;
                $discountAmount = ($priceDzd * $discountPercentage) / 100;
                return $priceDzd - $discountAmount;
            });
        
        $monthlyRevenue = Order::where('status', 'completed')
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->with('diamondPack')
            ->get()
            ->sum(function ($order) {
                if (!$order->diamondPack) {
                    return 0;
                }
                $priceDzd = $order->diamondPack->price_dzd ?? ($order->diamondPack->price * 260);
                $discountPercentage = $order->diamondPack->discount_percentage ?? 0;
                $discountAmount = ($priceDzd * $discountPercentage) / 100;
                return $priceDzd - $discountAmount;
            });
        
        $stats = [
            'total_users' => User::count(),
            'total_orders' => Order::count(),
            'total_revenue' => $totalRevenue,
            'pending_orders' => Order::whereIn('status', ['pending', 'pending_flexy', 'pending_bmccp', 'pending_cryptopay', 'pending_confirmation'])->count(),
            'completed_orders' => Order::where('status', 'completed')->count(),
            'refunded_orders' => Order::where('status', 'refunded')->count(),
            'today_revenue' => $todayRevenue,
            'monthly_revenue' => $monthlyRevenue,
        ];

        // Recent users
        $recentUsers = User::latest()->take(5)->get();

        // Recent orders from database
        $recentOrders = Order::with(['user', 'diamondPack'])
            ->latest()
            ->take(5)
            ->get()
            ->map(function ($order) {
                $gameType = 'mobilelegends';
                $currencyText = 'Diamonds';
                $gameName = 'Mobile Legends';

                if ($order->diamondPack) {
                    $gameType = $order->diamondPack->game_type ?? 'mobilelegends';
                    if ($gameType === 'freefire') {
                        $currencyText = 'Diamonds';
                        $gameName = 'Free Fire';
                    } elseif ($gameType === 'pubgmobile' || $gameType === 'pubg_mobile') {
                        $currencyText = 'UC';
                        $gameName = 'PUBG Mobile';
                    } elseif ($gameType === 'honorofkings') {
                        $currencyText = 'Tokens';
                        $gameName = 'Honor of Kings';
                    } elseif ($gameType === 'bloodstrike') {
                        $currencyText = 'Golds';
                        $gameName = 'Blood Strike';
                    }
                }

                $packName = 'N/A';
                if ($order->diamondPack) {
                    $packName = $order->diamondPack->name ?? ($order->diamondPack->diamonds . ' ' . $currencyText);
                    if ($order->diamondPack->bonus_diamonds > 0) {
                        $packName .= ' + ' . $order->diamondPack->bonus_diamonds . ' Bonus';
                    }
                }

                // Calculate amount from price_dzd with discount
                $amount = 0;
                if ($order->diamondPack) {
                    $priceDzd = $order->diamondPack->price_dzd ?? ($order->diamondPack->price * 260);
                    $discountPercentage = $order->diamondPack->discount_percentage ?? 0;
                    $discountAmount = ($priceDzd * $discountPercentage) / 100;
                    $amount = $priceDzd - $discountAmount;
                }

                return [
                    'id' => $order->order_number,
                    'user' => $order->user->name ?? 'Guest',
                    'product' => $packName,
                    'amount' => $amount,
                    'status' => $order->status,
                    'date' => $order->created_at,
                ];
            });

        return view('admin.dashboard', compact('stats', 'recentUsers', 'recentOrders'));
    }

    /**
     * Show users management
     */
    public function users()
    {
        $users = User::latest()->paginate(20);
        return view('admin.users', compact('users'));
    }

    /**
     * Show orders management
     */
    public function orders(Request $request)
    {
        // Check if this is a DataTables AJAX request
        if ($request->ajax()) {
            return $this->getOrdersData($request);
        }
        
        // Regular page load - return view
        return view('admin.orders');
    }
    
    /**
     * Get orders data for DataTables (AJAX)
     */
    private function getOrdersData(Request $request)
    {
        // Get DataTables parameters
        $draw = $request->get('draw');
        $start = $request->get('start', 0);
        $length = $request->get('length', 10);
        $searchValue = $request->get('search')['value'] ?? '';
        $orderColumn = $request->get('order')[0]['column'] ?? 0;
        $orderDir = $request->get('order')[0]['dir'] ?? 'desc';
        
        // Get orders from database with relationships
        $ordersQuery = Order::with(['user', 'diamondPack']);
        
        // Apply search filter
        if (!empty($searchValue)) {
            $searchTerm = trim($searchValue);
            $searchTerm = preg_replace('/[^a-zA-Z0-9@._\s-]/', '', $searchTerm); // Sanitize
            
            $ordersQuery->where(function($q) use ($searchTerm) {
                $q->where('order_number', 'like', '%' . $searchTerm . '%')
                  ->orWhereHas('user', function($userQuery) use ($searchTerm) {
                      $userQuery->where('name', 'like', '%' . $searchTerm . '%')
                                ->orWhere('email', 'like', '%' . $searchTerm . '%');
                  })
                  ->orWhereHas('diamondPack', function($packQuery) use ($searchTerm) {
                      $packQuery->where('game_type', 'like', '%' . $searchTerm . '%')
                                ->orWhere('name', 'like', '%' . $searchTerm . '%');
                  });
            });
        }
        
        // Apply status filter if provided
        if ($request->has('status') && !empty($request->status)) {
            $ordersQuery->where('status', $request->status);
        }
        
        // Get total count before filtering
        $totalRecords = Order::count();
        $filteredRecords = $ordersQuery->count();
        
        // Apply ordering - default to created_at desc
        if ($orderColumn == 0) {
            $ordersQuery->orderBy('order_number', $orderDir);
        } elseif ($orderColumn == 1) {
            // Amount - join with diamond_packs
            $ordersQuery->join('diamond_packs', 'orders.diamond_pack_id', '=', 'diamond_packs.id')
                ->orderBy('diamond_packs.price_dzd', $orderDir)
                ->select('orders.*');
        } elseif ($orderColumn == 2) {
            $ordersQuery->orderBy('status', $orderDir);
        } elseif ($orderColumn == 3) {
            // Game - join with diamond_packs
            $ordersQuery->join('diamond_packs', 'orders.diamond_pack_id', '=', 'diamond_packs.id')
                ->orderBy('diamond_packs.game_type', $orderDir)
                ->select('orders.*');
        } else {
            $ordersQuery->orderBy('created_at', $orderDir);
        }
        
        // Get paginated results
        $orders = $ordersQuery->skip($start)->take($length)->get();
        
        // Transform orders for DataTables
        $data = $orders->map(function ($order) {
            $gameType = 'mobilelegends';
            $gameName = 'Mobile Legends';
            
            if ($order->diamondPack) {
                $gameType = $order->diamondPack->game_type ?? 'mobilelegends';
                if ($gameType === 'freefire') {
                    $gameName = 'Free Fire';
                } elseif ($gameType === 'pubgmobile' || $gameType === 'pubg_mobile') {
                    $gameName = 'PUBG Mobile';
                } elseif ($gameType === 'honorofkings') {
                    $gameName = 'Honor of Kings';
                } elseif ($gameType === 'bloodstrike') {
                    $gameName = 'Blood Strike';
                }
            }
            
            // Calculate amount from price_dzd with discount
            $amount = 0;
            if ($order->diamondPack) {
                $priceDzd = $order->diamondPack->price_dzd ?? ($order->diamondPack->price * 260);
                $discountPercentage = $order->diamondPack->discount_percentage ?? 0;
                $discountAmount = ($priceDzd * $discountPercentage) / 100;
                $amount = $priceDzd - $discountAmount;
            }
            
            // Status class
            $status = $order->status;
            $statusClass = 'text-gray-600';
            $statusText = ucfirst(str_replace('_', ' ', $status));
            
            if ($status === 'completed') {
                $statusClass = 'text-green-600';
            } elseif (in_array($status, ['pending', 'pending_flexy', 'pending_bmccp', 'pending_cryptopay', 'pending_confirmation'])) {
                $statusClass = 'text-yellow-600';
            } elseif ($status === 'sending') {
                $statusClass = 'text-blue-600';
            } elseif (in_array($status, ['cancelled', 'refunded'])) {
                $statusClass = 'text-red-600';
            }
            
            return [
                'id' => $order->order_number,
                'amount' => number_format(round($amount), 0) . ' DZD',
                'status' => '<span class="text-sm font-medium ' . $statusClass . '">' . $statusText . '</span>',
                'game' => $gameName,
                'action' => '<button onclick="viewOrder(\'' . $order->order_number . '\')" class="inline-flex items-center px-3 py-1.5 text-xs font-medium text-gray-700 bg-white border border-gray-300 rounded hover:bg-gray-50 transition-colors">View</button>',
            ];
        });
        
        return response()->json([
            'draw' => intval($draw),
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $filteredRecords,
            'data' => $data,
        ]);
    }

    /**
     * Show settings page
     */
    public function settings()
    {
        return view('admin.settings');
    }

    /**
     * Toggle user status
     */
    public function toggleUserStatus(Request $request, $id)
    {
        $user = User::findOrFail($id);
        
        // Prevent admin from deactivating themselves
        if ($user->id === Auth::id()) {
            Log::warning('Admin attempted to deactivate own account', [
                'admin_id' => Auth::id(),
                'admin_email' => Auth::user()->email,
                'target_user_id' => $user->id,
                'ip' => $request->ip(),
            ]);
            return back()->with('error', 'You cannot deactivate your own account.');
        }

        $oldStatus = $user->status;
        $user->status = $user->status === 'active' ? 'inactive' : 'active';
        $user->save();

        // Log critical admin action
        Log::info('Admin toggled user status', [
            'admin_id' => Auth::id(),
            'admin_email' => Auth::user()->email,
            'target_user_id' => $user->id,
            'target_user_email' => $user->email,
            'old_status' => $oldStatus,
            'new_status' => $user->status,
            'ip' => $request->ip(),
        ]);

        return back()->with('success', "User status updated to {$user->status}.");
    }

    /**
     * Get order details by order number
     */
    public function getOrderDetails($orderNumber)
    {
        $order = Order::with([
            'user', 
            'diamondPack', 
            'flexy', 
            'bmccp', 
            'cryptopay',
            'chargilyStatus',
            'vipResellerStatuses' => function($query) {
                $query->latest(); // Get most recent first
            }
        ])
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        $gameType = 'mobilelegends';
        $currencyText = 'Diamonds';
        $gameName = 'Mobile Legends';
        
        if ($order->diamondPack) {
            $gameType = $order->diamondPack->game_type ?? 'mobilelegends';
            if ($gameType === 'freefire') {
                $currencyText = 'Diamonds';
                $gameName = 'Free Fire';
            } elseif ($gameType === 'pubgmobile' || $gameType === 'pubg_mobile') {
                $currencyText = 'UC';
                $gameName = 'PUBG Mobile';
            } elseif ($gameType === 'honorofkings') {
                $currencyText = 'Tokens';
                $gameName = 'Honor of Kings';
            } elseif ($gameType === 'bloodstrike') {
                $currencyText = 'Golds';
                $gameName = 'Blood Strike';
            }
            
            $packName = $order->diamondPack->name ?? ($order->diamondPack->diamonds . ' ' . $currencyText);
            if ($order->diamondPack->bonus_diamonds > 0) {
                $packName .= ' + ' . $order->diamondPack->bonus_diamonds . ' Bonus';
            }
        } else {
            $packName = 'N/A';
        }
        
        // Calculate amount from price_dzd with discount
        $amount = 0;
        if ($order->diamondPack) {
            $priceDzd = $order->diamondPack->price_dzd ?? ($order->diamondPack->price * 260);
            $discountPercentage = $order->diamondPack->discount_percentage ?? 0;
            $discountAmount = ($priceDzd * $discountPercentage) / 100;
            $amount = $priceDzd - $discountAmount;
        }

        // Prepare payment information
        $paymentInfo = [];
        
        // Chargily Payment Info
        if ($order->chargilyStatus) {
            $chargily = $order->chargilyStatus;
            $paymentInfo['chargily'] = [
                'checkout_id' => $chargily->checkout_id,
                'status' => $chargily->status,
                'event_type' => $chargily->event_type,
                'amount' => $chargily->amount,
                'fees' => $chargily->fees,
                'payment_method' => $chargily->payment_method,
                'created_at' => $chargily->created_at->format('M d, Y H:i'),
                'updated_at' => $chargily->updated_at->format('M d, Y H:i'),
            ];
        }
        
        // Provider Status Info (get latest)
        if ($order->vipResellerStatuses && $order->vipResellerStatuses->count() > 0) {
            $vipStatus = $order->vipResellerStatuses->first();
            $paymentInfo['vip_reseller'] = [
                'trxid' => $vipStatus->trxid,
                'status' => $vipStatus->status,
                'data' => $vipStatus->data,
                'zone' => $vipStatus->zone,
                'service' => $vipStatus->service,
                'note' => $vipStatus->note,
                'price' => $vipStatus->price,
                'created_at' => $vipStatus->created_at->format('M d, Y H:i'),
                'updated_at' => $vipStatus->updated_at->format('M d, Y H:i'),
            ];
        }
        
        // Flexy Payment Info
        if ($order->flexy) {
            $flexy = $order->flexy;
            $paymentInfo['flexy'] = [
                'id' => $flexy->id,
                'status' => $flexy->status,
                'receipt_image' => $flexy->receipt_image ? asset($flexy->receipt_image) : null,
                'created_at' => $flexy->created_at->format('M d, Y H:i'),
                'updated_at' => $flexy->updated_at->format('M d, Y H:i'),
            ];
        }
        
        // BMCCP Payment Info (old Chargily v1)
        if ($order->bmccp) {
            $bmccp = $order->bmccp;
            $paymentInfo['bmccp'] = [
                'id' => $bmccp->id,
                'status' => $bmccp->status,
                'invoice_number' => $bmccp->invoice_number,
                'receipt_image' => $bmccp->receipt_image ? asset($bmccp->receipt_image) : null,
                'notes' => $bmccp->notes,
                'created_at' => $bmccp->created_at->format('M d, Y H:i'),
                'updated_at' => $bmccp->updated_at->format('M d, Y H:i'),
            ];
        }
        
        // Cryptopay Payment Info
        if ($order->cryptopay) {
            $cryptopay = $order->cryptopay;
            $paymentInfo['cryptopay'] = [
                'id' => $cryptopay->id,
                'payment_id' => $cryptopay->payment_id,
                'transaction_id' => $cryptopay->transaction_id,
                'status' => $cryptopay->status,
                'amount' => $cryptopay->amount,
                'currency' => $cryptopay->currency,
                'created_at' => $cryptopay->created_at->format('M d, Y H:i'),
                'updated_at' => $cryptopay->updated_at->format('M d, Y H:i'),
            ];
        }

        return response()->json([
            'order' => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'user_name' => $order->user->name ?? 'Guest',
                'user_email' => $order->user->email ?? 'N/A',
                'game_name' => $gameName,
                'pack_name' => $packName,
                'amount' => $amount,
                'status' => $order->status,
                'created_at' => $order->created_at->format('M d, Y H:i'),
                'updated_at' => $order->updated_at->format('M d, Y H:i'),
                'user_id_ml' => $order->user_id_ml,
                'zone_id_ml' => $order->zone_id_ml,
                'player_id_ff' => $order->player_id_ff,
                'player_id_pubg' => $order->player_id_pubg,
                'player_id_hok' => $order->player_id_hok,
                'user_id_bs' => $order->user_id_bs,
                'server_bs' => $order->server_bs,
                'notes' => $order->notes,
                'flexy_id' => $order->flexy_id,
                'bmccp_id' => $order->bmccp_id,
                'cryptopay_id' => $order->cryptopay_id,
                'chargily_status_id' => $order->chargily_status_id,
                'payment_info' => $paymentInfo,
            ]
        ]);
    }

    /**
     * List orders pending flexy verification
     */
    public function flexyApprovals(Request $request)
    {
        $orders = Order::with(['seller', 'diamondPack'])
            ->where('status', 'pending_flexy_verification')
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return view('admin.flexy-approvals', compact('orders'));
    }

    /**
     * Approve a Flexy order (mark processing and try to process)
     */
    public function approveFlexy(Request $request, $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->firstOrFail();
        if ($order->status !== 'pending_flexy_verification') {
            return back()->with('error', 'Order not in pending flexy state.');
        }

        $order->status = 'processing';
        $order->save();

        // Try to process seller order (deduct wallet, complete)
        try {
            $processed = SellerStorefrontController::processSellerOrder($order);
            if ($processed) {
                $order->status = 'completed';
                // Credit seller profit if applicable
                try { if ($order->seller_id && !$order->seller_profit_paid) { $order->creditSellerProfit(); } } catch (\Throwable $e) { Log::warning('Admin: Failed to credit seller profit after flexy approval', ['order_id'=>$order->id,'error'=>$e->getMessage()]); }
            } else {
                $order->status = 'failed';
            }
            $order->save();
            return back()->with('success', 'Flexy order processed and updated.');
        } catch (\Exception $e) {
            Log::error('Failed to approve flexy order', ['order' => $order->id, 'error' => $e->getMessage()]);
            return back()->with('error', 'Failed to process order.');
        }
    }

    /**
     * Reject a Flexy order (mark failed)
     */
    public function rejectFlexy(Request $request, $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->firstOrFail();
        if (!in_array($order->status, ['pending_flexy_verification'])) {
            return back()->with('error', 'Order not in pending flexy state.');
        }

        $order->status = 'failed';
        $order->save();

        return back()->with('success', 'Flexy order rejected and marked failed.');
    }

    /**
     * Update order status
     * Only processes recharge if:
     * 1. Old status was 'pending_confirmation'
     * 2. New status is 'completed'
     * 3. Order has flexy_id (not null) - meaning it's a Flexy payment
     * 4. Update is from admin dashboard UI
     */
    public function updateOrderStatus(Request $request, $orderNumber)
    {
        $request->validate([
            'status' => 'required|in:pending,pending_flexy,pending_bmccp,pending_cryptopay,pending_confirmation,sending,completed,cancelled,refunded,failed',
            'from_admin' => 'sometimes|boolean', // Flag to ensure this is from admin dashboard
        ]);

        // Load order with relationships (support multi-item / VIP orders)
        $order = Order::with([
            'diamondPack',
            'orderItems.diamondPack',
            'orderItems.vipResellerPack',
            'vipResellerPack',
        ])->where('order_number', $orderNumber)->firstOrFail();
        $oldStatus = $order->status;
        $newStatus = $request->status;
        
        // Update order status
        $order->status = $newStatus;
        $order->save();

        // Send Telegram notification for important status changes (skip pending_flexy)
        if ($newStatus !== 'pending_flexy' && in_array($newStatus, ['pending_confirmation', 'sending', 'completed'])) {
            try {
                // Load order with all relationships for multi-item / VIP orders
                $order->load([
                    'diamondPack',
                    'orderItems.diamondPack',
                    'orderItems.vipResellerPack.category',
                    'vipResellerPack.category',
                    'user',
                    'seller',
                ]);
                $message = TelegramService::formatOrderMessage($order);
                // Add confirm button only for pending_confirmation orders
                $addButton = ($newStatus === 'pending_confirmation');
                $messageId = TelegramService::sendMessage($message, $addButton);
                if ($messageId) {
                    $order->tlg_message_id = $messageId;
                    $order->save();
                }
            } catch (\Exception $e) {
                Log::error('Telegram notification failed for admin status update', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Reload order to get fresh data including flexy_id
        $order->refresh();

        // Broadcast status update so clients can react in realtime
        // No realtime broadcasting; webhook updates DB and clients should check DB when appropriate

        // Log critical admin action
        Log::info('Admin updated order status', [
            'admin_id' => Auth::id(),
            'admin_email' => Auth::user()->email,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'ip' => $request->ip(),
        ]);

        $message = "Order status updated from " . ucfirst(str_replace('_', ' ', $oldStatus)) . " to " . ucfirst(str_replace('_', ' ', $newStatus));
        
        // CRITICAL: Only process recharge if ALL conditions are met:
        // 1. Old status was 'pending_confirmation'
        // 2. New status is 'completed'
        // 3. Order has flexy_id (not null) - confirms it's a Flexy payment
        // 4. Update is from admin dashboard (from_admin flag or route check)
        $isFromAdmin = $request->has('from_admin') ? (bool)$request->from_admin : true; // Default to true for admin routes
        $hasFlexyId = !is_null($order->flexy_id);
        
        if ($oldStatus === 'pending_confirmation' && $newStatus === 'completed' && $hasFlexyId && $isFromAdmin) {
            Log::info('Processing recharge - All conditions met', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'flexy_id' => $order->flexy_id,
                'from_admin' => $isFromAdmin,
            ]);
            
            $rechargeResult = $this->processRecharge($order);

            // VIP digital fulfill leaves order as "sending" until provider success.
            $order->refresh();

            if ($rechargeResult['success']) {
                $message .= ". Recharge processed successfully.";
                if (($rechargeResult['status'] ?? null) === 'waiting' || $order->status === 'sending') {
                    $message .= ' Order is Processing (awaiting VIP delivery).';
                }
            } else {
                $message .= ". Warning: " . $rechargeResult['message'];
            }
        } else {
            // Log why recharge was skipped
            if ($oldStatus === 'pending_confirmation' && $newStatus === 'completed') {
                Log::info('Recharge skipped - Conditions not met', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'has_flexy_id' => $hasFlexyId,
                    'flexy_id' => $order->flexy_id,
                    'from_admin' => $isFromAdmin,
                    'reason' => !$hasFlexyId ? 'No flexy_id' : (!$isFromAdmin ? 'Not from admin' : 'Unknown'),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'order' => [
                'order_number' => $order->order_number,
                'status' => $order->status,
            ]
        ]);
    }

    /**
     * Process recharge for completed orders
     * This method is ONLY called when:
     * - Old status was 'pending_confirmation'
     * - New status is 'completed'
     * - Order has flexy_id (not null)
     * - Update is from admin dashboard
     */
    private function processRecharge(Order $order)
    {
        try {
            // A single success must not block the rest of a multi-quantity order.
            // Only skip when every required unit is already submitted.
            if (! $this->orderTopupsStillNeeded($order)) {
                Log::info('Recharge skipped: all required top-ups already submitted', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                ]);
                return [
                    'success' => true,
                    'status' => $order->allPackTopupsDelivered() ? 'success' : 'waiting',
                    'message' => 'Recharge already submitted',
                ];
            }
            
            // Double-check flexy_id exists (safety check)
            if (is_null($order->flexy_id)) {
                Log::error('Recharge aborted: flexy_id is null', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                ]);
                return [
                    'success' => false,
                    'message' => 'Order does not have flexy_id. Recharge aborted.',
                ];
            }

            $order->load(['orderItems.vipResellerPack', 'vipResellerPack', 'orderItems.diamondPack']);
            if ($order->vipreseller_pack_id || $order->orderItems->contains(fn ($i) => $i->vipreseller_pack_id)) {
                return app(\App\Services\VipResellerFulfillmentService::class)->fulfillPaidOrder($order);
            }

            // Only process Mobile Legends orders for now
            // Support both single-pack and multi-item orders
            $hasOrderItems = $order->orderItems && $order->orderItems->count() > 0;
            
            if ($hasOrderItems) {
                // Multi-item order: get game type from first order item
                $order->load('orderItems.diamondPack');
                $firstItem = $order->orderItems->first();
                $gameType = ($firstItem && $firstItem->diamondPack) ? ($firstItem->diamondPack->game_type ?? 'mobilelegends') : 'mobilelegends';
            } elseif ($order->diamondPack) {
                // Legacy single-pack order
                $gameType = $order->diamondPack->game_type ?? 'mobilelegends';
            } else {
                Log::error('Recharge aborted: No diamond pack or order items found', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                ]);
                return [
                    'success' => false,
                    'message' => 'Order has no diamond pack or order items. Cannot determine game type.',
                ];
            }
            
            // Determine which provider to use
            $useDigiflazz = \App\Support\GameProvider::usesDigiflazz($gameType);
            
            // For non-Digiflazz games, use Item4Gamer
            if (!$useDigiflazz) {
                // Use Item4Gamer for other games
                if (!config('services.item4gamer.api_key') && !env('ITEM4GAMER_API_KEY')) {
                    Log::error('Flexy recharge: Item4Gamer not configured', ['order_id' => $order->id]);
                    return ['success' => false, 'message' => 'Item4Gamer not configured'];
                }
                
                // Item4Gamer implementation would go here
                return ['success' => false, 'message' => 'Item4Gamer recharge not yet implemented for Flexy'];
            }

            // Handle Digiflazz games
            if ($gameType === 'mobilelegends') {
                // Check if user_id_ml and zone_id_ml are set
                if (empty($order->user_id_ml) || empty($order->zone_id_ml)) {
                    Log::warning('Recharge skipped: Missing user_id_ml or zone_id_ml', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'user_id_ml' => $order->user_id_ml,
                        'zone_id_ml' => $order->zone_id_ml,
                    ]);
                    return [
                        'success' => false,
                        'message' => 'Missing User ID or Zone ID for Mobile Legends',
                    ];
                }

                // STEP 1: Validate nickname BEFORE processing recharge (Mobile Legends only)
                Log::info('Validating nickname before recharge', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'user_id_ml' => $order->user_id_ml,
                    'zone_id_ml' => $order->zone_id_ml,
                ]);

                $vipReseller = app(VipResellerService::class);
                $nicknameValidation = $vipReseller->checkNickname($order->user_id_ml, $order->zone_id_ml);

                if ($nicknameValidation['result'] !== true) {
                    Log::error('Recharge aborted: Nickname validation failed', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'user_id_ml' => $order->user_id_ml,
                        'zone_id_ml' => $order->zone_id_ml,
                        'validation_message' => $nicknameValidation['message'] ?? 'Unknown error',
                    ]);
                    return [
                        'success' => false,
                        'message' => 'Nickname validation failed: ' . ($nicknameValidation['message'] ?? 'Invalid User ID or Zone ID'),
                    ];
                }

                // Nickname validation successful - log the nickname
                $nickname = $nicknameValidation['data'] ?? 'Unknown';
                Log::info('Nickname validation successful - Proceeding with recharge', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'user_id_ml' => $order->user_id_ml,
                    'zone_id_ml' => $order->zone_id_ml,
                    'nickname' => $nickname,
                ]);
            } elseif ($gameType === 'pubg_mobile' || $gameType === 'pubgmobile') {
                // PUBG Mobile: Digiflazz customer_no is UID (save_id or player_id_pubg).
                if (empty($order->save_id) && empty($order->player_id_pubg)) {
                    Log::warning('Recharge skipped: Missing PUBG Mobile player ID', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'save_id' => $order->save_id,
                        'player_id_pubg' => $order->player_id_pubg,
                    ]);
                    return [
                        'success' => false,
                        'message' => 'Missing Player ID for PUBG Mobile',
                    ];
                }
                if (empty($order->save_id) && ! empty($order->player_id_pubg)) {
                    $order->save_id = $order->player_id_pubg;
                    $order->save();
                }
            } elseif (\App\Support\GameProvider::isGenshinImpact($gameType)) {
                if (empty($order->save_id) || empty($order->server)) {
                    Log::warning('Recharge skipped: Missing Genshin Impact UID or server', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'save_id' => $order->save_id,
                        'server' => $order->server,
                    ]);
                    return [
                        'success' => false,
                        'message' => 'Missing UID or Server for Genshin Impact',
                    ];
                }
                $normalized = \App\Support\GameProvider::normalizeGenshinServer($order->server);
                if ($normalized && $normalized !== $order->server) {
                    $order->server = $normalized;
                    $order->save();
                }
            } elseif ($gameType === 'honorofkings') {
                if (empty($order->player_id_hok) && empty($order->save_id)) {
                    Log::warning('Recharge skipped: Missing Honor of Kings player ID', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                    ]);
                    return [
                        'success' => false,
                        'message' => 'Missing Player ID for Honor of Kings',
                    ];
                }
                if (empty($order->player_id_hok) && ! empty($order->save_id)) {
                    $order->player_id_hok = $order->save_id;
                    $order->save();
                }
            } elseif ($gameType === 'bloodstrike') {
                if (empty($order->user_id_bs) && empty($order->save_id)) {
                    Log::warning('Recharge skipped: Missing Blood Strike user ID', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                    ]);
                    return [
                        'success' => false,
                        'message' => 'Missing User ID for Blood Strike',
                    ];
                }
                if (empty($order->user_id_bs) && ! empty($order->save_id)) {
                    $order->user_id_bs = $order->save_id;
                    $order->save();
                }
            } elseif ($gameType === 'freefire') {
                // Free Fire: Check if player_id_ff is set
                if (empty($order->player_id_ff)) {
                    Log::warning('Recharge skipped: Missing player_id_ff for Free Fire', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'player_id_ff' => $order->player_id_ff,
                    ]);
                    return [
                        'success' => false,
                        'message' => 'Missing Player ID for Free Fire',
                    ];
                }
                // Free Fire doesn't need nickname validation
            } elseif ($gameType === 'punishinggrayraven') {
                // Punishing Gray Raven: Check if save_id and server are set
                if (empty($order->save_id) || empty($order->server)) {
                    Log::warning('Recharge skipped: Missing save_id or server for Punishing Gray Raven', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'save_id' => $order->save_id,
                        'server' => $order->server,
                    ]);
                    return [
                        'success' => false,
                        'message' => 'Missing User ID (save_id) or Server for Punishing Gray Raven',
                    ];
                }
                // Punishing Gray Raven doesn't need nickname validation
            } elseif ($gameType === 'wutheringwaves') {
                // Wuthering Waves: Check if save_id and server are set
                if (empty($order->save_id) || empty($order->server)) {
                    Log::warning('Recharge skipped: Missing save_id or server for Wuthering Waves', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'save_id' => $order->save_id,
                        'server' => $order->server,
                    ]);
                    return [
                        'success' => false,
                        'message' => 'Missing User ID (save_id) or Server for Wuthering Waves',
                    ];
                }
                // Wuthering Waves doesn't need nickname validation
            }

            // Get package code (for multi-item orders, we'll use first item's code as primary)
            $packageCode = null;
            if ($hasOrderItems && $firstItem && $firstItem->diamondPack) {
                $packageCode = $firstItem->diamondPack->code ?? null;
            } elseif ($order->diamondPack) {
                $packageCode = $order->diamondPack->code ?? null;
            }
            
            if (empty($packageCode)) {
                $vipCode = null;
                if ($hasOrderItems && $firstItem && $firstItem->diamondPack) {
                    $vipCode = $firstItem->diamondPack->usesVipReseller() ? $firstItem->diamondPack->vip_reseller_code : null;
                } elseif ($order->diamondPack?->usesVipReseller()) {
                    $vipCode = $order->diamondPack->vip_reseller_code;
                }

                if ($vipCode) {
                    $packageCode = $vipCode;
                }
            }

            if (empty($packageCode)) {
                Log::warning('Recharge skipped: Missing package code', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'diamond_pack_id' => $order->diamond_pack_id,
                ]);
                return [
                    'success' => false,
                    'message' => 'Package code not found',
                ];
            }

            // STEP 2: Call provider API to recharge
            // Multi-item order support with price validation
            if (config('services.digiflazz.username') || env('DIGIFLAZZ_USERNAME')) {
                $result = ['result' => false, 'message' => 'No provider calls made'];
                
                // Atomic multi-quantity submission with proper locking
                DB::transaction(function () use (&$result, &$order) {
                    // Lock the order to prevent concurrent modifications
                    $orderLocked = Order::where('id', $order->id)->lockForUpdate()->first();
                    if (!$orderLocked) {
                        Log::error('Admin: Failed to lock order for Digiflazz submission', ['order_id' => $order->id]);
                        return;
                    }

                    $orderLocked->load('orderItems.diamondPack');
                    
                    // SECURITY: Re-calculate and validate prices before top-up to prevent manipulation
                    $hasOrderItems = $orderLocked->orderItems && $orderLocked->orderItems->count() > 0;
                    
                    if ($hasOrderItems) {
                        // Multi-item order: validate each item
                        $totalOriginalPrice = 0;
                        $totalDiscount = 0;
                        $totalFinalPrice = 0;
                        $priceValidationErrors = [];
                        
                        foreach ($orderLocked->orderItems as $orderItem) {
                            $pack = $orderItem->diamondPack;
                            
                            // Re-calculate prices from current pack data
                            $unitPriceDzd = $pack->price_dzd ?? ($pack->price * 260);
                            $discountPercentage = $pack->discount_percentage ?? 0;
                            $quantity = max(1, (int)$orderItem->quantity);
                            
                            $subtotalDzd = $unitPriceDzd * $quantity;
                            $discountAmount = ($unitPriceDzd * $discountPercentage / 100) * $quantity;
                            $totalDzd = $subtotalDzd - $discountAmount;
                            
                            // Validate prices (within 1 DZD tolerance)
                            $storedTotal = (float)$orderItem->total_dzd;
                            $calculatedTotal = (float)$totalDzd;
                            $priceDiff = abs($storedTotal - $calculatedTotal);
                            
                            if ($priceDiff > 1.0) {
                                $priceValidationErrors[] = [
                                    'order_item_id' => $orderItem->id,
                                    'pack_id' => $pack->id,
                                    'stored_price' => $storedTotal,
                                    'calculated_price' => $calculatedTotal,
                                    'difference' => $priceDiff
                                ];
                            }
                            
                            $totalOriginalPrice += $subtotalDzd;
                            $totalDiscount += $discountAmount;
                            // Note: totalDzd here is per-item total (after pack discount, before coupon)
                        }
                        
                        if (!empty($priceValidationErrors)) {
                            Log::error('Admin: Price validation failed', [
                                'order_id' => $orderLocked->id,
                                'errors' => $priceValidationErrors
                            ]);
                            $result = ['result' => false, 'message' => 'Price validation failed'];
                            return;
                        }
                        
                        // Apply coupon discount if order has a coupon
                        $orderDiscountAmount = 0;
                        $calculatedFinalPrice = $totalOriginalPrice - $totalDiscount; // After pack discounts
                        
                        if ($orderLocked->coupon_id) {
                            $orderLocked->load('coupon');
                            if ($orderLocked->coupon) {
                                // Coupon on list price only — do not stack pack sale %.
                                $couponDiscountInfo = $orderLocked->coupon->calculateDiscount($totalOriginalPrice);
                                $orderDiscountAmount = $couponDiscountInfo['discount_amount'];
                                $calculatedFinalPrice = max(0, (float) $couponDiscountInfo['final_amount']);
                                
                                Log::info('Admin: Coupon discount recalculated', [
                                    'order_id' => $orderLocked->id,
                                    'coupon_id' => $orderLocked->coupon_id,
                                    'original_total' => $totalOriginalPrice,
                                    'coupon_discount' => $orderDiscountAmount,
                                    'pack_discounts_ignored' => $totalDiscount,
                                    'calculated_final_price' => $calculatedFinalPrice
                                ]);
                            }
                        }
                        
                        // Flash sale: listed sale price is authoritative (not catalog sum of lines).
                        if ($orderLocked->isFlashSale()) {
                            try {
                                $flashCharge = app(FlashSaleService::class)->resolveChargeAmountDzd($orderLocked);
                            } catch (\Illuminate\Validation\ValidationException $e) {
                                Log::error('Admin: Flash sale amount validation failed', [
                                    'order_id' => $orderLocked->id,
                                    'errors' => $e->errors(),
                                ]);
                                $result = ['result' => false, 'message' => 'Flash sale price validation failed'];
                                return;
                            }

                            $orderLocked->loadMissing('flashSaleOffer');
                            $orderLocked->original_price = (float) ($orderLocked->flashSaleOffer?->original_price_dzd ?? $orderLocked->original_price ?? $totalOriginalPrice);
                            $orderLocked->discount_amount = max(0, (float) $orderLocked->original_price - $flashCharge);
                            $orderLocked->final_price = $flashCharge;
                            $orderLocked->save();
                        } else {
                            // Validate final order price (accounting for coupon discount)
                            $storedFinalPrice = (float)($orderLocked->final_price ?? 0);
                            $finalPriceDiff = abs($storedFinalPrice - $calculatedFinalPrice);
                            
                            if ($finalPriceDiff > 1.0) {
                                Log::error('Admin: Final price validation failed', [
                                    'order_id' => $orderLocked->id,
                                    'stored_final_price' => $storedFinalPrice,
                                    'calculated_final_price' => $calculatedFinalPrice,
                                    'difference' => $finalPriceDiff,
                                    'has_coupon' => !empty($orderLocked->coupon_id)
                                ]);
                                $result = ['result' => false, 'message' => 'Price validation failed'];
                                return;
                            }
                            
                            // Update order prices
                            $orderLocked->original_price = $totalOriginalPrice;
                            $orderLocked->discount_amount = $orderLocked->coupon_id
                                ? $orderDiscountAmount
                                : ($totalDiscount + $orderDiscountAmount);
                            $orderLocked->final_price = $calculatedFinalPrice;
                            $orderLocked->save();
                        }
                        
                        // Submit top-ups for each order_item
                        foreach ($orderLocked->orderItems as $orderItem) {
                            $submitted = $orderItem->digiflazzStatuses()->submittedOrPending()->count();
                            $remaining = max(0, $orderItem->quantity - $submitted);
                            
                $fulfillment = app(\App\Services\MlPackFulfillment::class);
                            $digService = app(\App\Services\DigiflazzService::class);
                            for ($i = 0; $i < $remaining; $i++) {
                                // Deterministic slot ref — retries must not create a new provider charge.
                                $slot = \App\Services\ProviderPlaceGuard::submittedCount($orderLocked, $orderItem->id);
                                if ($slot >= (int) $orderItem->quantity) {
                                    break;
                                }
                                $refId = \App\Services\ProviderPlaceGuard::slotRefId((int) $orderLocked->id, $orderItem->id, $slot);
                                $pack = $orderItem->diamondPack;
                                // Free Fire / PUBG / other Digiflazz games always use DigiflazzService.
                                // MlPackFulfillment VIP path is Mobile Legends + vip_reseller_code only.
                                $result = ($pack && $pack->usesVipReseller())
                                    ? $fulfillment->place($pack, $orderLocked, $orderItem->id, $refId)
                                    : $digService->placeOrderWithRefId($pack, $orderLocked, $refId, $orderItem->id);
                                
                                Log::info('Admin: Digiflazz placeOrder attempt', [
                                    'order_id' => $orderLocked->id,
                                    'order_item_id' => $orderItem->id,
                                    'pack_id' => $orderItem->diamond_pack_id,
                                    'remaining' => $remaining - ($i + 1),
                                    'result' => $result
                                ]);
                                
                                if ($i < $remaining - 1) {
                                    usleep(100000);
                                }
                            }
                        }
                    } else {
                        // Legacy single-pack order
                        $required = isset($orderLocked->quantity) ? (int)$orderLocked->quantity : 1;
                        
                        // Re-calculate and validate price for legacy orders
                        $pack = $orderLocked->diamondPack;
                        $unitPriceDzd = $pack->price_dzd ?? ($pack->price * 260);
                        $discountPercentage = $pack->discount_percentage ?? 0;
                        $quantity = max(1, $required);
                        
                        $subtotalDzd = $unitPriceDzd * $quantity;
                        $packDiscountAmount = ($unitPriceDzd * $discountPercentage / 100) * $quantity;
                        $calculatedFinal = $subtotalDzd - $packDiscountAmount; // After pack discount
                        
                        // Apply coupon discount if order has a coupon
                        $orderDiscountAmount = 0;
                        if ($orderLocked->coupon_id) {
                            $orderLocked->load('coupon');
                            if ($orderLocked->coupon) {
                                // Coupon on list price only — do not stack pack sale %.
                                $couponDiscountInfo = $orderLocked->coupon->calculateDiscount($subtotalDzd);
                                $orderDiscountAmount = $couponDiscountInfo['discount_amount'];
                                $calculatedFinal = max(0, (float) $couponDiscountInfo['final_amount']);
                                
                                Log::info('Admin: Coupon discount recalculated (legacy order)', [
                                    'order_id' => $orderLocked->id,
                                    'coupon_id' => $orderLocked->coupon_id,
                                    'original_total' => $subtotalDzd,
                                    'coupon_discount' => $orderDiscountAmount,
                                    'pack_discount_ignored' => $packDiscountAmount,
                                    'calculated_final_price' => $calculatedFinal
                                ]);
                            }
                        }
                        
                        // Flash sale single-line orders still use listed sale price.
                        if ($orderLocked->isFlashSale()) {
                            try {
                                $flashCharge = app(FlashSaleService::class)->resolveChargeAmountDzd($orderLocked);
                            } catch (\Illuminate\Validation\ValidationException $e) {
                                Log::error('Admin: Flash sale amount validation failed (legacy)', [
                                    'order_id' => $orderLocked->id,
                                    'errors' => $e->errors(),
                                ]);
                                $result = ['result' => false, 'message' => 'Flash sale price validation failed'];
                                return;
                            }

                            $orderLocked->loadMissing('flashSaleOffer');
                            $orderLocked->original_price = (float) ($orderLocked->flashSaleOffer?->original_price_dzd ?? $orderLocked->original_price ?? $subtotalDzd);
                            $orderLocked->discount_amount = max(0, (float) $orderLocked->original_price - $flashCharge);
                            $orderLocked->final_price = $flashCharge;
                            $orderLocked->save();
                        } else {
                            // Validate final price (accounting for coupon discount)
                            $storedFinal = (float)($orderLocked->final_price ?? 0);
                            $finalPriceDiff = abs($storedFinal - $calculatedFinal);
                            
                            if ($finalPriceDiff > 1.0) {
                                Log::error('Admin: Price validation failed (legacy order)', [
                                    'order_id' => $orderLocked->id,
                                    'stored_price' => $storedFinal,
                                    'calculated_price' => $calculatedFinal,
                                    'difference' => $finalPriceDiff,
                                    'has_coupon' => !empty($orderLocked->coupon_id),
                                    'coupon_discount' => $orderDiscountAmount
                                ]);
                                $result = ['result' => false, 'message' => 'Price validation failed'];
                                return;
                            }
                            
                            // Update order prices
                            $orderLocked->original_price = $subtotalDzd;
                            $orderLocked->discount_amount = $orderLocked->coupon_id
                                ? $orderDiscountAmount
                                : ($packDiscountAmount + $orderDiscountAmount);
                            $orderLocked->final_price = $calculatedFinal;
                            $orderLocked->save();
                        }
                        
                        // Submit top-ups (legacy logic)
                        $submitted = $orderLocked->digiflazzStatuses()->submittedOrPending()->count();
                        $remaining = max(0, $required - $submitted);
                        
                        $fulfillment = app(\App\Services\MlPackFulfillment::class);
                        $digService = app(\App\Services\DigiflazzService::class);
                        for ($i = 0; $i < $remaining; $i++) {
                            $pack = $orderLocked->diamondPack;
                            $result = ($pack && $pack->usesVipReseller())
                                ? $fulfillment->place($pack, $orderLocked)
                                : $digService->placeOrder($pack, $orderLocked);
                            Log::info('Admin: Digiflazz placeOrder attempt (legacy)', [
                                'order_id' => $orderLocked->id,
                                'attempt' => $i + 1,
                                'remaining' => $remaining - ($i + 1),
                                'result' => $result
                            ]);
                            
                            if ($i < $remaining - 1) {
                                usleep(100000);
                            }
                        }
                    }

                    $order = $orderLocked; // Update order reference
                });

                // Normalize result to expected shape used below
                // DigiflazzService returns ['result'=>bool, 'data'=>..., 'message'=>...]
                $apiData = $result['data'] ?? [];
                $apiStatus = $apiData['status'] ?? ($apiData['rc'] ?? ($result['message'] ?? null));
            } else {
                // Digiflazz is not configured. Only Mobile Legends packs with an
                // explicit VIP code may use VIP Reseller. Free Fire / PUBG / etc. never fall back to VIP.
                $vipPack = ($hasOrderItems && $firstItem && $firstItem->diamondPack)
                    ? $firstItem->diamondPack
                    : $order->diamondPack;
                if ($vipPack && $vipPack->usesVipReseller()) {
                    $fulfillment = app(\App\Services\MlPackFulfillment::class);
                    $qty = $hasOrderItems
                        ? max(1, (int) ($firstItem->quantity ?? 1))
                        : max(1, (int) ($order->quantity ?? 1));
                    $itemId = $hasOrderItems ? $firstItem->id : null;
                    $submitted = $itemId
                        ? $order->digiflazzStatuses()->where('order_item_id', $itemId)->submittedOrPending()->count()
                        : $order->digiflazzStatuses()->submittedOrPending()->count();
                    $remaining = max(0, $qty - $submitted);
                    $result = ['result' => false, 'message' => 'No VIP place attempts'];
                    for ($i = 0; $i < $remaining; $i++) {
                        $result = $fulfillment->place($vipPack, $order, $itemId);
                        if ($i < $remaining - 1) {
                            usleep(100000);
                        }
                    }
                } else {
                    Log::error('Recharge aborted: Digiflazz required for this game', [
                        'order_id' => $order->id,
                        'game_type' => $gameType,
                        'pack_id' => $vipPack?->id,
                    ]);

                    return [
                        'success' => false,
                        'message' => 'Digiflazz is not configured. Free Fire and other Digiflazz games cannot use VIP Reseller.',
                    ];
                }
                $apiData = $result['data'] ?? [];
                $apiStatus = $apiData['status'] ?? 'error';
            }

            // STEP 3: Normalize response and map status to our enum
            $apiData = $result['data'] ?? [];
            $apiStatus = $apiData['status'] ?? ($apiData['rc'] ?? ($result['message'] ?? null));

            // Determine which service this response came from. A VIP pack code wins over the Digiflazz default.
            $serviceUsed = (($result['provider'] ?? null) === 'vipreseller')
                ? 'vipreseller'
                : ((config('services.digiflazz.username') || env('DIGIFLAZZ_USERNAME')) ? 'digiflazz' : 'vipreseller');

            // Map API status to our enum (waiting, success, error), supporting Digiflazz codes
            if ($serviceUsed === 'digiflazz') {
                $rc = isset($apiData['rc']) ? (string)$apiData['rc'] : null;
                $status = 'error';
                $lowerStatus = strtolower((string)($apiData['status'] ?? $apiStatus));
                if ($lowerStatus === 'sukses' || $rc === '00') {
                    $status = 'success';
                } elseif ($lowerStatus === 'pending' || in_array($rc, ['03', '99'])) {
                    $status = 'waiting';
                } else {
                    $status = 'error';
                }
            } else {
                $status = match(strtolower((string)$apiStatus)) {
                    'waiting', 'processing' => 'waiting',
                    'success', 'completed', 'paid' => 'success',
                    default => 'error',
                };
            }
            
            // A timeout or an already-open VIP transaction is not a final failure.
            // Leave it waiting so the VIP status cron can update Telegram later.
            $awaitingVip = \App\Services\ProviderPlaceGuard::responseIsUncertain(
                (string) ($result['message'] ?? ''),
                (bool) ($result['uncertain'] ?? false)
            ) || app(\App\Services\VipResellerFulfillmentService::class)->hasOpenVipDelivery($order);

            if ($result['result'] !== true && ! $awaitingVip) {
                $status = 'error';
            } elseif ($awaitingVip && ! in_array($status, ['success', 'waiting'], true)) {
                $status = 'waiting';
            }

            // Prepare additional data (store full response and other fields)
            $additionalData = [
                'full_response' => $result,
                'balance' => $apiData['balance'] ?? null,
                'message' => $result['message'] ?? null,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ];

            // Save to vipreseller_status table (record either VIP or Digiflazz for admin view)
            $customerNo = $apiData['customer_no']
                ?? $apiData['data']
                ?? $order->player_id_ff
                ?? $order->save_id
                ?? $order->user_id_ml;
            $vipData = [
                'order_id' => $order->id,
                'trxid' => $apiData['trxid'] ?? null,
                'data' => $customerNo,
                'zone' => $apiData['zone'] ?? $order->zone_id_ml,
                // legacy `service` saved inside additional_data for compatibility
                'status' => $status,
                'note' => $apiData['note'] ?? ($apiData['message'] ?? ($result['message'] ?? null)),
                'price' => $apiData['price'] ?? null,
                'additional_data' => array_merge($additionalData, ['service' => $apiData['service'] ?? $packageCode ?? $serviceUsed]),
            ];

            // DigiflazzService already persists DigiflazzStatus; only upsert when we have a trxid/ref,
            // never insert an empty waiting/error placeholder that blocks retries.
            if (! empty($vipData['trxid'])) {
                $vipResellerStatus = VipResellerStatus::upsertByTrxid($vipData);
            } elseif (! empty($result['ref_id'])) {
                $vipResellerStatus = DigiflazzStatus::query()
                    ->where('ref_id', $result['ref_id'])
                    ->first();
                if ($vipResellerStatus) {
                    $vipResellerStatus->fill([
                        'order_id' => $order->id,
                        'status' => $status,
                        'message' => $vipData['note'],
                        'customer_no' => $customerNo,
                        'additional_data' => array_merge($vipResellerStatus->additional_data ?? [], $vipData['additional_data'] ?? []),
                    ])->save();
                } else {
                    $vipResellerStatus = VipResellerStatus::create(array_merge($vipData, [
                        'ref_id' => $result['ref_id'],
                        'customer_no' => $customerNo,
                    ]));
                }
            } else {
                $vipResellerStatus = DigiflazzStatus::query()
                    ->where('order_id', $order->id)
                    ->latest('id')
                    ->first() ?? VipResellerStatus::create($vipData);
            }

            Log::info('provider status saved', [
                'vipreseller_status_id' => $vipResellerStatus->id,
                'trxid' => $vipResellerStatus->trxid,
                'status' => $status,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ]);

            // Update order status based on VIP Reseller response
                $oldOrderStatus = $order->status;
            
            if ($status === 'waiting') {
                // VIP Reseller is processing - ensure order is "sending" (payment done, waiting for topup)
                    if ($oldOrderStatus !== 'sending') {
                    $order->status = 'sending';
                    $order->save();
                    Log::info('Order status updated to sending (VIP Reseller waiting)', [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'old_status' => $oldOrderStatus,
                            'new_status' => 'sending',
                            'provider status' => $status,
                    ]);
                    
                    // Credit seller profit if applicable
                    try {
                        if ($order->seller_id && !$order->seller_profit_paid) {
                            $order->creditSellerProfit();
                        }
                    } catch (\Exception $e) {
                        Log::warning('Admin: Failed to credit seller profit after VIP success', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                    }

                    // Update Telegram message if exists
                    if ($order->tlg_message_id) {
                        try {
                            $order->load('diamondPack', 'user', 'vipResellerStatuses');
                            $updatedMessage = TelegramService::formatOrderMessage($order);
                            $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '⏳ <b>Order Confirmed - Waiting for provider</b>', $updatedMessage);
                            TelegramService::editMessageText($order->tlg_message_id, $updatedMessage);
                        } catch (\Exception $e) {
                            Log::error('Failed to update Telegram message', [
                                'order_id' => $order->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }
            } elseif ($status === 'success') {
                // Fetch balance from VIP Reseller API when status becomes success - only for VIP Reseller service
                if ($serviceUsed === 'vipreseller') {
                    try {
                        $vipReseller = app(VipResellerService::class);
                        $profileResult = $vipReseller->getProfile();

                        if ($profileResult['result'] === true && isset($profileResult['data']['balance'])) {
                            $balance = (string) $profileResult['data']['balance'];
                            $vipResellerStatus->balance = $balance;
                            $additional = $vipResellerStatus->additional_data ?? [];
                            $additional['balance'] = $balance;
                            $vipResellerStatus->additional_data = $additional;
                            $vipResellerStatus->save();

                            Log::info('Balance fetched and saved for successful order', [
                                'provider status id' => $vipResellerStatus->id,
                                'order_id' => $order->id,
                                'balance' => $balance,
                            ]);
                        } else {
                            Log::warning('Failed to fetch balance from VIP Reseller API', [
                                'provider status id' => $vipResellerStatus->id,
                                'order_id' => $order->id,
                                'message' => $profileResult['message'] ?? 'Unknown error',
                            ]);
                        }
                    } catch (\Exception $e) {
                        Log::error('Error fetching balance from provider API', [
                            'provider status id' => $vipResellerStatus->id,
                            'order_id' => $order->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                } elseif ($serviceUsed === 'digiflazz') {
                    try {
                        $digService = app(\App\Services\DigiflazzService::class);
                        $saldo = $digService->cekSaldo();
                        if ($saldo['result'] === true && isset($saldo['deposit'])) {
                            $balance = (string) $saldo['deposit'];
                            $vipResellerStatus->balance = $balance;
                            $additional = $vipResellerStatus->additional_data ?? [];
                            $additional['balance'] = $balance;
                            $vipResellerStatus->additional_data = $additional;
                            $vipResellerStatus->save();

                            Log::info('Digiflazz balance fetched and saved for successful order', [
                                'provider status id' => $vipResellerStatus->id,
                                'order_id' => $order->id,
                                'balance' => $balance,
                            ]);
                        } else {
                            Log::warning('Failed to fetch balance from Digiflazz', [
                                'provider status id' => $vipResellerStatus->id,
                                'order_id' => $order->id,
                                'response' => $saldo,
                            ]);
                        }
                    } catch (\Exception $e) {
                        Log::error('Error fetching Digiflazz balance', [
                            'provider status id' => $vipResellerStatus->id,
                            'order_id' => $order->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
                
                // Provider success - set order to completed only after every required top-up succeeded.
                $order->loadMissing('orderItems.diamondPack', 'diamondPack');
                $hasVipPack = $order->orderItems->contains(fn ($item) => $item->diamondPack?->usesVipReseller())
                    || ($order->diamondPack && $order->diamondPack->usesVipReseller());
                if ($hasVipPack && ! $order->allPackTopupsDelivered()) {
                    if ($oldOrderStatus !== 'sending' && $oldOrderStatus !== 'completed') {
                        $order->status = 'sending';
                        $order->save();
                    }
                } elseif ($oldOrderStatus !== 'completed') {
                    $order->status = 'completed';
                    $order->save();
                    Log::info('Order status updated to completed (provider success)', [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'old_status' => $oldOrderStatus,
                            'new_status' => 'completed',
                            'provider status' => $status,
                    ]);
                    
                    // Update Telegram message if exists
                    if ($order->tlg_message_id) {
                        try {
                            $order->load('diamondPack', 'user', 'vipResellerStatuses');
                            $updatedMessage = TelegramService::formatOrderMessage($order);
                            $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '✅ <b>Order Confirmed & Completed</b>', $updatedMessage);
                            TelegramService::editMessageText($order->tlg_message_id, $updatedMessage);
                        } catch (\Exception $e) {
                            Log::error('Failed to update Telegram message', [
                                    'order_id' => $order->id,
                                    'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }
            } elseif ($status === 'error') {
                // Digiflazz/VIP terminal failure: mark failed when nothing was delivered and nothing is pending.
                $order->loadMissing('orderItems.diamondPack', 'diamondPack', 'digiflazzStatuses');
                $delivered = $order->allPackTopupsDelivered();
                $hasPendingDigi = $order->digiflazzStatuses()
                    ->pendingInFlight()
                    ->exists();
                $providerMessage = (string) ($apiData['message'] ?? $result['message'] ?? 'Provider error');
                $providerRc = isset($apiData['rc']) ? (string) $apiData['rc'] : null;
                $terminal = ! \App\Services\ProviderPlaceGuard::responseIsUncertain(
                    $providerMessage,
                    (bool) ($result['uncertain'] ?? false)
                ) && (
                    DigiflazzStatus::isTerminalFailure(
                        (string) ($apiData['status'] ?? 'error'),
                        $providerRc
                    ) || ($result['result'] ?? false) !== true
                );

                if (
                    $terminal
                    && ! $delivered
                    && ! $hasPendingDigi
                    && ! in_array($oldOrderStatus, ['completed', 'cancelled', 'refunded', 'failed'], true)
                ) {
                    $order->status = 'failed';
                    $order->notes = trim(($order->notes ?? '')."\nDigiflazz failed: {$providerMessage}".($providerRc ? " (RC {$providerRc})" : ''));
                    $order->save();

                    Log::warning('Order status updated to failed (provider terminal error)', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'old_status' => $oldOrderStatus,
                        'new_status' => 'failed',
                        'provider_status' => $status,
                        'rc' => $providerRc,
                        'message' => $providerMessage,
                    ]);

                    if ($order->tlg_message_id) {
                        try {
                            $order->load('diamondPack', 'user', 'vipResellerStatuses', 'orderItems.diamondPack');
                            $updatedMessage = TelegramService::formatOrderMessage($order);
                            TelegramService::editMessageText($order->tlg_message_id, $updatedMessage);
                        } catch (\Exception $e) {
                            Log::error('Failed to update Telegram message after Digiflazz failure', [
                                'order_id' => $order->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                } elseif ($oldOrderStatus === 'completed') {
                    // Rare: provider later reports error after we already completed — flag for attention.
                    $order->status = 'sending';
                    $order->save();
                    Log::warning('Order status updated to sending (provider error after completed)', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'old_status' => $oldOrderStatus,
                        'new_status' => 'sending',
                        'provider status' => $status,
                    ]);
                }
            }

            if ($result['result'] === true || $status === 'waiting') {
                Log::info($status === 'waiting' ? 'Recharge waiting for VIP Reseller' : 'Recharge successful', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'package_code' => $packageCode,
                    'user_id_ml' => $order->user_id_ml,
                    'zone_id_ml' => $order->zone_id_ml,
                    'trxid' => $vipResellerStatus->trxid,
                    'api_response' => $result,
                ]);
                
                return [
                    'success' => true,
                    'status' => $status === 'success' ? 'success' : 'waiting',
                    'message' => $status === 'waiting'
                        ? 'Waiting for VIP Reseller status update'
                        : 'Recharge processed successfully',
                    'data' => $result['data'] ?? null,
                    'trxid' => $vipResellerStatus->trxid,
                ];
            } else {
                Log::error('Recharge failed', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'package_code' => $packageCode,
                    'user_id_ml' => $order->user_id_ml,
                    'zone_id_ml' => $order->zone_id_ml,
                    'trxid' => $vipResellerStatus->trxid,
                    'api_response' => $result,
                ]);
                
                return [
                    'success' => false,
                    'status' => 'error',
                    'message' => $result['message'] ?? 'Recharge failed',
                    'trxid' => $vipResellerStatus->trxid ?? null,
                ];
            }
        } catch (\Exception $e) {
            $duplicateTrxid = str_contains($e->getMessage(), 'digiflazz_statuses_trxid_unique');
            if ($duplicateTrxid) {
                Log::warning('Recharge duplicate VIP transaction treated as already placed', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'error' => $e->getMessage(),
                ]);

                $this->linkDuplicateVipStatus($order, $e->getMessage());
                $order->refresh();
                $order->load('orderItems.diamondPack', 'diamondPack');
                if ($order->allPackTopupsDelivered()) {
                    $order->status = 'completed';
                    $order->save();

                    return [
                        'success' => true,
                        'status' => 'success',
                        'message' => 'Top-up already placed',
                    ];
                }

                if ($order->status !== 'completed') {
                    $order->status = 'sending';
                    $order->save();
                }

                return [
                    'success' => true,
                    'status' => 'waiting',
                    'message' => 'Top-up already placed',
                ];
            }

            Log::error('Recharge exception: ' . $e->getMessage(), [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'trace' => $e->getTraceAsString(),
            ]);
            
            // Try to save error status even if exception occurred
            try {
                VipResellerStatus::create([
                    'order_id' => $order->id,
                    'trxid' => null,
                    'data' => $order->user_id_ml ?? null,
                    'zone' => $order->zone_id_ml ?? null,
                    'status' => 'error',
                    'note' => TelegramService::humanProviderError('Exception: '.$e->getMessage()),
                    'price' => null,
                    'additional_data' => [
                        'exception' => $e->getMessage(),
                        'service' => $order->diamondPack ? ($order->diamondPack->code ?? null) : null,
                    ],
                ]);
            } catch (\Exception $saveException) {
                Log::error('Failed to save error status: ' . $saveException->getMessage());
            }
            
            return [
                'success' => false,
                'message' => TelegramService::humanProviderError('Error processing recharge: '.$e->getMessage()),
            ];
        }
    }

    /**
     * Attach the already-stored VIP transaction to this order after a duplicate insert.
     */
    private function linkDuplicateVipStatus(Order $order, string $error): void
    {
        if (! preg_match("/Duplicate entry '([^']+)'/", $error, $matches)) {
            return;
        }

        $status = VipResellerStatus::query()->where('trxid', $matches[1])->first();
        if (! $status) {
            return;
        }

        $order->loadMissing('orderItems');
        $item = $order->orderItems->first();
        $status->order_id = $status->order_id ?: $order->id;
        if (! $status->order_item_id && $item) {
            $status->order_item_id = $item->id;
            $status->diamond_pack_id = $status->diamond_pack_id ?: $item->diamond_pack_id;
        }
        $status->save();
    }

    /**
     * True when at least one required pack quantity has not been submitted yet.
     * Success on one unit must not hide the remaining quantity.
     */
    private function orderTopupsStillNeeded(Order $order): bool
    {
        $order->loadMissing('orderItems', 'diamondPack');

        $submitted = function ($query) {
            return $query->submittedOrPending()->count();
        };

        if ($order->orderItems->isNotEmpty()) {
            foreach ($order->orderItems as $item) {
                if (! $item->diamond_pack_id && ! $item->vipreseller_pack_id) {
                    continue;
                }
                $need = max(1, (int) $item->quantity);
                if ($submitted($item->digiflazzStatuses()) < $need) {
                    return true;
                }
            }

            return false;
        }

        $need = max(1, (int) ($order->quantity ?? 1));

        return $submitted($order->digiflazzStatuses()) < $need;
    }

    private function refreshFlexyTelegramMessage(Order $order, int $messageId, bool $removeKeyboard): void
    {
        try {
            $order->load([
                'diamondPack',
                'user',
                'vipResellerStatuses',
                'orderItems.diamondPack',
                'orderItems.vipResellerPack.category',
                'vipResellerPack.category',
            ]);
            $updatedMessage = TelegramService::formatOrderMessage($order);
            if ($order->status === 'completed') {
                $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '✅ <b>Order Confirmed & Completed</b>', $updatedMessage);
            } elseif ($order->status === 'sending') {
                $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '⏳ <b>Order Confirmed - Processing Recharge</b>', $updatedMessage);
            }
            TelegramService::editMessageText($messageId, $updatedMessage, $removeKeyboard);
        } catch (\Throwable $e) {
            Log::warning('Telegram: failed to refresh flexy confirm message', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Handle provider webhook for order status updates
     * 
     * Webhook receives status updates: waiting → processing → success/error
     * Signature verification: X-Client-Signature = md5(API_ID + API_KEY)
     */
    public function vipResellerWebhook(Request $request)
    {
        try {
            // STEP 0: IP Whitelist Check
            $allowedIPs = [
                '178.248.73.218', // provider webhook IP
            ];
            
            $clientIP = $request->ip();
            if (!in_array($clientIP, $allowedIPs)) {
                Log::warning('provider webhook: IP not whitelisted', [
                    'ip' => $clientIP,
                    'allowed_ips' => $allowedIPs,
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized IP',
                ], 403);
            }
            
            // Log incoming webhook request
            Log::info('provider webhook received', [
                'ip' => $request->ip(),
                'headers' => $request->headers->all(),
                'body' => $request->all(),
                'raw_body' => $request->getContent(),
            ]);

            // Verify signature
            $receivedSignature = $request->header('X-Client-Signature');
            $apiId = env('VIP_RESELLER_API_ID');
            $apiKey = env('VIP_RESELLER_API_KEY');
            $expectedSignature = md5($apiId . $apiKey);

            if (empty($receivedSignature) || $receivedSignature !== $expectedSignature) {
                Log::warning('provider webhook signature verification failed', [
                    'received_signature' => $receivedSignature,
                    'expected_signature' => $expectedSignature,
                    'ip' => $request->ip(),
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid signature',
                ], 401);
            }

            Log::info('provider webhook signature verified successfully');

            // Get webhook data
            $webhookData = $request->input('data', []);
            
            if (empty($webhookData)) {
                Log::warning('provider webhook: Empty data received', [
                    'request_data' => $request->all(),
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => 'Empty data',
                ], 400);
            }

            $trxid = $webhookData['trxid'] ?? null;
            $status = $webhookData['status'] ?? null;
            $data = $webhookData['data'] ?? null;
            $zone = $webhookData['zone'] ?? null;
            $service = $webhookData['service'] ?? null;
            $note = $webhookData['note'] ?? null;
            $price = $webhookData['price'] ?? null;

            if (empty($trxid)) {
                Log::warning('provider webhook: Missing trxid', [
                    'webhook_data' => $webhookData,
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => 'Missing trxid',
                ], 400);
            }

            // Map API status to our enum
            $mappedStatus = match(strtolower($status ?? '')) {
                'waiting', 'processing' => 'waiting',
                'success', 'completed', 'paid' => 'success',
                'error', 'failed', 'canceled' => 'error',
                default => 'waiting',
            };

            Log::info('provider webhook processing', [
                'trxid' => $trxid,
                'api_status' => $status,
                'mapped_status' => $mappedStatus,
                'data' => $data,
                'zone' => $zone,
            ]);

            // Find or create vipreseller_status record
            $vipResellerStatus = VipResellerStatus::where('trxid', $trxid)->first();

            if ($vipResellerStatus) {
                // Update existing record
                $oldStatus = $vipResellerStatus->status;
                
                $vipResellerStatus->update([
                    'status' => $mappedStatus,
                    'note' => $note ?? $vipResellerStatus->note,
                    'price' => $price ?? $vipResellerStatus->price,
                    'additional_data' => array_merge(
                        $vipResellerStatus->additional_data ?? [],
                        [
                            'webhook_update' => now()->toDateTimeString(),
                            'api_status' => $status,
                            'webhook_data' => $webhookData,
                        ]
                    ),
                ]);

                Log::info('provider status updated', [
                    'vipreseller_status_id' => $vipResellerStatus->id,
                    'trxid' => $trxid,
                    'old_status' => $oldStatus,
                    'new_status' => $mappedStatus,
                ]);

                // Fetch balance when status becomes success
                if ($mappedStatus === 'success' && $oldStatus !== 'success') {
                    // If this status belongs to Digiflazz, use Digiflazz cek-saldo endpoint
                    $serviceName = strtolower($vipResellerStatus->service ?? '');
                    if ((config('services.digiflazz.username') || env('DIGIFLAZZ_USERNAME')) && (str_contains($serviceName, 'digiflazz') || $serviceName === 'digiflazz')) {
                        try {
                            $digService = app(\App\Services\DigiflazzService::class);
                            $saldo = $digService->cekSaldo();
                            if ($saldo['result'] === true && isset($saldo['deposit'])) {
                                $balance = (string) $saldo['deposit'];
                                $vipResellerStatus->balance = $balance;
                                $additional = $vipResellerStatus->additional_data ?? [];
                                $additional['balance'] = $balance;
                                $vipResellerStatus->additional_data = $additional;
                                $vipResellerStatus->save();

                                Log::info('Digiflazz balance fetched and saved from webhook for successful order', [
                                    'vipreseller_status_id' => $vipResellerStatus->id,
                                    'trxid' => $trxid,
                                    'balance' => $balance,
                                ]);
                            } else {
                                Log::warning('Failed to fetch Digiflazz balance from webhook', [
                                    'vipreseller_status_id' => $vipResellerStatus->id,
                                    'trxid' => $trxid,
                                    'response' => $saldo,
                                ]);
                            }
                        } catch (\Exception $e) {
                            Log::error('Error fetching Digiflazz balance (webhook)', [
                                'vipreseller_status_id' => $vipResellerStatus->id,
                                'trxid' => $trxid,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    } else {
                        try {
                            $vipReseller = app(VipResellerService::class);
                            $profileResult = $vipReseller->getProfile();
                            
                            if ($profileResult['result'] === true && isset($profileResult['data']['balance'])) {
                                $balance = (string) $profileResult['data']['balance'];
                                $vipResellerStatus->balance = $balance;
                                $additional = $vipResellerStatus->additional_data ?? [];
                                $additional['balance'] = $balance;
                                $vipResellerStatus->additional_data = $additional;
                                $vipResellerStatus->save();
                                
                                Log::info('Balance fetched and saved from webhook for successful order', [
                                    'vipreseller_status_id' => $vipResellerStatus->id,
                                    'trxid' => $trxid,
                                    'balance' => $balance,
                                ]);
                            } else {
                                Log::warning('Failed to fetch balance from provider API (webhook)', [
                                    'vipreseller_status_id' => $vipResellerStatus->id,
                                    'trxid' => $trxid,
                                    'message' => $profileResult['message'] ?? 'Unknown error',
                                ]);
                            }
                        } catch (\Exception $e) {
                            Log::error('Error fetching balance from provider API (webhook)', [
                                'vipreseller_status_id' => $vipResellerStatus->id,
                                'trxid' => $trxid,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }

                // Update order status + parse digital delivery note
                app(\App\Services\VipResellerFulfillmentService::class)->applyStatusPayload($trxid, [
                    'status' => $status,
                    'note' => $note,
                    'message' => $note,
                    'price' => $price,
                    'data' => $data,
                    'service' => $service,
                ]);
            } else {
                // Create new record if not found
                // Try to find order from additional_data if available
                $orderId = null;
                if (isset($webhookData['additional_data']['order_id'])) {
                    $orderId = $webhookData['additional_data']['order_id'];
                } elseif (isset($webhookData['order_id'])) {
                    $orderId = $webhookData['order_id'];
                } else {
                    // Try to find order by user_id_ml and zone_id_ml (Mobile Legends)
                        $order = Order::where('user_id_ml', $data)
                        ->where('zone_id_ml', $zone)
                        ->whereIn('status', ['pending_confirmation', 'sending', 'completed'])
                        ->latest()
                        ->first();
                    
                    // If not found, try Free Fire by player_id_ff
                    if (!$order && !empty($data)) {
                        $order = Order::where('player_id_ff', $data)
                            ->whereIn('status', ['sending', 'completed'])
                            ->latest()
                            ->first();
                    }

                    // Digital VIP packs: match by customer email (data_no)
                    if (!$order && !empty($data)) {
                        $order = Order::where('customer_email', $data)
                            ->whereNotNull('vipreseller_pack_id')
                            ->whereIn('status', ['sending', 'completed'])
                            ->latest()
                            ->first();
                    }
                    
                    if ($order) {
                        $orderId = $order->id;
                    }
                }
                
                $vipResellerStatus = VipResellerStatus::upsertByTrxid([
                    'order_id' => $orderId,
                    'trxid' => $trxid,
                    'data' => $data,
                    'zone' => $zone,
                    'service' => $service,
                    'status' => $mappedStatus,
                    'note' => $note,
                    'price' => $price,
                    'additional_data' => [
                        'webhook_created' => now()->toDateTimeString(),
                        'api_status' => $status,
                        'webhook_data' => $webhookData,
                        'provider' => 'vipreseller',
                    ],
                ]);

                Log::info('provider status created from webhook', [
                    'vipreseller_status_id' => $vipResellerStatus->id,
                    'trxid' => $trxid,
                    'status' => $mappedStatus,
                ]);

                app(\App\Services\VipResellerFulfillmentService::class)->applyStatusPayload($trxid, [
                    'status' => $status,
                    'note' => $note,
                    'message' => $note,
                    'price' => $price,
                    'data' => $data,
                    'service' => $service,
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Webhook processed successfully',
                'trxid' => $trxid,
                'status' => $mappedStatus,
            ], 200);

        } catch (\Exception $e) {
            Log::error('provider webhook exception: ' . $e->getMessage(), [
                'request_data' => $request->all(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error processing webhook: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update order status from provider webhook based on status
     * Handles: waiting, success, error
     */
    private function updateOrderFromWebhook(VipResellerStatus $vipResellerStatus, array $webhookData)
    {
        try {
            // Get order using relationship
            $order = $vipResellerStatus->order;
            
            if (!$order) {
                // Try to find order by user_id_ml and zone_id_ml as fallback (Mobile Legends)
                $order = Order::where('user_id_ml', $vipResellerStatus->data)
                    ->where('zone_id_ml', $vipResellerStatus->zone)
                    ->whereIn('status', ['sending', 'completed'])
                    ->latest()
                    ->first();
                
                // If not found, try Free Fire by player_id_ff (no zone required)
                if (!$order && !empty($vipResellerStatus->data)) {
                    $order = Order::where('player_id_ff', $vipResellerStatus->data)
                        ->whereIn('status', ['sending', 'completed'])
                        ->latest()
                        ->first();
                }
                
                // If found, update the vipreseller_status with order_id
                if ($order) {
                    $vipResellerStatus->order_id = $order->id;
                    $vipResellerStatus->save();
                }
            }

            if ($order) {
                $oldOrderStatus = $order->status;
                $vipStatus = $vipResellerStatus->status;
                
                Log::info('Order found for provider webhook update', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'trxid' => $vipResellerStatus->trxid,
                    'provider_status' => $vipStatus,
                    'current_order_status' => $oldOrderStatus,
                ]);

                // Update order status based on provider webhook status
                // Flow: Chargily/Flexy paid → "sending" → provider webhook updates → final status
                
                if ($vipStatus === 'waiting') {
                    // Provider is processing the topup
                    // Set order status to "sending" (payment done, waiting for diamonds topup)
                    if ($oldOrderStatus !== 'sending') {
                        $order->status = 'sending';
                        $order->save();
                        
                        Log::info('Order status updated to sending (provider waiting - payment done, waiting for topup)', [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'old_status' => $oldOrderStatus,
                            'new_status' => 'sending',
                            'provider_status' => $vipStatus,
                        ]);
                        
                        // Update Telegram message if exists
                        if ($order->tlg_message_id) {
                            try {
                                $order->load('diamondPack', 'user');
                                $updatedMessage = TelegramService::formatOrderMessage($order);
                                $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '⏳ <b>Order Confirmed - Waiting for provider</b>', $updatedMessage);
                                TelegramService::editMessageText($order->tlg_message_id, $updatedMessage);
                            } catch (\Exception $e) {
                                Log::error('Failed to update Telegram message', [
                                    'order_id' => $order->id,
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        }
                    } else {
                        Log::info('Order status already sending (provider waiting)', [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'order_status' => $oldOrderStatus,
                            'provider_status' => $vipStatus,
                        ]);
                    }
                }
                elseif ($vipStatus === 'success') {
                    // Provider successfully delivered the topup
                    // Change order status to "completed" (everything done)
                    if ($oldOrderStatus !== 'completed') {
                        $order->status = 'completed';
                        $order->save();
                        
                        Log::info('Order status updated to completed (provider success - topup delivered)', [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'old_status' => $oldOrderStatus,
                            'new_status' => 'completed',
                            'provider_status' => $vipStatus,
                        ]);
                        
                        // Update Telegram message if exists
                        if ($order->tlg_message_id) {
                            try {
                                $order->load('diamondPack', 'user');
                                $updatedMessage = TelegramService::formatOrderMessage($order);
                                $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '✅ <b>Order Confirmed & Completed</b>', $updatedMessage);
                                TelegramService::editMessageText($order->tlg_message_id, $updatedMessage);
                            } catch (\Exception $e) {
                                Log::error('Failed to update Telegram message', [
                                    'order_id' => $order->id,
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        }
                    } else {
                        Log::info('Order status already completed (provider success)', [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'order_status' => $oldOrderStatus,
                            'provider_status' => $vipStatus,
                        ]);
                    }
                }
                elseif ($vipStatus === 'error') {
                    // Provider failed to deliver the topup
                    // Keep order as "sending" to indicate it needs attention (payment done, but topup failed)
                    if ($oldOrderStatus === 'completed') {
                        // Change from completed to sending (needs attention)
                        $order->status = 'sending';
                        $order->save();
                        
                        // Add error note to order
                        $errorNote = 'Provider topup error: ' . ($vipResellerStatus->note ?? 'Unknown error');
                        if (!empty($order->notes)) {
                            $order->notes = $order->notes . "\n" . $errorNote;
                        } else {
                            $order->notes = $errorNote;
                        }
                        $order->save();
                        
                        Log::warning('Order status updated to sending (provider error - payment done but topup failed, needs attention)', [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'old_status' => $oldOrderStatus,
                            'new_status' => 'sending',
                            'provider_status' => $vipStatus,
                            'provider_note' => $vipResellerStatus->note,
                        ]);
                    } else {
                        Log::warning('Provider topup error (order already in sending status)', [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'order_status' => $oldOrderStatus,
                            'provider_status' => $vipStatus,
                            'provider_note' => $vipResellerStatus->note,
                        ]);
                    }
                }
            } else {
                Log::info('No matching order found for provider webhook', [
                    'vipreseller_status_id' => $vipResellerStatus->id,
                    'data' => $vipResellerStatus->data,
                    'zone' => $vipResellerStatus->zone,
                    'trxid' => $vipResellerStatus->trxid,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Error updating order from provider webhook: ' . $e->getMessage(), [
                'vipreseller_status_id' => $vipResellerStatus->id,
                'trxid' => $vipResellerStatus->trxid,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }
    
    /**
     * Handle Telegram webhook (for button callbacks)
     */
    public function telegramWebhook(Request $request)
    {
        try {
            $data = $request->all();
            
            Log::info('Telegram webhook received', [
                'data' => $data,
            ]);
            
            // Handle callback query (button clicks)
            if (isset($data['callback_query'])) {
                $callbackQuery = $data['callback_query'];
                $callbackQueryId = $callbackQuery['id'];
                $callbackData = $callbackQuery['data'] ?? '';
                $message = $callbackQuery['message'] ?? null;
                $messageId = $message['message_id'] ?? null;
                $fromId = (string) ($callbackQuery['from']['id'] ?? '');
                $chatId = (string) ($message['chat']['id'] ?? '');

                if (! $this->isAuthorizedTelegramActor($fromId, $chatId)) {
                    Log::warning('Telegram webhook: unauthorized callback blocked', [
                        'from_id' => $fromId,
                        'chat_id' => $chatId,
                        'username' => $callbackQuery['from']['username'] ?? null,
                        'data' => $callbackData,
                    ]);
                    TelegramService::answerCallbackQuery($callbackQueryId, '❌ Unauthorized', true);

                    return response()->json(['ok' => true]);
                }

                if ($messageId) {
                    $messageId = TelegramService::primaryMessageId($chatId, (int) $messageId);
                    if ($messageId === null) {
                        TelegramService::answerCallbackQuery($callbackQueryId, '❌ Order not found', true);

                        return response()->json(['ok' => true]);
                    }
                }
                
                if ($callbackData === 'confirm_order' && $messageId) {
                    // Find order by tlg_message_id
                    $order = Order::with([
                        'diamondPack',
                        'user',
                        'orderItems.vipResellerPack',
                        'orderItems.diamondPack',
                        'vipResellerPack',
                        'vipResellerStatuses',
                    ])
                        ->where('tlg_message_id', $messageId)
                        ->first();
                    
                    if (!$order) {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            '❌ Order not found',
                            true
                        );
                        return response()->json(['ok' => true]);
                    }
                    
                    $order->load(['orderItems.diamondPack', 'orderItems.vipResellerPack', 'diamondPack']);
                    $stillNeeded = $this->orderTopupsStillNeeded($order);

                    // Check if order is already completed
                    if ($order->status === 'completed' || ($order->status === 'sending' && ! $stillNeeded)) {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            $order->status === 'completed'
                                ? '✅ Order is already completed'
                                : '⏳ Order already confirmed and processing',
                            true
                        );
                        $this->refreshFlexyTelegramMessage($order, (int) $messageId, true);
                        return response()->json(['ok' => true]);
                    }
                    
                    // Check conditions: pending_confirmation -> completed, has flexy_id
                    $oldStatus = $order->status;
                    $hasFlexyId = !is_null($order->flexy_id);
                    
                    if (! in_array($oldStatus, ['pending_confirmation', 'sending'], true) || ($oldStatus === 'sending' && ! $stillNeeded)) {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            '❌ Order status must be pending_confirmation',
                            true
                        );
                        return response()->json(['ok' => true]);
                    }
                    
                    if (!$hasFlexyId) {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            '❌ Order does not have Flexy payment',
                            true
                        );
                        return response()->json(['ok' => true]);
                    }

                    // Second tap / Telegram retry must not start another VIP send.
                    $confirmLock = Cache::lock('tg-confirm-order-'.$order->id, 180);
                    if (! $confirmLock->get()) {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            '⏳ Already processing — will not send twice',
                            true
                        );
                        $this->refreshFlexyTelegramMessage($order, (int) $messageId, true);

                        return response()->json(['ok' => true]);
                    }

                    try {
                    $order->refresh();
                    $order->load(['orderItems.diamondPack', 'orderItems.vipResellerPack', 'diamondPack', 'vipResellerPack']);
                    if ($order->status === 'completed' || ! $this->orderTopupsStillNeeded($order)) {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            '✅ Order already confirmed',
                            true
                        );
                        $this->refreshFlexyTelegramMessage($order, (int) $messageId, true);

                        return response()->json(['ok' => true]);
                    }

                    // Take the button off the message before the slow provider call.
                    $this->refreshFlexyTelegramMessage($order, (int) $messageId, true);

                    // Answer callback immediately
                    TelegramService::answerCallbackQuery(
                        $callbackQueryId,
                        '⏳ Processing order confirmation...',
                        false
                    );

                    // Process recharge (same logic as admin dashboard) — VIP + Digiflazz
                    $order->load(['orderItems.vipResellerPack', 'vipResellerPack', 'orderItems.diamondPack', 'diamondPack']);
                    $rechargeResult = $this->processRecharge($order);

                    // processRecharge() may already update DB status (e.g. to "sending" for pending provider response).
                    // Always refresh first so we don't overwrite DB changes with stale in-memory state.
                    $order->refresh();

                    // Decide order status based on recharge result
                    // If provider returned final success -> completed
                    // If provider returned waiting/pending -> sending (await webhook)
                    // If provider returned error -> keep pending_confirmation for VIP fail, else sending
                    $newStatus = $order->status; // default keep current DB status
                    if (isset($rechargeResult['status'])) {
                        if ($rechargeResult['status'] === 'success') {
                            $newStatus = 'completed';
                        } elseif ($rechargeResult['status'] === 'waiting') {
                            $newStatus = 'sending';
                        } elseif (($rechargeResult['success'] ?? false) === false) {
                            // A live VIP transaction must stay in sending for the status cron.
                            $newStatus = app(\App\Services\VipResellerFulfillmentService::class)->hasOpenVipDelivery($order)
                                ? 'sending'
                                : 'pending_confirmation';
                        } else {
                            $newStatus = 'sending';
                        }
                    } elseif (($rechargeResult['success'] ?? false) === false) {
                        $newStatus = ($oldStatus === 'sending') ? 'sending' : 'pending_confirmation';
                    }

                    if ($order->status !== $newStatus) {
                        $order->status = $newStatus;
                        $order->save();
                    }

                    Log::info('Telegram: Processing order confirmation', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'old_status' => $oldStatus,
                        'new_status' => $newStatus,
                        'tlg_message_id' => $messageId,
                        'recharge_result' => $rechargeResult,
                        'is_vip' => (bool) ($order->vipreseller_pack_id || $order->orderItems()->whereNotNull('vipreseller_pack_id')->exists()),
                    ]);
                    // If order completed after processing, credit seller profit
                    try {
                        if ($order->status === 'completed' && $order->seller_id && !$order->seller_profit_paid) {
                            $order->creditSellerProfit();
                        }
                    } catch (\Exception $e) {
                        Log::warning('Admin: Failed to credit seller profit after processing recharge', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                    }
                    $order->load([
                        'diamondPack',
                        'user',
                        'vipResellerStatuses',
                        'orderItems.diamondPack',
                        'orderItems.vipResellerPack.category',
                        'vipResellerPack.category',
                    ]);
                    
                    try {
                        $updatedMessage = TelegramService::formatOrderMessage($order);

                        if ($order->status === 'completed') {
                            $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '✅ <b>Order Confirmed & Completed</b>', $updatedMessage);
                        } elseif ($order->status === 'sending') {
                            $latestVipStatus = $order->vipResellerStatuses()->latest()->first();
                        $waitingForVip = $order->orderItems->contains(fn ($item) => $item->diamondPack?->usesVipReseller())
                            || ($order->diamondPack?->usesVipReseller() ?? false)
                            || (bool) $order->vipreseller_pack_id
                            || $order->orderItems->contains(fn ($item) => $item->vipreseller_pack_id);
                        if ($waitingForVip && $latestVipStatus && in_array(strtolower((string) $latestVipStatus->status), ['waiting', 'processing', 'pending'], true)) {
                            $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '⏳ <b>Order Confirmed - Waiting for VIP Reseller</b>', $updatedMessage);
                        } else {
                            $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '⏳ <b>Order Confirmed - Processing Recharge</b>', $updatedMessage);
                        }
                        } elseif ($order->status === 'pending_confirmation') {
                            $failMsg = e(TelegramService::humanProviderError((string) ($rechargeResult['message'] ?? 'Recharge failed')));
                            $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '⚠️ <b>Confirm failed — retry</b>', $updatedMessage);
                            $updatedMessage .= "\n\n⚠️ ".$failMsg;
                        }

                        $restoreConfirm = $order->status === 'pending_confirmation' && $this->orderTopupsStillNeeded($order);
                        TelegramService::editMessageText(
                            (int) $messageId,
                            $updatedMessage,
                            ! $restoreConfirm,
                            $restoreConfirm ? TelegramService::confirmOrderKeyboard() : null
                        );
                    } catch (\Throwable $e) {
                        Log::error('Telegram: confirm message update failed', [
                            'order_id' => $order->id,
                            'error' => $e->getMessage(),
                        ]);
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            'Top-up started, but the message could not be updated. Check the order.',
                            true
                        );
                    }

                    return response()->json(['ok' => true]);
                    } finally {
                        $confirmLock->release();
                    }
                } elseif ($callbackData === 'cancel_order' && $messageId) {
                    // Find order by tlg_message_id
                    $order = Order::with(['diamondPack', 'user'])
                        ->where('tlg_message_id', $messageId)
                        ->first();
                    
                    if (!$order) {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            '❌ Order not found',
                            true
                        );
                        return response()->json(['ok' => true]);
                    }
                    
                    // Check if order can be cancelled (not already completed or cancelled)
                    if ($order->status === 'completed') {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            '❌ Cannot cancel completed order',
                            true
                        );
                        return response()->json(['ok' => true]);
                    }
                    
                    if ($order->status === 'cancelled') {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            '✅ Order is already cancelled',
                            false
                        );
                        return response()->json(['ok' => true]);
                    }
                    
                    // Answer callback immediately
                    TelegramService::answerCallbackQuery(
                        $callbackQueryId,
                        '⏳ Cancelling order...',
                        false
                    );
                    
                    // Update order status to cancelled
                    $oldStatus = $order->status;
                    $order->status = 'cancelled';
                    $order->save();
                    
                    Log::info('Telegram: Order cancelled', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'old_status' => $oldStatus,
                        'new_status' => 'cancelled',
                        'tlg_message_id' => $messageId,
                    ]);
                    
                    // Update Telegram message
                    $order->load('diamondPack', 'user');
                    $updatedMessage = TelegramService::formatOrderMessage($order);
                    $updatedMessage = str_replace(
                        '🆕 <b>New Order Created</b>',
                        '❌ <b>Order Cancelled</b>',
                        $updatedMessage
                    );
                    
                    TelegramService::editMessageText($messageId, $updatedMessage);
                    
                    return response()->json(['ok' => true]);
                } elseif ($callbackData === 'view_receipt' && $messageId) {
                    // Find order by tlg_message_id
                    $order = Order::with(['diamondPack', 'user', 'flexy'])
                        ->where('tlg_message_id', $messageId)
                        ->first();
                    
                    if (!$order) {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            '❌ Order not found',
                            true
                        );
                        return response()->json(['ok' => true]);
                    }
                    
                    // Check if order has Flexy receipt
                    if (!$order->flexy || !$order->flexy->receipt_image) {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            '❌ Receipt not found for this order',
                            true
                        );
                        return response()->json(['ok' => true]);
                    }
                    
                    // Answer callback immediately
                    TelegramService::answerCallbackQuery(
                        $callbackQueryId,
                        '📄 Sending receipt...',
                        false
                    );
                    
                    // Construct receipt URL (format: https://diaszone.com/storage/flexy_receipts/{filename})
                    $receiptPath = $order->flexy->receipt_image;
                    // Generate full URL using asset() helper
                    $receiptUrl = asset($receiptPath);
                    
                    // Send receipt photo
                    $caption = "📄 <b>Receipt for Order:</b> {$order->order_number}\n";
                    $packName = 'N/A';
                    $amount = 0;
                    if ($order->diamondPack) {
                        $packName = $order->diamondPack->name ?? 'N/A';
                        $amount = $order->diamondPack->price_dzd ?? ($order->diamondPack->price * 260);
                    }
                    $caption .= "📦 <b>Pack:</b> " . $packName . "\n";
                    $caption .= "💰 <b>Amount:</b> " . number_format($amount, 0) . " DZD";
                    
                    TelegramService::sendPhoto($receiptUrl, $caption);
                    
                    Log::info('Telegram: Receipt sent', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'receipt_url' => $receiptUrl,
                    ]);
                    
                    return response()->json(['ok' => true]);
                } elseif (in_array($callbackData, ['gw_approve', 'gw_decline', 'gw_view_shot'], true) && $messageId) {
                    $entry = GiveawayEntry::query()
                        ->with(['user', 'giveaway', 'referrals.referredUser'])
                        ->where('tlg_message_id', $messageId)
                        ->first();

                    if (! $entry) {
                        TelegramService::answerCallbackQuery($callbackQueryId, '❌ Giveaway entry not found', true);

                        return response()->json(['ok' => true]);
                    }

                    if ($callbackData === 'gw_view_shot') {
                        if (! $entry->hasScreenshot()) {
                            TelegramService::answerCallbackQuery($callbackQueryId, '❌ Screenshot missing', true);

                            return response()->json(['ok' => true]);
                        }

                        TelegramService::answerCallbackQuery($callbackQueryId, '🖼 Sending screenshot...', false);
                        $caption = '🖼 Screenshot — entry #'.$entry->id.' — '.e((string) ($entry->user?->name ?? 'Player'));
                        $ok = TelegramService::sendPhotoFromDisk($entry->screenshot_path, $caption);
                        if (! $ok) {
                            TelegramService::answerCallbackQuery($callbackQueryId, '❌ Could not send screenshot', true);
                        }

                        return response()->json(['ok' => true]);
                    }

                    if ($entry->status !== GiveawayEntry::STATUS_PENDING) {
                        TelegramService::answerCallbackQuery(
                            $callbackQueryId,
                            $entry->status === GiveawayEntry::STATUS_APPROVED
                                ? '✅ Already approved'
                                : 'ℹ️ Entry is no longer pending',
                            true
                        );
                        app(GiveawayTelegramNotifier::class)->sync($entry);

                        return response()->json(['ok' => true]);
                    }

                    if ($callbackData === 'gw_approve') {
                        TelegramService::answerCallbackQuery($callbackQueryId, '✅ Approving entry...', false);
                        $entry->update([
                            'status' => GiveawayEntry::STATUS_APPROVED,
                            'decline_reason' => null,
                            'reviewed_at' => now(),
                            'reviewed_by' => null,
                        ]);
                        app(GiveawayTelegramNotifier::class)->sync($entry->fresh(['user', 'giveaway', 'referrals.referredUser']));

                        return response()->json(['ok' => true]);
                    }

                    TelegramService::answerCallbackQuery($callbackQueryId, '❌ Declining entry...', false);
                    $entry->update([
                        'status' => GiveawayEntry::STATUS_DECLINED,
                        'decline_reason' => 'Please check the giveaway conditions (like, follow, 5 tags screenshot) and try again.',
                        'reviewed_at' => now(),
                        'reviewed_by' => null,
                    ]);
                    app(GiveawayTelegramNotifier::class)->sync($entry->fresh(['user', 'giveaway', 'referrals.referredUser']));

                    return response()->json(['ok' => true]);
                }
            }
            
            // Handle text messages (commands)
            if (isset($data['message']['text'])) {
                $text = trim($data['message']['text']);
                $fromId = (string) ($data['message']['from']['id'] ?? '');
                $chatId = (string) ($data['message']['chat']['id'] ?? '');

                // CRITICAL: only the configured admin chat may run bot commands
                // (/coupon create, /profit, etc). Strangers DMing the bot must be ignored.
                if (! $this->isAuthorizedTelegramActor($fromId, $chatId)) {
                    Log::warning('Telegram webhook: unauthorized command blocked', [
                        'from_id' => $fromId,
                        'chat_id' => $chatId,
                        'username' => $data['message']['from']['username'] ?? null,
                        'text' => mb_substr($text, 0, 120),
                    ]);

                    return response()->json(['ok' => true]);
                }
                
                // Handle /profit command
                if ($text === '/profit' || strtolower($text) === 'profit') {
                    try {
                        // Get all completed orders that have successful Digiflazz statuses
                        // Note: Orders with status 'completed' already have all their Digiflazz statuses successful
                        // (an order can have multiple digiflazz_statuses records for the same order_id when quantity > 1)
                        // This filter ensures we only count orders processed via Digiflazz (not Item4Gamer)
                        $completedOrders = Order::where('status', 'completed')
                            ->with(['orderItems.diamondPack', 'diamondPack', 'digiflazzStatuses'])
                            ->get()
                            ->filter(function ($order) {
                                // Filter to only orders with at least one successful Digiflazz status
                                // (since status is 'completed', all Digiflazz statuses for this order are successful)
                                return $order->digiflazzStatuses()
                                    ->where(function ($q) {
                                        $q->whereRaw("LOWER(status) = 'sukses'")
                                          ->orWhere('rc', '00');
                                    })
                                    ->exists();
                            });
                        
                        if ($completedOrders->isEmpty()) {
                            TelegramService::sendMessage('💰 <b>Profit Report</b>\n\n❌ No completed orders with successful top-ups found.');
                            return response()->json(['ok' => true]);
                        }
                        
                        // Calculate total profit and revenue
                        $totalProfit = 0;
                        $totalRevenue = 0;
                        
                        foreach ($completedOrders as $order) {
                            $totalProfit += TelegramService::calculateOrderProfit($order);
                            $totalRevenue += TelegramService::calculateOrderRevenue($order);
                        }
                        
                        // Convert to EUR (1 EUR = 300 DZD)
                        $totalProfitEur = $totalProfit / 300;
                        $totalRevenueEur = $totalRevenue / 300;
                        
                        // Calculate profit percentage
                        $profitPercentage = $totalRevenue > 0 ? ($totalProfit / $totalRevenue) * 100 : 0;
                        
                        // Get date range
                        $firstOrder = $completedOrders->sortBy('created_at')->first();
                        $lastOrder = $completedOrders->sortByDesc('created_at')->first();
                        $firstDate = $firstOrder->created_at->format('Y-m-d');
                        $lastDate = $lastOrder->created_at->format('Y-m-d');
                        
                        // Calculate days difference
                        $firstDateObj = $firstOrder->created_at->startOfDay();
                        $lastDateObj = $lastOrder->created_at->startOfDay();
                        $daysDifference = $firstDateObj->diffInDays($lastDateObj);
                        
                        // Format message
                        $profitMessage = "💰 <b>Profit Report</b>\n\n";
                        $profitMessage .= "💵 <b>Total Profit:</b> " . number_format($totalProfit, 0) . " DZD (" . number_format($totalProfitEur, 2) . " EUR)\n";
                        $profitMessage .= "📊 <b>Total Revenue:</b> " . number_format($totalRevenue, 0) . " DZD (" . number_format($totalRevenueEur, 2) . " EUR)\n";
                        $profitMessage .= "📈 <b>Profit Percentage:</b> " . number_format($profitPercentage, 2) . "%\n";
                        $profitMessage .= "📦 <b>Total Orders:</b> " . $completedOrders->count() . "\n";
                        
                        if ($firstDate === $lastDate) {
                            $profitMessage .= "📅 <b>Date:</b> " . $firstDate . " (1 day)";
                        } else {
                            $profitMessage .= "📅 <b>Date Range:</b> " . $firstDate . " to " . $lastDate . " (" . ($daysDifference + 1) . " days)";
                        }
                        
                        // Send profit message
                        TelegramService::sendMessage($profitMessage);
                        
                        Log::info('Telegram: Profit calculated via /profit command', [
                            'total_orders' => $completedOrders->count(),
                            'total_profit_dzd' => $totalProfit,
                            'total_revenue_dzd' => $totalRevenue,
                            'date_range' => $firstDate . ' to ' . $lastDate,
                        ]);
                        
                        return response()->json(['ok' => true]);
                    } catch (\Exception $e) {
                        Log::error('Telegram: Error calculating profit from /profit command', [
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);
                        
                        TelegramService::sendMessage('❌ Error calculating profit. Please try again.');
                        return response()->json(['ok' => true]);
                    }
                }
                
                // Handle /topseller command
                if ($text === '/topseller' || strtolower($text) === 'topseller') {
                    try {
                        // Get top 5 best-selling diamond packs
                        // Aggregate quantities from both order_items (multi-item orders) and orders (single-item orders)
                        // Only count orders with status 'completed'
                        
                        // 1. Get quantities from order_items for multi-item orders
                        // Count orders with status 'completed' or 'success' (successful orders)
                        $orderItemsStats = \DB::table('order_items')
                            ->join('orders', 'order_items.order_id', '=', 'orders.id')
                            ->whereIn('orders.status', ['completed', 'success'])
                            ->select('order_items.diamond_pack_id', \DB::raw('SUM(order_items.quantity) as total_sold'))
                            ->groupBy('order_items.diamond_pack_id')
                            ->get()
                            ->keyBy('diamond_pack_id');
                        
                        // 2. Get quantities from orders table for single-item orders (orders without order_items)
                        $singleItemOrdersStats = \DB::table('orders')
                            ->leftJoin('order_items', function($join) {
                                $join->on('orders.id', '=', 'order_items.order_id');
                            })
                            ->whereIn('orders.status', ['completed', 'success'])
                            ->whereNull('order_items.id') // Orders without order_items
                            ->whereNotNull('orders.diamond_pack_id')
                            ->select('orders.diamond_pack_id', \DB::raw('SUM(COALESCE(orders.quantity, 1)) as total_sold'))
                            ->groupBy('orders.diamond_pack_id')
                            ->get()
                            ->keyBy('diamond_pack_id');
                        
                        // 3. Merge and aggregate totals by diamond_pack_id
                        $totals = [];
                        foreach ($orderItemsStats as $packId => $stat) {
                            $totals[$packId] = ($totals[$packId] ?? 0) + (int)$stat->total_sold;
                        }
                        foreach ($singleItemOrdersStats as $packId => $stat) {
                            $totals[$packId] = ($totals[$packId] ?? 0) + (int)$stat->total_sold;
                        }
                        
                        // 4. Sort by total sold (descending) and get top 5
                        arsort($totals);
                        $top5PackIds = array_slice(array_keys($totals), 0, 5, true);
                        
                        if (empty($top5PackIds)) {
                            TelegramService::sendMessage('📊 <b>Top Sellers</b>\n\n❌ No sales data available yet.');
                            return response()->json(['ok' => true]);
                        }
                        
                        // 5. Fetch diamond pack details
                        $diamondPacks = \App\Models\DiamondPack::whereIn('id', $top5PackIds)
                            ->get()
                            ->keyBy('id');
                        
                        // 6. Format message
                        $message = "🏆 <b>Top 5 Best Sellers</b>\n\n";
                        
                        $rank = 1;
                        foreach ($top5PackIds as $packId) {
                            $pack = $diamondPacks->get($packId);
                            if (!$pack) continue;
                            
                            $totalSold = $totals[$packId];
                            $packName = $pack->name ?? 'Unknown Pack';
                            
                            // Add medal emoji for top 3
                            $medal = '';
                            if ($rank === 1) $medal = '🥇';
                            elseif ($rank === 2) $medal = '🥈';
                            elseif ($rank === 3) $medal = '🥉';
                            else $medal = $rank . '.';
                            
                            $message .= "{$medal} <b>{$packName}</b>\n";
                            $message .= "   📦 Sold: <b>{$totalSold}</b> " . ($totalSold === 1 ? 'unit' : 'units') . "\n\n";
                            
                            $rank++;
                        }
                        
                        TelegramService::sendMessage($message);
                        
                        Log::info('Telegram: Top sellers retrieved via /topseller command', [
                            'top_5_pack_ids' => $top5PackIds,
                            'totals' => array_intersect_key($totals, array_flip($top5PackIds)),
                        ]);
                        
                        return response()->json(['ok' => true]);
                    } catch (\Exception $e) {
                        Log::error('Telegram: Error getting top sellers from /topseller command', [
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);
                        
                        TelegramService::sendMessage('❌ Error retrieving top sellers. Please try again.');
                        return response()->json(['ok' => true]);
                    }
                }
                
                // ==================== COUPON COMMANDS ====================
                
                // /coupon help - Show available commands
                if ($text === '/coupon' || $text === '/coupon help') {
                    $helpMessage = "🎟️ <b>Coupon Commands</b>\n\n";
                    $helpMessage .= "📝 <b>Create Coupon:</b> (max 99% — 100% free coupons are blocked)\n";
                    $helpMessage .= "<code>/coupon create CODE 10% all</code>\n";
                    $helpMessage .= "<code>/coupon create CODE 500dzd mlbb</code>\n";
                    $helpMessage .= "<code>/coupon create CODE 50% mlbb:5,10</code>\n\n";
                    $helpMessage .= "📋 <b>List Coupons:</b>\n";
                    $helpMessage .= "<code>/coupon list</code>\n\n";
                    $helpMessage .= "🔍 <b>View Coupon:</b>\n";
                    $helpMessage .= "<code>/coupon view CODE</code>\n\n";
                    $helpMessage .= "🚫 <b>Disable Coupon:</b>\n";
                    $helpMessage .= "<code>/coupon disable CODE</code>\n\n";
                    $helpMessage .= "✅ <b>Enable Coupon:</b>\n";
                    $helpMessage .= "<code>/coupon enable CODE</code>\n\n";
                    $helpMessage .= "🗑️ <b>Delete Coupon:</b>\n";
                    $helpMessage .= "<code>/coupon delete CODE</code>\n\n";
                    $helpMessage .= "📊 <b>Coupon Stats:</b>\n";
                    $helpMessage .= "<code>/coupon stats CODE</code>\n\n";
                    $helpMessage .= "⚙️ <b>Options:</b>\n";
                    $helpMessage .= "• <code>--max=10</code> Max total uses\n";
                    $helpMessage .= "• <code>--peruser=1</code> Max per user\n";
                    $helpMessage .= "• <code>--expires=7d</code> Expires in 7 days\n";
                    $helpMessage .= "• <code>--min=500</code> Min order amount";
                    
                    TelegramService::sendMessage($helpMessage);
                    return response()->json(['ok' => true]);
                }
                
                // /coupon create CODE DISCOUNT TARGET [options]
                if (preg_match('/^\/coupon create (\S+) (\d+)(%)?(dzd)? (.+)$/i', $text, $matches)) {
                    try {
                        $code = strtoupper(trim($matches[1]));
                        $discountValue = (float) $matches[2];
                        $isPercentage = !empty($matches[3]);
                        $isFixed = !empty($matches[4]);
                        $targetAndOptions = trim($matches[5]);
                        
                        // Check if coupon already exists
                        if (Coupon::where('code', $code)->exists()) {
                            TelegramService::sendMessage("❌ Coupon <code>{$code}</code> already exists.");
                            return response()->json(['ok' => true]);
                        }

                        // Hard ban: never allow 100% / free coupons via Telegram.
                        if ($isPercentage && $discountValue >= 100) {
                            TelegramService::sendMessage(
                                "❌ <b>Blocked:</b> 100% (free) coupons are disabled.\n"
                                .'Use at most <b>'.\App\Models\Coupon::MAX_PERCENTAGE_DISCOUNT.'%</b>.'
                            );

                            return response()->json(['ok' => true]);
                        }
                        
                        // Parse target and options
                        $parts = explode(' ', $targetAndOptions);
                        $target = strtolower($parts[0]); // all, mlbb, freefire, mlbb:5,10
                        
                        // Parse options
                        $options = [
                            'max_uses' => null,
                            'max_uses_per_user' => 1,
                            'expires_at' => null,
                            'min_order_amount' => null,
                        ];
                        
                        foreach ($parts as $part) {
                            if (preg_match('/^--max=(\d+)$/i', $part, $m)) {
                                $options['max_uses'] = (int) $m[1];
                            } elseif (preg_match('/^--peruser=(\d+)$/i', $part, $m)) {
                                $options['max_uses_per_user'] = (int) $m[1];
                            } elseif (preg_match('/^--expires=(\d+)([dhm])$/i', $part, $m)) {
                                $value = (int) $m[1];
                                $unit = strtolower($m[2]);
                                if ($unit === 'd') {
                                    $options['expires_at'] = now()->addDays($value);
                                } elseif ($unit === 'h') {
                                    $options['expires_at'] = now()->addHours($value);
                                } elseif ($unit === 'm') {
                                    $options['expires_at'] = now()->addMinutes($value);
                                }
                            } elseif (preg_match('/^--min=(\d+)$/i', $part, $m)) {
                                $options['min_order_amount'] = (float) $m[1];
                            }
                        }
                        
                        // Parse target
                        $appliesTo = 'all';
                        $allowedGames = null;
                        $allowedPackages = null;
                        
                        if ($target !== 'all') {
                            $appliesTo = 'specific';
                            
                            // Check if specific packages: mlbb:5,10,15
                            if (strpos($target, ':') !== false) {
                                list($game, $packages) = explode(':', $target, 2);
                                $allowedGames = [$game];
                                $allowedPackages = array_map('intval', explode(',', $packages));
                            } else {
                                // Just game: mlbb, freefire, pubg
                                $allowedGames = [$target];
                            }
                        }
                        
                        // Create coupon
                        $coupon = Coupon::create([
                            'code' => $code,
                            'discount_type' => $isPercentage ? 'percentage' : 'fixed',
                            'discount_value' => $discountValue,
                            'applies_to' => $appliesTo,
                            'allowed_games' => $allowedGames,
                            'allowed_packages' => $allowedPackages,
                            'max_uses' => $options['max_uses'],
                            'max_uses_per_user' => $options['max_uses_per_user'],
                            'expires_at' => $options['expires_at'],
                            'min_order_amount' => $options['min_order_amount'],
                            'is_active' => true,
                            'created_by' => 'Telegram',
                        ]);
                        
                        $discountText = $isPercentage ? "{$discountValue}%" : "{$discountValue} DZD";
                        $targetText = $target === 'all' ? 'All products' : $target;
                        
                        $successMessage = "✅ <b>Coupon Created!</b>\n\n";
                        $successMessage .= "🎟️ <b>Code:</b> <code>{$code}</code>\n";
                        $successMessage .= "💰 <b>Discount:</b> {$discountText}\n";
                        $successMessage .= "🎯 <b>Target:</b> {$targetText}\n";
                        if ($options['max_uses']) {
                            $successMessage .= "🔢 <b>Max Uses:</b> {$options['max_uses']}\n";
                        }
                        $successMessage .= "👤 <b>Per User:</b> {$options['max_uses_per_user']}\n";
                        if ($options['expires_at']) {
                            $successMessage .= "⏰ <b>Expires:</b> " . $options['expires_at']->format('Y-m-d H:i') . "\n";
                        }
                        if ($options['min_order_amount']) {
                            $successMessage .= "💵 <b>Min Order:</b> {$options['min_order_amount']} DZD";
                        }
                        
                        TelegramService::sendMessage($successMessage);
                        return response()->json(['ok' => true]);
                        
                    } catch (\Exception $e) {
                        Log::error('Telegram: Error creating coupon', ['error' => $e->getMessage()]);
                        TelegramService::sendMessage("❌ Error creating coupon: " . $e->getMessage());
                        return response()->json(['ok' => true]);
                    }
                }
                
                // /coupon list
                if ($text === '/coupon list') {
                    try {
                        $coupons = Coupon::orderBy('created_at', 'desc')->take(20)->get();
                        
                        if ($coupons->isEmpty()) {
                            TelegramService::sendMessage("📋 No coupons found.");
                            return response()->json(['ok' => true]);
                        }
                        
                        $listMessage = "📋 <b>Coupons List</b>\n\n";
                        
                        foreach ($coupons as $coupon) {
                            $status = $coupon->is_active ? '✅' : '❌';
                            $discountText = $coupon->discount_type === 'percentage' 
                                ? "{$coupon->discount_value}%" 
                                : "{$coupon->discount_value} DZD";
                            
                            $listMessage .= "{$status} <code>{$coupon->code}</code> - {$discountText}";
                            $listMessage .= " ({$coupon->used_count}";
                            if ($coupon->max_uses) {
                                $listMessage .= "/{$coupon->max_uses}";
                            }
                            $listMessage .= " uses)\n";
                        }
                        
                        TelegramService::sendMessage($listMessage);
                        return response()->json(['ok' => true]);
                        
                    } catch (\Exception $e) {
                        Log::error('Telegram: Error listing coupons', ['error' => $e->getMessage()]);
                        TelegramService::sendMessage("❌ Error listing coupons.");
                        return response()->json(['ok' => true]);
                    }
                }
                
                // /coupon view CODE
                if (preg_match('/^\/coupon view (\S+)$/i', $text, $matches)) {
                    try {
                        $code = strtoupper(trim($matches[1]));
                        $coupon = Coupon::where('code', $code)->first();
                        
                        if (!$coupon) {
                            TelegramService::sendMessage("❌ Coupon <code>{$code}</code> not found.");
                            return response()->json(['ok' => true]);
                        }
                        
                        $status = $coupon->is_active ? '✅ Active' : '❌ Disabled';
                        $discountText = $coupon->discount_type === 'percentage' 
                            ? "{$coupon->discount_value}%" 
                            : "{$coupon->discount_value} DZD";
                        
                        $viewMessage = "🎟️ <b>Coupon Details</b>\n\n";
                        $viewMessage .= "📝 <b>Code:</b> <code>{$coupon->code}</code>\n";
                        $viewMessage .= "📊 <b>Status:</b> {$status}\n";
                        $viewMessage .= "💰 <b>Discount:</b> {$discountText}\n";
                        $viewMessage .= "🎯 <b>Applies to:</b> {$coupon->applies_to}\n";
                        
                        if ($coupon->allowed_games) {
                            $viewMessage .= "🎮 <b>Games:</b> " . implode(', ', $coupon->allowed_games) . "\n";
                        }
                        if ($coupon->allowed_packages) {
                            $viewMessage .= "📦 <b>Packages:</b> " . implode(', ', $coupon->allowed_packages) . "\n";
                        }
                        
                        $viewMessage .= "🔢 <b>Used:</b> {$coupon->used_count}";
                        if ($coupon->max_uses) {
                            $viewMessage .= " / {$coupon->max_uses}";
                        }
                        $viewMessage .= "\n";
                        $viewMessage .= "👤 <b>Per User:</b> {$coupon->max_uses_per_user}\n";
                        
                        if ($coupon->min_order_amount) {
                            $viewMessage .= "💵 <b>Min Order:</b> {$coupon->min_order_amount} DZD\n";
                        }
                        if ($coupon->expires_at) {
                            $viewMessage .= "⏰ <b>Expires:</b> " . $coupon->expires_at->format('Y-m-d H:i') . "\n";
                        }
                        
                        $viewMessage .= "📅 <b>Created:</b> " . $coupon->created_at->format('Y-m-d H:i');
                        
                        TelegramService::sendMessage($viewMessage);
                        return response()->json(['ok' => true]);
                        
                    } catch (\Exception $e) {
                        Log::error('Telegram: Error viewing coupon', ['error' => $e->getMessage()]);
                        TelegramService::sendMessage("❌ Error viewing coupon.");
                        return response()->json(['ok' => true]);
                    }
                }
                
                // /coupon disable CODE
                if (preg_match('/^\/coupon disable (\S+)$/i', $text, $matches)) {
                    try {
                        $code = strtoupper(trim($matches[1]));
                        $coupon = Coupon::where('code', $code)->first();
                        
                        if (!$coupon) {
                            TelegramService::sendMessage("❌ Coupon <code>{$code}</code> not found.");
                            return response()->json(['ok' => true]);
                        }
                        
                        $coupon->is_active = false;
                        $coupon->save();
                        
                        TelegramService::sendMessage("🚫 Coupon <code>{$code}</code> has been disabled.");
                        return response()->json(['ok' => true]);
                        
                    } catch (\Exception $e) {
                        Log::error('Telegram: Error disabling coupon', ['error' => $e->getMessage()]);
                        TelegramService::sendMessage("❌ Error disabling coupon.");
                        return response()->json(['ok' => true]);
                    }
                }
                
                // /coupon enable CODE
                if (preg_match('/^\/coupon enable (\S+)$/i', $text, $matches)) {
                    try {
                        $code = strtoupper(trim($matches[1]));
                        $coupon = Coupon::where('code', $code)->first();
                        
                        if (!$coupon) {
                            TelegramService::sendMessage("❌ Coupon <code>{$code}</code> not found.");
                            return response()->json(['ok' => true]);
                        }
                        
                        $coupon->is_active = true;
                        $coupon->save();
                        
                        TelegramService::sendMessage("✅ Coupon <code>{$code}</code> has been enabled.");
                        return response()->json(['ok' => true]);
                        
                    } catch (\Exception $e) {
                        Log::error('Telegram: Error enabling coupon', ['error' => $e->getMessage()]);
                        TelegramService::sendMessage("❌ Error enabling coupon.");
                        return response()->json(['ok' => true]);
                    }
                }
                
                // /coupon delete CODE
                if (preg_match('/^\/coupon delete (\S+)$/i', $text, $matches)) {
                    try {
                        $code = strtoupper(trim($matches[1]));
                        $coupon = Coupon::where('code', $code)->first();
                        
                        if (!$coupon) {
                            TelegramService::sendMessage("❌ Coupon <code>{$code}</code> not found.");
                            return response()->json(['ok' => true]);
                        }
                        
                        $coupon->delete();
                        
                        TelegramService::sendMessage("🗑️ Coupon <code>{$code}</code> has been deleted.");
                        return response()->json(['ok' => true]);
                        
                    } catch (\Exception $e) {
                        Log::error('Telegram: Error deleting coupon', ['error' => $e->getMessage()]);
                        TelegramService::sendMessage("❌ Error deleting coupon.");
                        return response()->json(['ok' => true]);
                    }
                }
                
                // /coupon stats CODE
                if (preg_match('/^\/coupon stats (\S+)$/i', $text, $matches)) {
                    try {
                        $code = strtoupper(trim($matches[1]));
                        $coupon = Coupon::with('usages.user')->where('code', $code)->first();
                        
                        if (!$coupon) {
                            TelegramService::sendMessage("❌ Coupon <code>{$code}</code> not found.");
                            return response()->json(['ok' => true]);
                        }
                        
                        $totalDiscount = $coupon->usages->sum('discount_applied');
                        $uniqueUsers = $coupon->usages->pluck('user_id')->unique()->count();
                        
                        $statsMessage = "📊 <b>Coupon Stats: {$code}</b>\n\n";
                        $statsMessage .= "🔢 <b>Total Uses:</b> {$coupon->used_count}\n";
                        $statsMessage .= "👥 <b>Unique Users:</b> {$uniqueUsers}\n";
                        $statsMessage .= "💰 <b>Total Discount Given:</b> " . number_format($totalDiscount, 2) . " DZD\n\n";
                        
                        if ($coupon->usages->count() > 0) {
                            $statsMessage .= "<b>Recent Uses:</b>\n";
                            foreach ($coupon->usages->take(5) as $usage) {
                                $userName = $usage->user ? $usage->user->name : 'Unknown';
                                $statsMessage .= "• {$userName} - " . number_format($usage->discount_applied, 2) . " DZD (" . $usage->created_at->format('M d') . ")\n";
                            }
                        }
                        
                        TelegramService::sendMessage($statsMessage);
                        return response()->json(['ok' => true]);
                        
                    } catch (\Exception $e) {
                        Log::error('Telegram: Error getting coupon stats', ['error' => $e->getMessage()]);
                        TelegramService::sendMessage("❌ Error getting coupon stats.");
                        return response()->json(['ok' => true]);
                    }
                }
                
                // ==================== END COUPON COMMANDS ====================
            }
            
            return response()->json(['ok' => true]);
        } catch (\Exception $e) {
            Log::error('Telegram webhook error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Only allow Telegram admin chat / known admin user IDs to run bot commands
     * and press order buttons. Prevents strangers DMing @Diaszone_bot from
     * creating free coupons or confirming Flexy orders.
     */
    private function isAuthorizedTelegramActor(string $fromId, string $chatId): bool
    {
        $allowed = [];
        foreach ([
            config('telegram.chat_id'),
            config('telegram.updates_chat_id'),
            env('TELEGRAM_CHAT_ID'),
            env('TELEGRAM_UPDATES_CHAT_ID'),
            env('TELEGRAM_ADMIN_IDS'),
            config('telegram.extra_chat_ids'),
        ] as $raw) {
            if ($raw === null || $raw === '') {
                continue;
            }
            foreach (preg_split('/[\s,]+/', (string) $raw) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $allowed[$part] = true;
                }
            }
        }

        // Hard fallback: known admin private chat from production logs.
        $allowed['8147422935'] = true;

        return isset($allowed[$fromId]) || isset($allowed[$chatId]);
    }
}

