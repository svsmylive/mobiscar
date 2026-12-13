<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApplicationTest extends TestCase
{
    private const CONTACT = ['name' => 'Анна-Мария', 'phone' => '+7 (918) 123-45-67'];

    private ResponseSequence $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.telegram.bot_token' => 'test', 'services.telegram.chat_id' => 'test']);
        Http::preventStrayRequests();
        $this->telegram = Http::fakeSequence('https://api.telegram.org/*')->dontFailWhenEmpty();
    }

    public static function invalidApplications(): array
    {
        return [
            'partner advertisement' => [[
                'context_type' => 'partner',
                'name' => 'QA Lab',
                'phone' => '+79999999999',
                'activity_type' => 'Предлагаю добавить проверку номера прямо в форму на сайте. '
                    .'Посетитель подтверждает номер кодом перед отправкой заявки. Напишите мне в Telegram: @example',
            ]],
            'short Telegram handle' => [['activity_type' => 'Пишите @example']],
            'messenger link' => [['activity_type' => 'Связь t.me/example']],
            'site' => [['activity_type' => 'Запчасти example.ru']],
            'link in name' => [['name' => 'https://example.org']],
            'handle in name' => [['name' => '@example']],
            'multiple lines' => [['activity_type' => "Автосервис\nПредложение"]],
            'long activity' => [['activity_type' => str_repeat('я', 121)]],
            'long name' => [['name' => str_repeat('я', 81)]],
            'placeholder phone' => [['phone' => '+7 (999) 999-99-99']],
            'incomplete phone' => [['phone' => '7918123']],
            'contact in phone' => [['phone' => '79181234567 @example']],
            'wrong field type' => [['name' => ['test']]],
        ];
    }

    #[DataProvider('invalidApplications')]
    public function test_invalid_application_does_not_reach_telegram(array $input): void
    {
        $this->postJson('/application', $input + self::CONTACT)
            ->assertUnprocessable()
            ->assertJson(['success' => false])
            ->assertJsonStructure(['msg']);

        Http::assertNothingSent();
    }

    public function test_partner_can_describe_their_business(): void
    {
        $this->postJson('/application', self::CONTACT + [
            'context_type' => 'partner',
            'activity_type' => 'СТО «Юг» — ремонт ДВС, диагностика и шиномонтаж 24/7',
        ])->assertOk()->assertJson(['success' => true]);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.telegram.org/bottest/sendMessage'
            && str_contains($request['text'], 'Стать партнером')
            && str_contains($request['text'], 'шиномонтаж 24/7')
            && str_contains($request['text'], '+79181234567'));
    }

    public function test_partner_callback_does_not_require_a_business_description(): void
    {
        $this->postJson('/application', self::CONTACT + [
            'context_type' => 'partner',
            'context_title' => 'СТО «Юг»',
            'context_url' => url('/partners'),
            'referrer' => 'https://yandex.ru/',
            'utm_source' => 'search',
        ])->assertOk();

        Http::assertSent(fn (Request $request) => str_contains($request['text'], 'СТО «Юг»')
            && str_contains($request['text'], url('/partners'))
            && str_contains($request['text'], 'SOURCE=search')
            && ! str_contains($request['text'], 'Стать партнером'));
    }

    public function test_honeypot_and_immediate_submission_are_not_forwarded(): void
    {
        $this->postJson('/application', self::CONTACT + ['website' => 'bot'])->assertOk();
        $this->postJson('/application', self::CONTACT + ['hp_time' => (string) now()->getTimestampMs()])->assertOk();

        Http::assertNothingSent();
    }

    public function test_suspicious_metadata_is_omitted_without_losing_the_contact(): void
    {
        $this->postJson('/application', self::CONTACT + [
            'context_title' => 'Напишите @example',
            'context_url' => 'https://example.org/',
            'utm_content' => 't.me/example',
            'referrer' => 'Пишите @example',
            'utm_source' => 'search',
        ])->assertOk();

        Http::assertSent(fn (Request $request) => ! str_contains($request['text'], 'example')
            && str_contains($request['text'], 'SOURCE=search')
            && str_contains($request['text'], '+79181234567'));
    }

    public function test_failed_deliveries_do_not_exhaust_the_phone_limit(): void
    {
        $this->telegram->pushStatus(503)->pushFailedConnection()->pushStatus(500);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/application', self::CONTACT)->assertServerError();
        }

        $this->postJson('/application', self::CONTACT)->assertOk();
    }

    public function test_phone_limit_includes_pending_deliveries(): void
    {
        $this->telegram->pushStatus(200)->pushStatus(200)->pushResponse(function () {
            $this->postJson('/application', self::CONTACT)->assertTooManyRequests();

            return Http::response();
        });

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/application', self::CONTACT)->assertOk();
        }
        Http::assertSentCount(3);
    }

    public function test_phone_limit_is_shared_between_formats_and_ips_and_expires(): void
    {
        foreach (['8 (918) 123-45-67', '9181234567', '79181234567'] as $phone) {
            $this->postJson('/application', ['phone' => $phone] + self::CONTACT)->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->postJson('/application', self::CONTACT)->assertTooManyRequests();
        Http::assertSentCount(3);

        $this->travel(11)->minutes();
        $this->postJson('/application', self::CONTACT)->assertOk();
        Http::assertSentCount(4);
    }

    public function test_ip_limit_applies_across_browsers(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/application', ['phone' => '7918123456'.$i] + self::CONTACT)->assertOk();
        }

        $this->postJson('/application', self::CONTACT, ['User-Agent' => 'Another browser'])
            ->assertTooManyRequests();
        Http::assertSentCount(10);
    }
}
