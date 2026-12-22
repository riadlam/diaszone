<?php

namespace App\Services;

use App\Models\User;
use App\Models\WheelEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramService
{
    /**
     * Send a message to Telegram
     *
     * @param string $message
     * @param bool $addConfirmButton Whether to add "Confirm Order" button (for pending_confirmation orders)
     * @return int|null Returns message_id on success, null on failure
     */
    public static function sendMessage(string $message, bool $addConfirmButton = false, ?array $inlineKeyboard = null): ?int
    {
        try {
            $botToken = config('telegram.bot_token');
            $chatId = config('telegram.chat_id');
            $apiUrl = config('telegram.api_url');
            
            if (!$botToken || !$chatId) {
                Log::error('Telegram: Missing bot token or chat ID', [
                    'bot_token_set' => !empty($botToken),
                    'chat_id_set' => !empty($chatId),
                ]);
                return null;
            }
            
            $url = $apiUrl . $botToken . '/sendMessage';
            
            // Ensure chat_id is a string (Telegram API requirement)
            $chatId = (string) $chatId;
            
            $payload = [
                'chat_id' => $chatId,
                'text' => $message,
                'parse_mode' => 'HTML',
            ];

            if ($inlineKeyboard !== null) {
                $payload['reply_markup'] = json_encode([
                    'inline_keyboard' => $inlineKeyboard,
                ]);
            } elseif ($addConfirmButton) {
                // Add inline keyboard buttons for pending_confirmation orders
                $payload['reply_markup'] = json_encode([
                    'inline_keyboard' => [
                        [
                            [
                                'text' => '✅ Confirm Order',
                                'callback_data' => 'confirm_order'
                            ],
                            [
                                'text' => '❌ Cancel Order',
                                'callback_data' => 'cancel_order'
                            ]
                        ],
                        [
                            [
                                'text' => '📄 View Receipt',
                                'callback_data' => 'view_receipt'
                            ]
                        ]
                    ]
                ]);
            }
            
            $response = Http::timeout(10)->post($url, $payload);
            
            $responseData = $response->json();
            
            if ($response->successful() && isset($responseData['ok']) && $responseData['ok'] === true) {
                $messageId = $responseData['result']['message_id'] ?? null;
                if ($messageId) {
                    self::sendCopies($url, $payload, (int) $messageId);
                }

                return $messageId ? (int) $messageId : null;
            } else {
                Log::error('Telegram: Failed to send message', [
                    'status' => $response->status(),
                    'response' => $responseData,
                    'chat_id' => $chatId,
                ]);
                return null;
            }
        } catch (\Exception $e) {
            Log::error('Telegram: Exception while sending message', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        }
    }
    
    /**
     * Send a message to Telegram Updates channel
     * Used for system updates like price syncs
     *
     * @param string $message
     * @return int|null Returns message_id on success, null on failure
     */
    public static function sendToUpdatesChannel(string $message): ?int
    {
        try {
            // Get Updates channel bot credentials from config
            $botToken = config('telegram.updates_bot_token') ?? env('TELEGRAM_UPDATES_BOT_TOKEN');
            $chatId = config('telegram.updates_chat_id') ?? env('TELEGRAM_UPDATES_CHAT_ID', '@diaszone_updates');
            $apiUrl = config('telegram.api_url', 'https://api.telegram.org/bot');
            
            if (!$botToken || !$chatId) {
                Log::error('Telegram Updates: Missing bot token or chat ID', [
                    'bot_token_set' => !empty($botToken),
                    'chat_id_set' => !empty($chatId),
                ]);
                return null;
            }
            
            $url = $apiUrl . $botToken . '/sendMessage';
            
            // Ensure chat_id is a string (Telegram API requirement)
            $chatId = (string) $chatId;
            
            $payload = [
                'chat_id' => $chatId,
                'text' => $message,
                'parse_mode' => 'HTML',
            ];
            
            $response = Http::timeout(10)->post($url, $payload);
            foreach (self::extraChatIds((string) $chatId) as $extraChatId) {
                self::postQuietly($url, ['chat_id' => $extraChatId] + $payload);
            }
            
            $responseData = $response->json();
            
            if ($response->successful() && isset($responseData['ok']) && $responseData['ok'] === true) {
                $messageId = $responseData['result']['message_id'] ?? null;
                Log::info('Telegram Updates: Message sent successfully', [
                    'message_id' => $messageId,
                ]);
                return $messageId ? (int) $messageId : null;
            } else {
                Log::error('Telegram Updates: Failed to send message', [
                    'status' => $response->status(),
                    'response' => $responseData,
                    'chat_id' => $chatId,
                ]);
                return null;
            }
        } catch (\Exception $e) {
            Log::error('Telegram Updates: Exception while sending message', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        }
    }
    
    /**
     * Answer callback query (for button clicks)
     *
     * @param string $callbackQueryId
     * @param string $text
     * @param bool $showAlert
     * @return bool
     */
    public static function answerCallbackQuery(string $callbackQueryId, string $text, bool $showAlert = false): bool
    {
        try {
            $botToken = config('telegram.bot_token');
            $apiUrl = config('telegram.api_url');
            
            if (!$botToken) {
                return false;
            }
            
            $url = $apiUrl . $botToken . '/answerCallbackQuery';
            
            $response = Http::timeout(10)->post($url, [
                'callback_query_id' => $callbackQueryId,
                'text' => $text,
                'show_alert' => $showAlert,
            ]);
            
            return $response->successful();
        } catch (\Exception $e) {
            Log::error('Telegram: Exception while answering callback query', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }
    
    /**
     * Edit message text
     *
     * @param int $messageId
     * @param string $newText
     * @return bool
     */
    public static function editMessageText(int $messageId, string $newText, bool $removeKeyboard = false, ?array $inlineKeyboard = null): bool
    {
        try {
            $botToken = config('telegram.bot_token');
            $chatId = config('telegram.chat_id');
            $apiUrl = config('telegram.api_url');
            
            if (!$botToken || !$chatId) {
                return false;
            }
            
            $url = $apiUrl . $botToken . '/editMessageText';

            $payload = [
                'chat_id' => (string) $chatId,
                'message_id' => $messageId,
                'text' => $newText,
                'parse_mode' => 'HTML',
            ];
            if ($inlineKeyboard !== null) {
                $payload['reply_markup'] = json_encode(['inline_keyboard' => $inlineKeyboard]);
            } elseif ($removeKeyboard) {
                $payload['reply_markup'] = json_encode(['inline_keyboard' => []]);
            }
            
            $response = Http::timeout(10)->post($url, $payload);
            foreach (Cache::get(self::copiesKey($messageId), []) as $copyChatId => $copyMessageId) {
                self::postQuietly($url, ['chat_id' => (string) $copyChatId, 'message_id' => $copyMessageId] + $payload);
            }
            if (! $response->successful()) {
                Log::warning('Telegram: editMessageText rejected', [
                    'message_id' => $messageId,
                    'status' => $response->status(),
                    'body' => $response->json() ?? $response->body(),
                ]);
            }

            return $response->successful();
        } catch (\Exception $e) {
            Log::error('Telegram: Exception while editing message', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }
    
    /**
     * Send photo to Telegram
     *
     * @param string $photoUrl
     * @param string|null $caption
     * @return bool
     */
    public static function sendPhoto(string $photoUrl, ?string $caption = null): bool
    {
        try {
            $botToken = config('telegram.bot_token');
            $chatId = config('telegram.chat_id');
            $apiUrl = config('telegram.api_url');
            
            if (!$botToken || !$chatId) {
                return false;
            }
            
            $url = $apiUrl . $botToken . '/sendPhoto';
            
            $payload = [
                'chat_id' => (string) $chatId,
                'photo' => $photoUrl,
            ];
            
            if ($caption) {
                $payload['caption'] = $caption;
                $payload['parse_mode'] = 'HTML';
            }
            
            $response = Http::timeout(10)->post($url, $payload);
            foreach (self::extraChatIds((string) $chatId) as $extraChatId) {
                self::postQuietly($url, ['chat_id' => $extraChatId] + $payload);
            }
            
            return $response->successful();
        } catch (\Exception $e) {
            Log::error('Telegram: Exception while sending photo', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Send a local public-disk image as a Telegram photo (multipart).
     */
    public static function sendPhotoFromDisk(string $diskPath, ?string $caption = null): bool
    {
        try {
            $botToken = config('telegram.bot_token');
            $chatId = config('telegram.chat_id');
            $apiUrl = config('telegram.api_url');

            if (! $botToken || ! $chatId) {
                return false;
            }

            if (! \Illuminate\Support\Facades\Storage::disk('public')->exists($diskPath)) {
                return false;
            }

            $contents = \Illuminate\Support\Facades\Storage::disk('public')->get($diskPath);
            $filename = basename($diskPath) ?: 'screenshot.jpg';
            $url = $apiUrl.$botToken.'/sendPhoto';

            $request = Http::timeout(20)
                ->attach('photo', $contents, $filename);

            $fields = [
                'chat_id' => (string) $chatId,
            ];
            if ($caption) {
                $fields['caption'] = $caption;
                $fields['parse_mode'] = 'HTML';
            }

            $response = $request->post($url, $fields);
            foreach (self::extraChatIds((string) $chatId) as $extraChatId) {
                Http::timeout(20)
                    ->attach('photo', $contents, $filename)
                    ->post($url, ['chat_id' => $extraChatId] + $fields);
            }

            return $response->successful();
        } catch (\Exception $e) {
            Log::error('Telegram: Exception while sending disk photo', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Configured extra chats, without the chat that already got the message.
     *
     * @return array<int, string>
     */
    public static function extraChatIds(?string $except = null): array
    {
        $ids = preg_split('/[\s,]+/', (string) config('telegram.extra_chat_ids'), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_diff(array_unique($ids), [(string) ($except ?? config('telegram.chat_id'))]));
    }

    /**
     * Each chat numbers its own messages, so a button tapped on a copy must be
     * mapped back to the main chat's message id. Null means the copy is unknown.
     */
    public static function primaryMessageId(string $chatId, int $messageId): ?int
    {
        if (! in_array($chatId, self::extraChatIds(), true)) {
            return $messageId;
        }

        $primary = Cache::get("tg-copy:{$chatId}:{$messageId}");

        return $primary ? (int) $primary : null;
    }

    private static function sendCopies(string $url, array $payload, int $primaryMessageId): void
    {
        $copies = [];
        foreach (self::extraChatIds((string) $payload['chat_id']) as $chatId) {
            $copyId = self::postQuietly($url, ['chat_id' => $chatId] + $payload);
            if ($copyId) {
                $copies[$chatId] = $copyId;
                Cache::put("tg-copy:{$chatId}:{$copyId}", $primaryMessageId, now()->addDays(180));
            }
        }

        if ($copies !== []) {
            Cache::put(self::copiesKey($primaryMessageId), $copies, now()->addDays(180));
        }
    }

    private static function copiesKey(int $primaryMessageId): string
    {
        return "tg-copies:{$primaryMessageId}";
    }

    /** A problem with an extra chat must never break the main one. */
    private static function postQuietly(string $url, array $payload): ?int
    {
        try {
            $response = Http::timeout(10)->post($url, $payload);
            if (! $response->successful()) {
                Log::warning('Telegram: extra chat request rejected', [
                    'chat_id' => $payload['chat_id'],
                    'status' => $response->status(),
                    'body' => $response->json(),
                ]);

                return null;
            }

            return (int) $response->json('result.message_id') ?: null;
        } catch (\Exception $e) {
            Log::warning('Telegram: extra chat request failed', ['chat_id' => $payload['chat_id']]);

            return null;
        }
    }

    public static function giveawayReviewKeyboard(): array
    {
        return [
            [
                ['text' => '✅ Accept', 'callback_data' => 'gw_approve'],
                ['text' => '❌ Decline', 'callback_data' => 'gw_decline'],
            ],
            [
                ['text' => '🖼 View screenshot', 'callback_data' => 'gw_view_shot'],
            ],
        ];
    }
    
    /**
     * Buttons shown while a Flexy order still needs a manual confirm.
     *
     * @return array<int, array<int, array<string, string>>>
     */
    public static function confirmOrderKeyboard(): array
    {
        return [
            [
                ['text' => '✅ Confirm Order', 'callback_data' => 'confirm_order'],
                ['text' => '❌ Cancel Order', 'callback_data' => 'cancel_order'],
            ],
            [
                ['text' => '📄 View Receipt', 'callback_data' => 'view_receipt'],
            ],
        ];
    }

    /**
     * Short, readable provider error for Telegram. Raw SQL stays in the database only.
     */
    public static function humanProviderError(?string $message): string
    {
        $message = trim((string) $message);
        if ($message === '') {
            return 'No provider message';
        }

        $lower = strtolower($message);
        if (str_contains($lower, 'lock wait timeout')) {
            return 'Database lock timeout while reserving the VIP slot. VIP Reseller was not charged. Tap Confirm again.';
        }
        if (str_contains($lower, 'curl error 28') || str_contains($lower, 'operation timed out')) {
            return 'VIP Reseller did not answer in time. This is not a final failure — waiting for their status update.';
        }
        if (str_contains($lower, 'sqlstate') || str_contains($lower, 'general error')) {
            return 'Database error while saving this attempt. VIP Reseller was not charged.';
        }

        $message = trim((string) preg_replace('/\s+/', ' ', $message));
        if (strlen($message) > 280) {
            $message = substr($message, 0, 277).'...';
        }

        return $message;
    }

    public static function orderAwaitingVip($order): bool
    {
        if (! method_exists($order, 'vipResellerStatuses')) {
            return false;
        }

        $rows = $order->relationLoaded('vipResellerStatuses')
            ? $order->vipResellerStatuses
            : $order->vipResellerStatuses()->get();

        return $rows->contains(function ($row) {
            $status = strtolower(trim((string) ($row->status ?? '')));

            return in_array($status, ['waiting', 'processing', 'pending', 'reserved'], true)
                && ((string) ($row->trxid ?? '') !== '' || (string) ($row->ref_id ?? '') !== '');
        });
    }

    public static function orderTelegramHeader($order): string
    {
        if (self::orderAwaitingVip($order)) {
            return '⏳ <b>Waiting for VIP Reseller</b>';
        }

        return match ((string) ($order->status ?? '')) {
            'completed' => '✅ <b>Order Completed</b>',
            'failed' => '❌ <b>Order Failed</b>',
            'cancelled' => '❌ <b>Order Cancelled</b>',
            'sending' => '⏳ <b>Order Processing</b>',
            'pending_confirmation' => '🆕 <b>New Order Created</b>',
            default => '🆕 <b>New Order Created</b>',
        };
    }

    /**
     * Format order notification message
     *
     * @param \App\Models\Order $order
     * @return string
     */
    public static function formatOrderMessage($order): string
    {
        $isVip = (bool) ($order->vipreseller_pack_id
            || ($order->relationLoaded('orderItems')
                ? $order->orderItems->contains(fn ($i) => $i->vipreseller_pack_id)
                : $order->orderItems()->whereNotNull('vipreseller_pack_id')->exists()));

        if ($isVip) {
            if (! $order->relationLoaded('orderItems')) {
                $order->load('orderItems.vipResellerPack.category', 'vipResellerPack.category', 'user');
            } else {
                $order->loadMissing('orderItems.vipResellerPack.category', 'vipResellerPack.category', 'user');
            }

            $escape = function ($s) {
                if (is_null($s)) {
                    return '';
                }

                return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            };

            $categoryName = $order->vipResellerPack?->category?->name
                ?? $order->orderItems->first(fn ($i) => $i->vipResellerPack)?->vipResellerPack?->category?->name
                ?? 'Digital';
            $amount = ! empty($order->final_price)
                ? $order->final_price
                : ($order->orderItems->sum('total_dzd') ?: ($order->vipResellerPack?->price_dzd ?? 0));

            $message = self::orderTelegramHeader($order)."\n\n";
            $message .= "📦 <b>Order:</b> {$escape($order->order_number)}\n";
            $message .= "🎮 <b>Product:</b> {$escape($categoryName)}\n";
            if ($order->orderItems && $order->orderItems->count() > 0) {
                $message .= "💎 <b>Packs:</b>\n";
                foreach ($order->orderItems as $item) {
                    $name = $item->vipResellerPack?->name ?? 'VIP pack';
                    $message .= "   • {$item->quantity}× {$escape($name)}\n";
                }
            } elseif ($order->vipResellerPack) {
                $message .= "💎 <b>Pack:</b> {$escape($order->vipResellerPack->name)}\n";
            }
            if ($order->customer_email) {
                $message .= "✉️ <b>Email:</b> {$escape($order->customer_email)}\n";
            }
            $message .= "💰 <b>Amount:</b> ".number_format((float) $amount, 0)." DZD\n";
            $message .= "📊 <b>Status:</b> {$escape($order->status)}\n";
            $userName = $order->user ? $escape($order->user->name) : 'Guest';
            $userEmail = $order->user ? $escape($order->user->email) : 'N/A';
            $message .= "👤 <b>Customer:</b> {$userName} ({$userEmail})\n";
            $message = self::appendProviderLog($order, $message);

            return $message;
        }

        $gameType = $order->diamondPack->game_type ?? 'mobilelegends';
        $gameName = 'Mobile Legends';
        $currencyText = 'Diamonds';
        
        if ($gameType === 'freefire') {
            $gameName = 'Free Fire';
            $currencyText = 'Diamonds';
        } elseif ($gameType === 'pubgmobile') {
            $gameName = 'PUBG Mobile';
            $currencyText = 'UC';
        } elseif ($gameType === 'honorofkings') {
            $gameName = 'Honor of Kings';
            $currencyText = 'Tokens';
        } elseif ($gameType === 'bloodstrike') {
            $gameName = 'Blood Strike';
            $currencyText = 'Golds';
        }
        
        // Load order items if available (multi-item orders)
        if (!$order->relationLoaded('orderItems')) {
            $order->load('orderItems.diamondPack', 'orderItems.item4gamerOrders');
        }
        $hasOrderItems = $order->orderItems && $order->orderItems->count() > 0;
        
        // Calculate amount - prefer order final_price if present
        if (!empty($order->final_price)) {
            $amount = $order->final_price;
        } elseif ($hasOrderItems) {
            $amount = $order->orderItems->sum('total_dzd');
        } else {
            $priceDzd = $order->diamondPack->price_dzd ?? ($order->diamondPack->price * 260);
            $discountPercentage = $order->diamondPack->discount_percentage ?? 0;
            $discountAmount = ($priceDzd * $discountPercentage) / 100;
            $quantity = $order->quantity ?? 1;
            $amount = ($priceDzd - $discountAmount) * $quantity;
        }
        
        // Escape input for HTML parse mode to avoid injection
        $escape = function ($s) {
            if (is_null($s)) return '';
            return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };

        $userName = $order->user ? $escape($order->user->name) : 'Guest';
        $userEmail = $order->user ? $escape($order->user->email) : 'N/A';
        
        $message = self::orderTelegramHeader($order)."\n\n";
        if (method_exists($order, 'isFlashSale') && $order->isFlashSale()) {
            if (! $order->relationLoaded('flashSaleOffer')) {
                $order->load('flashSaleOffer');
            }
            $offerName = $order->flashSaleOffer?->name;
            $message .= "⚡ <b>FLASH SALE</b>";
            if ($offerName) {
                $message .= " — {$escape($offerName)}";
            }
            $message .= "\n";
        }
        $message .= "📦 <b>Order:</b> {$escape($order->order_number)}\n";
        $message .= "🎮 <b>Game:</b> {$escape($gameName)}\n";
        
        // Show packs (multi-item or single)
        if ($hasOrderItems) {
            $message .= "💎 <b>Packs:</b>\n";
            foreach ($order->orderItems as $item) {
                $itemPack = $item->diamondPack;
                $itemName = $itemPack->name ?? ($itemPack?->diamonds . ' ' . $currencyText);
                if ($itemPack && $itemPack->bonus_diamonds > 0) {
                    $itemName .= ' + ' . $itemPack->bonus_diamonds . ' Bonus';
                }
                $providerLabel = '';
                if ($itemPack?->usesVipReseller()) {
                    $providerLabel = ' (VIP Reseller)';
                } elseif ($itemPack?->usesDigiflazz()) {
                    $providerLabel = ' (Digiflazz)';
                }
                $message .= "   • {$item->quantity}× {$escape($itemName)} (Pack #{$itemPack?->id}){$providerLabel}\n";
            }
        } else {
            $packName = $order->diamondPack->name ?? ($order->diamondPack->diamonds . ' ' . $currencyText);
            if ($order->diamondPack->bonus_diamonds > 0) {
                $packName .= ' + ' . $order->diamondPack->bonus_diamonds . ' Bonus';
            }
            $providerLabel = '';
            if ($order->diamondPack?->usesVipReseller()) {
                $providerLabel = ' (VIP Reseller)';
            } elseif ($order->diamondPack?->usesDigiflazz()) {
                $providerLabel = ' (Digiflazz)';
            }
        $message .= "💎 <b>Pack:</b> {$escape($packName)}{$providerLabel}\n";
        }
        
        $message .= "💰 <b>Amount:</b> " . number_format($amount, 0) . " DZD\n";
        $message .= "📊 <b>Status:</b> " . ucfirst(str_replace('_', ' ', $order->status)) . "\n";

        // Show progress for multi-item or multi-quantity orders
        if ($hasOrderItems) {
            $totalRequired = $order->orderItems->sum('quantity');
            $totalCompleted = 0;
            $totalItem4GamerCompleted = 0;
            $hasItem4Gamer = false;
            
            foreach ($order->orderItems as $item) {
                $totalCompleted += $item->deliveredTopupsCount();
                
                // Check for Item4Gamer (for other games)
                if (method_exists($item, 'item4gamerOrders')) {
                    $item4gamerOrder = $item->item4gamerOrders->first();
                    if ($item4gamerOrder) {
                        $hasItem4Gamer = true;
                        if (in_array(strtolower($item4gamerOrder->status ?? ''), ['completed', 'success'])) {
                            $totalItem4GamerCompleted++;
                        }
                    }
                }
            }
            
            // Show overall progress
            $overallCompleted = $totalCompleted + $totalItem4GamerCompleted;
            $message .= "🔁 <b>Top-ups Progress:</b> {$overallCompleted}/{$totalRequired} completed\n";
            
            // Show progress per pack
            foreach ($order->orderItems as $item) {
                $itemPack = $item->diamondPack;
                if (! $itemPack) {
                    continue;
                }
                $itemGameType = $itemPack->game_type ?? 'mobilelegends';
                $itemName = $itemPack->name ?? ($itemPack->diamonds . ' ' . $currencyText);
                $required = $item->quantity;
                
                // Check if this item uses Digiflazz or Item4Gamer
                $usesDigiflazz = \App\Support\GameProvider::usesDigiflazz($itemGameType);
                
                $completed = 0;
                $providerInfo = '';
                
                if ($itemPack && $itemPack->usesVipReseller()) {
                    $completed = $item->deliveredTopupsCount();
                    $providerInfo = ' (VIP Reseller)';
                } elseif ($usesDigiflazz) {
                    $completed = $item->successfulTopupsCount();
                    $providerInfo = ' (Digiflazz)';
                } else {
                    // Item4Gamer
                    if (method_exists($item, 'item4gamerOrders')) {
                        $item4gamerOrder = $item->item4gamerOrders->first();
                        if ($item4gamerOrder) {
                            $status = strtolower($item4gamerOrder->status ?? '');
                            if (in_array($status, ['completed', 'success'])) {
                                $completed = $required; // Item4Gamer handles quantity in one call
                            }
                            $providerInfo = " (Item4Gamer #{$item4gamerOrder->item4gamer_order_id})";
                        }
                    }
                }
                
                $progressIcons = str_repeat('✅', min($completed, $required)) . str_repeat('⏳', max(0, $required - $completed));
                $message .= "   • {$escape($itemName)}: {$completed}/{$required} {$progressIcons}{$providerInfo}\n";
            }
        } elseif (!empty($order->quantity) && $order->quantity > 1) {
            if ($order->diamondPack?->usesVipReseller()) {
                $succeeded = $order->vipResellerStatuses()->whereRaw("LOWER(status) = 'success'")->count();
            } else {
                $succeeded = method_exists($order, 'successfulDigiflazzTopupsCount') ? $order->successfulDigiflazzTopupsCount() : 0;
            }
            $message .= "🔁 <b>Top-ups:</b> {$succeeded}/{$order->quantity} completed\n";
            $message .= "🏷️ <b>Offer:</b> {$order->quantity}× Weekly Pass\n";
        }
        $message .= "👤 <b>User:</b> {$userName}\n";
        // Include seller information when present (seller storefront orders)
        if (isset($order->seller) && $order->seller) {
            $sellerName = $order->seller->name ?? $order->seller->username ?? 'Seller';
            $sellerUsername = $order->seller->username ?? null;
            $message .= "🏬 <b>Seller:</b> {$escape($sellerName)}";
            if ($sellerUsername) {
                $message .= " ({$sellerUsername})";
            }
            $message .= "\n";
        }
        $message .= "📧 <b>Email:</b> {$userEmail}\n";
        if ($order->user_id) {
            $message .= "✅ <b>Previous Successful Top-ups:</b> ".$order->priorSuccessfulTopupsCount()."\n";
        }
        
        // Add game-specific details
        if ($gameType === 'mobilelegends') {
            if ($order->user_id_ml) {
                $message .= "🆔 <b>User ID:</b> {$escape($order->user_id_ml)}\n";
            }
            if ($order->zone_id_ml) {
                $message .= "🌍 <b>Zone ID:</b> {$escape($order->zone_id_ml)}\n";
            }
        } elseif ($gameType === 'freefire' && $order->player_id_ff) {
            $message .= "🆔 <b>Player ID:</b> {$escape($order->player_id_ff)}\n";
        } elseif ($gameType === 'pubgmobile' && $order->player_id_pubg) {
            $message .= "🆔 <b>Player ID:</b> {$escape($order->player_id_pubg)}\n";
        } elseif ($gameType === 'honorofkings' && $order->player_id_hok) {
            $message .= "🆔 <b>Player ID:</b> {$escape($order->player_id_hok)}\n";
        } elseif ($gameType === 'bloodstrike') {
            if ($order->user_id_bs) {
                $message .= "🆔 <b>User ID:</b> {$escape($order->user_id_bs)}\n";
            }
            if ($order->server_bs) {
                $message .= "🖥️ <b>Server:</b> {$escape($order->server_bs)}\n";
            }
        } else {
            // For new games (Genshin Impact, etc.) - use save_id and server
            if ($order->save_id) {
                $message .= "🆔 <b>User ID:</b> {$escape($order->save_id)}\n";
            }
            if ($order->server) {
                $message .= "🖥️ <b>Server:</b> {$escape($order->server)}\n";
            }
        }
        
        // Provider wallet: VIP Reseller /profile balance, or Digiflazz buyer_last_saldo / cek-saldo
        $balance = null;
        $balanceLabel = 'Provider Balance';
        $vipWithBalance = $order->vipResellerStatuses()
            ->latest()
            ->get()
            ->first(function ($row) {
                $ad = $row->additional_data ?? [];

                return isset($ad['balance']) || ! empty($row->balance);
            });
        if ($vipWithBalance) {
            $ad = $vipWithBalance->additional_data ?? [];
            $balance = $ad['balance'] ?? $vipWithBalance->balance;
            $provider = strtolower((string) ($ad['provider'] ?? ''));
            if ($provider === 'vipreseller' || (is_string($vipWithBalance->trxid) && str_starts_with(strtoupper((string) $vipWithBalance->trxid), 'VP'))) {
                $balanceLabel = 'VIP Reseller Balance';
            } elseif ($provider === 'digiflazz') {
                $balanceLabel = 'Digiflazz Balance';
            }
        }

        if ($balance === null && method_exists($order, 'digiflazzStatuses')) {
            $latestDig = $order->digiflazzStatuses()->latest()->get()->first(function ($row) {
                $additional = $row->additional_data ?? [];

                return isset($additional['buyer_last_saldo'])
                    || isset($additional['balance'])
                    || ! empty($row->buyer_last_saldo ?? null);
            });
            if ($latestDig) {
                $additional = $latestDig->additional_data ?? [];
                $balance = $additional['buyer_last_saldo']
                    ?? ($additional['balance'] ?? ($latestDig->buyer_last_saldo ?? null));
                $balanceLabel = 'Digiflazz Balance';
            }
        }

        if ($balance !== null && $balance !== '') {
            $message .= "\n💳 <b>{$balanceLabel}:</b> " . number_format((float) $balance, 0) . " IDR";
        }
        
        // Add Item4Gamer order IDs if present
        if ($hasOrderItems) {
            $item4gamerOrderIds = [];
            foreach ($order->orderItems as $item) {
                if (method_exists($item, 'item4gamerOrders')) {
                    $item4gamerOrder = $item->item4gamerOrders->first();
                    if ($item4gamerOrder && $item4gamerOrder->item4gamer_order_id) {
                        $item4gamerOrderIds[] = $item4gamerOrder->item4gamer_order_id;
                    }
                }
            }
            if (!empty($item4gamerOrderIds)) {
                $message .= "\n🎮 <b>Item4Gamer Order IDs:</b> " . implode(', ', $item4gamerOrderIds);
            }
        }
        
        // Calculate and show profit
        $profitSection = self::calculateAndFormatProfit($order, $hasOrderItems);
        if ($profitSection) {
            $message .= "\n" . $profitSection;
        }
        
        $message = self::appendProviderLog($order, $message);

        // Format date in Algeria timezone (Africa/Algiers - UTC+1)
        $createdAt = $order->created_at->setTimezone('Africa/Algiers');
        $message .= "\n⏰ <b>Created:</b> " . $createdAt->format('Y-m-d H:i:s') . " (Algeria Time)";
        
        return $message;
    }

    /**
     * Latest provider attempts, so a failed confirm shows the real reason on Telegram.
     */
    public static function appendProviderLog($order, string $message): string
    {
        if (! method_exists($order, 'vipResellerStatuses')) {
            return $message;
        }

        $rows = $order->relationLoaded('vipResellerStatuses')
            ? $order->vipResellerStatuses
            : $order->vipResellerStatuses()->latest('id')->limit(5)->get();

        $rows = $rows->sortByDesc('id')->take(5)->values();
        if ($rows->isEmpty()) {
            return $message;
        }

        $message .= "\n\n🧾 <b>Provider log:</b>\n";
        foreach ($rows as $row) {
            $when = $row->created_at
                ? $row->created_at->timezone('Africa/Algiers')->format('H:i:s')
                : '';
            $status = strtoupper((string) ($row->status ?: 'UNKNOWN'));
            $sku = trim((string) ($row->buyer_sku_code ?? ''));
            $trx = trim((string) ($row->trxid ?? ''));
            $rc = trim((string) ($row->rc ?? ''));
            $meta = trim($sku.($rc !== '' ? " rc {$rc}" : '').($trx !== '' ? " trx {$trx}" : ''));
            $text = htmlspecialchars(
                self::humanProviderError($row->message ?: ($row->note ?? '')),
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );
            $message .= '• '.htmlspecialchars($when, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                ." <b>{$status}</b>"
                .($meta !== '' ? ' '.htmlspecialchars($meta, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '')
                ."\n  {$text}\n";
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public static function formatWheelSpinMessage(User $user, WheelEvent $event, array $result): string
    {
        $escape = fn ($value): string => htmlspecialchars(
            (string) ($value ?? ''),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );

        $won = (bool) ($result['reward_unlocked'] ?? false);
        $available = ($result['unlimited_spins'] ?? false)
            ? 'Unlimited'
            : (string) ($result['available_spins'] ?? 0);

        $message = "🎡 <b>Lucky Wheel Spin</b>\n\n";
        $message .= "🎪 <b>Event:</b> {$escape($event->name)}\n";
        $message .= "👤 <b>User:</b> {$escape($user->name)} (#{$user->id})\n";
        $message .= "📧 <b>Email:</b> {$escape($user->email)}\n";
        $message .= "🎯 <b>Result:</b> ".($won ? 'Reward unlocked' : 'No prize')."\n";
        $message .= "🎟️ <b>Spins Available:</b> {$escape($available)}\n";
        $message .= "⏰ <b>Time:</b> ".now()->timezone('Africa/Algiers')->format('Y-m-d H:i:s');

        return $message;
    }

    /**
     * @param  array<string, mixed>  $claim
     */
    public static function formatWheelRewardMessage(User $user, WheelEvent $event, array $claim): string
    {
        $escape = fn ($value): string => htmlspecialchars(
            (string) ($value ?? ''),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );

        $message = "🏆 <b>Lucky Wheel Reward Won</b>\n\n";
        $message .= "🎪 <b>Event:</b> {$escape($event->name)}\n";
        $message .= "👤 <b>User:</b> {$escape($user->name)} (#{$user->id})\n";
        $message .= "📧 <b>Email:</b> {$escape($user->email)}\n";
        $message .= "🎁 <b>Reward:</b> {$escape($claim['label'] ?? $claim['pack_name'] ?? 'Reward')}\n";
        $message .= "🏷️ <b>Type:</b> ".(($claim['is_discount_reward'] ?? false) ? 'Discount coupon' : 'Pack reward')."\n";

        $code = $claim['claim_code'] ?? $claim['coupon_code'] ?? null;
        if ($code) {
            $message .= "🔑 <b>Claim Code:</b> <code>{$escape($code)}</code>\n";
        }

        $message .= "⏰ <b>Won At:</b> ".now()->timezone('Africa/Algiers')->format('Y-m-d H:i:s');

        return $message;
    }
    
    /**
     * Calculate profit for order items and format for Telegram message
     * 
     * @param Order $order
     * @param bool $hasOrderItems
     * @return string
     */
    private static function calculateAndFormatProfit($order, $hasOrderItems): string
    {
        // IDR to DZD conversion rate
        $idrToDzdRate = 64.67;
        
        $escape = function ($s) {
            if (is_null($s)) return '';
            return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        
        $totalProfit = 0;
        $profitLines = [];
        
        if ($hasOrderItems) {
            // Multi-item order
            foreach ($order->orderItems as $item) {
                $pack = $item->diamondPack;
                if (!$pack) continue;
                
                $quantity = $item->quantity ?? 1;
                
                // Buy price: Convert IDR to DZD
                $priceIdr = $pack->price ?? 0;
                $buyPriceDzd = $priceIdr / $idrToDzdRate;
                
                // Sell price: Already in DZD
                $sellPriceDzd = $pack->price_dzd ?? 0;
                
                // Apply discount if present
                $discountPercentage = $pack->discount_percentage ?? 0;
                $sellPriceAfterDiscount = $sellPriceDzd - (($sellPriceDzd * $discountPercentage) / 100);
                
                // Calculate profit per unit
                $profitPerUnit = $sellPriceAfterDiscount - $buyPriceDzd;
                
                // Total profit for this item (profit per unit * quantity)
                $itemProfit = $profitPerUnit * $quantity;
                $totalProfit += $itemProfit;
                
                // Format pack name
                $itemName = $pack->name ?? ($pack->diamonds . ' Diamonds');
                if ($pack->bonus_diamonds > 0) {
                    $itemName .= ' + ' . $pack->bonus_diamonds . ' Bonus';
                }
                
                // Add profit line for this item
                $profitLines[] = "   • {$quantity}× {$escape($itemName)}: " . number_format($itemProfit, 0) . " DZD";
            }
        } else {
            // Single-item order (legacy)
            $pack = $order->diamondPack;
            if (!$pack) return '';
            
            $quantity = $order->quantity ?? 1;
            
            // Buy price: Convert IDR to DZD
            $priceIdr = $pack->price ?? 0;
            $buyPriceDzd = $priceIdr / $idrToDzdRate;
            
            // Sell price: Already in DZD
            $sellPriceDzd = $pack->price_dzd ?? 0;
            
            // Apply discount if present
            $discountPercentage = $pack->discount_percentage ?? 0;
            $sellPriceAfterDiscount = $sellPriceDzd - (($sellPriceDzd * $discountPercentage) / 100);
            
            // Calculate profit per unit
            $profitPerUnit = $sellPriceAfterDiscount - $buyPriceDzd;
            
            // Total profit for this order (profit per unit * quantity)
            $totalProfit = $profitPerUnit * $quantity;
            
            // Format pack name
            $packName = $pack->name ?? ($pack->diamonds . ' Diamonds');
            if ($pack->bonus_diamonds > 0) {
                $packName .= ' + ' . $pack->bonus_diamonds . ' Bonus';
            }
            
            // Add profit line
            $profitLines[] = "   • {$quantity}× {$escape($packName)}: " . number_format($totalProfit, 0) . " DZD";
        }
        
        if ($totalProfit <= 0 && empty($profitLines)) {
            return '';
        }
        
        // Format profit section
        $profitSection = "💵 <b>Profit:</b>\n";
        foreach ($profitLines as $line) {
            $profitSection .= $line . "\n";
        }
        if ($hasOrderItems && count($profitLines) > 1) {
            $profitSection .= "   <b>Total Profit:</b> " . number_format($totalProfit, 0) . " DZD";
        }
        
        return $profitSection;
    }
    
    /**
     * Calculate profit for a single order (returns profit amount in DZD)
     * 
     * @param Order $order
     * @return float
     */
    public static function calculateOrderProfit($order): float
    {
        // IDR to DZD conversion rate
        $idrToDzdRate = 64.67;
        
        $totalProfit = 0;
        
        // Load order items if not loaded
        if (!$order->relationLoaded('orderItems')) {
            $order->load('orderItems.diamondPack');
        }
        $hasOrderItems = $order->orderItems && $order->orderItems->count() > 0;
        
        if ($hasOrderItems) {
            // Multi-item order
            foreach ($order->orderItems as $item) {
                $pack = $item->diamondPack;
                if (!$pack) continue;
                
                $quantity = $item->quantity ?? 1;
                
                // Buy price: Convert IDR to DZD
                $priceIdr = $pack->price ?? 0;
                $buyPriceDzd = $priceIdr / $idrToDzdRate;
                
                // Sell price: Already in DZD
                $sellPriceDzd = $pack->price_dzd ?? 0;
                
                // Apply discount if present
                $discountPercentage = $pack->discount_percentage ?? 0;
                $sellPriceAfterDiscount = $sellPriceDzd - (($sellPriceDzd * $discountPercentage) / 100);
                
                // Calculate profit per unit
                $profitPerUnit = $sellPriceAfterDiscount - $buyPriceDzd;
                
                // Total profit for this item
                $totalProfit += $profitPerUnit * $quantity;
            }
        } else {
            // Single-item order (legacy)
            $pack = $order->diamondPack;
            if (!$pack) return 0;
            
            $quantity = $order->quantity ?? 1;
            
            // Buy price: Convert IDR to DZD
            $priceIdr = $pack->price ?? 0;
            $buyPriceDzd = $priceIdr / $idrToDzdRate;
            
            // Sell price: Already in DZD
            $sellPriceDzd = $pack->price_dzd ?? 0;
            
            // Apply discount if present
            $discountPercentage = $pack->discount_percentage ?? 0;
            $sellPriceAfterDiscount = $sellPriceDzd - (($sellPriceDzd * $discountPercentage) / 100);
            
            // Calculate profit per unit
            $profitPerUnit = $sellPriceAfterDiscount - $buyPriceDzd;
            
            // Total profit for this order
            $totalProfit = $profitPerUnit * $quantity;
        }
        
        return $totalProfit;
    }
    
    /**
     * Calculate total revenue (sell price) for a single order
     * 
     * @param Order $order
     * @return float
     */
    public static function calculateOrderRevenue($order): float
    {
        $totalRevenue = 0;
        
        // Load order items if not loaded
        if (!$order->relationLoaded('orderItems')) {
            $order->load('orderItems.diamondPack');
        }
        $hasOrderItems = $order->orderItems && $order->orderItems->count() > 0;
        
        if ($hasOrderItems) {
            // Multi-item order - use total_dzd from order items
            $totalRevenue = $order->orderItems->sum('total_dzd');
        } else {
            // Single-item order (legacy)
            $pack = $order->diamondPack;
            if (!$pack) return 0;
            
            $quantity = $order->quantity ?? 1;
            $sellPriceDzd = $pack->price_dzd ?? 0;
            
            // Apply discount if present
            $discountPercentage = $pack->discount_percentage ?? 0;
            $sellPriceAfterDiscount = $sellPriceDzd - (($sellPriceDzd * $discountPercentage) / 100);
            
            $totalRevenue = $sellPriceAfterDiscount * $quantity;
        }
        
        return $totalRevenue;
    }

    /**
     * Format giveaway entry notification (same bot/chat as orders).
     */
    public static function formatGiveawayEntryMessage($entry): string
    {
        $escape = function ($s) {
            if (is_null($s)) {
                return '';
            }

            return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };

        $entry->loadMissing(['user', 'giveaway', 'referrals.referredUser']);

        $status = match ($entry->status) {
            'approved' => '✅ Approved',
            'declined' => '❌ Declined',
            'draft' => '📝 Draft',
            default => '⏳ Pending review',
        };

        $referralCount = $entry->referrals->count();
        $referralLine = $entry->referral_satisfied_at
            ? '✅ Referral: 1/1 satisfied'
            : '⏳ Referral: '.$referralCount.'/1';

        $friendNames = $entry->referrals
            ->map(fn ($r) => $r->referredUser?->name)
            ->filter()
            ->map(fn ($n) => $escape($n))
            ->values();

        if ($friendNames->isNotEmpty()) {
            $referralLine .= ' — '.$friendNames->implode(', ');
        }

        $message = "🎁 <b>Giveaway Entry</b>\n\n";
        $message .= '🆔 <b>Entry:</b> #'.$entry->id."\n";
        $message .= '🎯 <b>Giveaway:</b> '.$escape($entry->giveaway?->title ?? '—')."\n";
        $message .= '👤 <b>Player:</b> '.$escape($entry->user?->name ?? '—')."\n";
        if ($entry->user?->email) {
            $message .= '✉️ <b>Email:</b> '.$escape($entry->user->email)."\n";
        }
        $message .= '🔗 <b>Code:</b> <code>'.$escape($entry->referral_code)."</code>\n";
        $message .= '🖼 <b>Screenshot:</b> '.($entry->hasScreenshot() ? 'Uploaded' : 'Missing')."\n";
        $message .= $referralLine."\n";
        $message .= '📊 <b>Status:</b> '.$status."\n";

        if ($entry->status === 'declined' && $entry->decline_reason) {
            $message .= '💬 <b>Reason:</b> '.$escape($entry->decline_reason)."\n";
        }

        $message .= "\n🕒 ".$escape(optional($entry->updated_at)->format('Y-m-d H:i') ?? now()->format('Y-m-d H:i'));

        return $message;
    }
}

