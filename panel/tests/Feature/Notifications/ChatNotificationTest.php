<?php

namespace Tests\Feature\Notifications;

use App\Domain\Notifications\AdminNotifier;
use App\Domain\Notifications\Chats;
use App\Domain\Settings\Connections;
use App\Domain\Webhooks\WebhookDns;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Jobs\SendChatMessage;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\ErrorGroup;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Notifications to Telegram and Discord (docs/adr/0082). */
class ChatNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const string TOKEN = '123456789:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private const string HOOK = 'https://discord.com/api/webhooks/123456789012345678/BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

    private const array TELEGRAM = [
        'bot_token' => self::TOKEN, 'chat_id' => '-1001234567890', 'thread_id' => null,
        'locale' => 'en', 'events' => ['cluster_unreachable'], 'activity' => 'none',
    ];

    private const array DISCORD = ['webhook_url' => self::HOOK, 'locale' => 'tr', 'events' => ['cluster_unreachable'], 'activity' => 'none'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['proxmotion.notifications.enabled' => false]);
        Notification::fake();
        $this->mock(WebhookDns::class)->shouldReceive('addresses')->andReturn(['198.51.100.20'])->byDefault();
        Http::preventStrayRequests();
    }

    private function owner(): static
    {
        return $this->actingAs(User::factory()->withTwoFactor()->create())->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    /** @param array<string, mixed> $values */
    private function store(string $chat, array $values): TestResponse
    {
        return $this->put(route('admin.settings.connections.update', $chat), $values);
    }

    public function test_an_event_reaches_the_chats_that_want_it_while_mail_is_off(): void
    {
        Http::fake();
        Connections::save('telegram', [...self::TELEGRAM, 'thread_id' => 7]);
        Connections::save('discord', self::DISCORD);
        $cluster = Cluster::factory()->create(['name' => 'ams1']);
        $error = '[Sign in](https://evil.example.com) @everyone';

        app(AdminNotifier::class)->clusterUnreachable($cluster, $error);
        app(AdminNotifier::class)->clusterUnreachable($cluster, $error);
        app(AdminNotifier::class)->driftDetected($cluster, 2);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.telegram.org/bot'.self::TOKEN.'/sendMessage'
            && $request['chat_id'] === '-1001234567890'
            && $request['message_thread_id'] === 7
            && ! isset($request['parse_mode'])
            && str_contains($request['text'], 'Cluster ams1 cannot be reached')
            && str_contains($request['text'], $error)
            && str_contains($request['text'], route('admin.clusters.show', $cluster)));
        Http::assertSent(fn (Request $request): bool => $request->url() === self::HOOK
            && $request['allowed_mentions'] === ['parse' => []]
            && str_contains($request['content'], '\[Sign in\]\(https\://evil.example.com\) \@everyone')
            && ! str_contains($request['content'], 'cannot be reached'));
        Notification::assertNothingSent();
    }

    public function test_long_text_fits_both_services(): void
    {
        Http::fake();
        Connections::save('discord', self::DISCORD);

        app(Chats::class)->sendText('discord', str_repeat('*', 5000), 'https://panel.example.com/'.str_repeat('a', 100));

        Http::assertSent(fn (Request $request): bool => mb_strlen($request['content']) <= 2000);
    }

    public function test_only_owners_connect_a_chat_and_its_secret_is_never_shown(): void
    {
        $this->actingAs(User::factory()->withPermissions([Permission::SettingsView, Permission::SettingsManage])->withTwoFactor()->create())
            ->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $this->store('telegram', self::TELEGRAM)->assertForbidden();
        $this->post(route('admin.settings.connections.test', 'telegram'))->assertForbidden();

        $this->owner()->get(route('admin.settings.connections.edit', 'telegram'))
            ->assertInertia(fn (Assert $page) => $page->where('source', 'none')->has('events', count(NotificationEvent::cases())));
        $this->store('telegram', self::TELEGRAM)->assertSessionHasNoErrors();
        $this->store('discord', self::DISCORD)->assertSessionHasNoErrors();

        // A secret left empty keeps the saved one.
        $this->store('telegram', [...self::TELEGRAM, 'bot_token' => '', 'chat_id' => '@example_channel', 'events' => []])->assertSessionHasNoErrors();
        $this->assertSame(self::TOKEN, Connections::saved('telegram')['bot_token'] ?? null);
        $this->assertSame([], Connections::saved('telegram')['events'] ?? null);

        foreach (['telegram' => self::TOKEN, 'discord' => 'BBBBBBBB'] as $chat => $secret) {
            $this->assertStringNotContainsString($secret, (string) $this->get(route('admin.settings.connections.edit', $chat))->assertOk()->getContent());
            $this->assertStringNotContainsString($secret, AuditLog::query()->get()->toJson());
        }

        $this->get(route('admin.settings.edit', 'notifications'))->assertInertia(fn (Assert $page) => $page->where('environment.chats', ['telegram' => true, 'discord' => true, 'webhook' => false]));
        $this->delete(route('admin.settings.connections.destroy', 'discord'))->assertInertiaFlash('toast.message', __('Connection removed.'));
        $this->assertNull(Connections::saved('discord'));
    }

    public function test_other_addresses_and_unknown_values_are_refused(): void
    {
        $this->owner();

        foreach (['https://example.com/api/webhooks/123456789012345678/'.str_repeat('B', 40), 'http://discord.com/api/webhooks/123456789012345678/'.str_repeat('B', 40), self::HOOK.'?x=1', ''] as $address) {
            $this->store('discord', [...self::DISCORD, 'webhook_url' => $address])->assertSessionHasErrors('webhook_url');
        }

        $this->store('telegram', [...self::TELEGRAM, 'bot_token' => '1:x/../y'])->assertSessionHasErrors('bot_token');
        $this->store('telegram', [...self::TELEGRAM, 'bot_token' => ''])->assertSessionHasErrors('bot_token');
        $this->store('telegram', [...self::TELEGRAM, 'chat_id' => 'https://t.me/x'])->assertSessionHasErrors('chat_id');
        $this->store('telegram', [...self::TELEGRAM, 'events' => ['nothing']])->assertSessionHasErrors('events');
        $this->store('telegram', [...self::TELEGRAM, 'events' => [['x']]])->assertSessionHasErrors('events');
        $this->store('telegram', [...self::TELEGRAM, 'activity' => 'some'])->assertSessionHasErrors('activity');
        $this->assertNull(Connections::saved('telegram'));
    }

    public function test_a_test_message_shows_the_answer_without_the_token(): void
    {
        Connections::save('telegram', self::TELEGRAM);
        Http::fake(['api.telegram.org/*' => Http::sequence()
            ->push(['ok' => true])
            ->push(['ok' => false, 'description' => 'Bad Request: chat not found '.self::TOKEN], 400)]);
        $this->owner();

        $this->post(route('admin.settings.connections.test', 'telegram'))->assertInertiaFlash('toast.type', 'success');
        $this->post(route('admin.settings.connections.test', 'telegram'))
            ->assertInertiaFlash('toast.message', __('The message was not sent: :error', ['error' => 'HTTP 400 Bad Request: chat not found ***']));
    }

    public function test_a_failure_is_recorded_without_the_token_and_ends_with_the_next_message(): void
    {
        Connections::save('telegram', self::TELEGRAM);
        $url = 'https://api.telegram.org/bot'.self::TOKEN.'/sendMessage';
        $fails = true;
        Http::fake(function () use (&$fails, $url) {
            return $fails ? throw new ConnectionException("cURL error 28 for {$url}") : Http::response(['ok' => true]);
        });
        $alert = new AdminAlert(null, 'Test message');

        rescue(fn () => SendChatMessage::dispatchSync('telegram', $alert), report: true);
        (new SendChatMessage('telegram', $alert))->failed(null);

        $group = ErrorGroup::query()->where('code', 'chat_delivery_failed')->sole();
        $this->assertStringNotContainsString(self::TOKEN, ErrorGroup::query()->get()->toJson().$group->samples()->get()->toJson());

        $fails = false;
        SendChatMessage::dispatchSync('telegram', $alert);
        $this->assertNotNull($group->refresh()->recovered_at);
    }

    public function test_a_service_that_got_too_many_messages_is_asked_again_later(): void
    {
        Connections::save('discord', self::DISCORD);
        Http::fake(['discord.com/*' => Http::response(['message' => 'You are being rate limited.', 'retry_after' => 4.2], 429)]);
        $job = (new SendChatMessage('discord', 'text'))->withFakeQueueInteractions();

        app()->call([$job, 'handle']);

        $job->assertReleased(5);
        $job->assertNotFailed();
    }

    public function test_waiting_for_the_service_uses_up_no_attempt(): void
    {
        config(['queue.default' => 'database']);
        Connections::save('discord', self::DISCORD);
        $answers = Http::sequence();
        foreach (range(1, 8) as $i) {
            $answers->push(['retry_after' => 1], 429);
        }
        Http::fake(['discord.com/*' => $answers->push(null, 204)]);
        SendChatMessage::dispatch('discord', 'text');

        foreach (range(1, 9) as $i) {
            $this->artisan('queue:work', ['--once' => true, '--tries' => 1, '--sleep' => 0]);
            $this->travel(5)->seconds();
        }

        Http::assertSentCount(9);
        $this->assertDatabaseEmpty('jobs');
        $this->assertDatabaseEmpty('failed_jobs');
        $this->assertDatabaseMissing('error_groups', ['code' => 'chat_delivery_failed']);
    }

    public function test_the_activity_log_is_collected_into_one_message(): void
    {
        Queue::fake();
        Connections::save('telegram', [...self::TELEGRAM, 'activity' => 'all']);
        Connections::save('discord', [...self::DISCORD, 'activity' => 'security']);
        $user = User::factory()->create(['name' => 'Ada']);
        $chats = app(Chats::class);
        AuditLog::record('server.created', $user);

        $this->travel(1)->minutes();
        $this->artisan('chats:activity')->assertSuccessful();
        Queue::assertNothingPushed();

        // Redis gives numbers back as text.
        foreach (Connections::CHATS as $chat) {
            Cache::forever("chat-activity:{$chat}", (string) Cache::get("chat-activity:{$chat}"));
        }

        foreach (range(1, 17) as $i) {
            AuditLog::record('server.reinstalled', $user, properties: ['note' => 'never sent'], ipAddress: '192.0.2.9');
        }
        AuditLog::record('user.created', $user);
        $this->travel(1)->minutes();
        $chats->queueActivity();
        $chats->queueActivity();

        Queue::assertPushed(SendChatMessage::class, 2);
        Queue::assertPushed(SendChatMessage::class, fn (SendChatMessage $job): bool => $job->chat === 'telegram'
            && substr_count((string) $job->message, 'server.reinstalled · Ada') === 15
            && str_contains((string) $job->message, 'and 3 more')
            && ! str_contains((string) $job->message, '192.0.2.9')
            && ! str_contains((string) $job->message, 'never sent'));
        Queue::assertPushed(SendChatMessage::class, fn (SendChatMessage $job): bool => $job->chat === 'discord'
            && str_contains((string) $job->message, 'user.created')
            && ! str_contains((string) $job->message, 'server.'));
    }
}
