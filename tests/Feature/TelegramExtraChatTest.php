<?php

namespace Tests\Feature;

use App\Services\TelegramService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramExtraChatTest extends TestCase
{
    public function test_extra_chat_gets_copies_that_map_back_to_the_main_message(): void
    {
        config([
            'telegram.bot_token' => 'test',
            'telegram.chat_id' => '111',
            'telegram.extra_chat_ids' => '222',
            'cache.default' => 'array',
        ]);

        Http::fake(fn ($request) => Http::response([
            'ok' => true,
            'result' => ['message_id' => $request['chat_id'] === '111' ? 10 : 77],
        ]));

        $this->assertSame(10, TelegramService::sendMessage('hello', true));
        TelegramService::editMessageText(10, 'done', true);

        Http::assertSent(fn ($r) => $r['chat_id'] === '222' && $r['text'] === 'hello');
        Http::assertSent(fn ($r) => $r['chat_id'] === '222' && $r['text'] === 'done' && $r['message_id'] === 77);
        $this->assertSame(10, TelegramService::primaryMessageId('222', 77));
        $this->assertSame(10, TelegramService::primaryMessageId('111', 10));
        $this->assertNull(TelegramService::primaryMessageId('222', 10));
    }
}
